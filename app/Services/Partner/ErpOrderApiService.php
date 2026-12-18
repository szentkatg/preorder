<?php

namespace App\Services\Partner;

use App\Models\ErpOrderApiAttempt;
use App\Models\ErpOrderApiSetting;
use App\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ErpOrderApiService
{
    private const REQUEST_TIMEOUT_SECONDS = 300;

    private const IN_FLIGHT_GRACE_SECONDS = 60;

    public function preview(array $ids): array
    {
        app(ErpOrderApiAuthorization::class)->authorize();
        $orders = app(ErpOrderExportService::class)->selectedOrders($ids);
        if ($orders->count() > 1000) {
            $this->fail(__('partner.erp_api_selection_limit'));
        }
        $settings = $this->settings();
        $latest = ErpOrderApiAttempt::whereIn('id', ErpOrderApiAttempt::selectRaw('MAX(id)')
            ->whereIn('order_id', $orders->modelKeys())->groupBy('order_id'))->get()->keyBy('order_id');

        return ['revision' => $settings->revision, 'orders' => $orders->map(fn ($order) => [
            'id' => $order->id, 'reference' => $order->reference_number, 'last_attempt_id' => $latest->get($order->id)?->id,
            'previous' => filled($order->sordid) || $latest->has($order->id),
            'previous_status' => $latest->get($order->id)?->status, 'sordid' => $order->sordid,
            'partner_code' => $order->partner->erp_partner_code, 'address_code' => $order->partnerAddress->addrid,
            'order_type' => $order->orderType?->code,
        ])->all()];
    }

    public function prepare(array $entries, string $note, bool $resend, int $revision, array $overrides = [], ?string $priceSource = null): array
    {
        $current = $this->preview(array_column($entries, 'id'));
        $overrides = app(ErpOrderApiPayload::class)->normalizeOverrides($overrides);
        if ($priceSource !== null) {
            $priceSource = app(ErpOrderApiPricing::class)->normalize($priceSource);
        }
        if (($overrides !== [] || $priceSource !== null) && count($current['orders']) !== 1) {
            $this->fail(__('partner.erp_api_override_single_only'));
        }
        if ($current['revision'] !== $revision) {
            $this->fail(__('partner.erp_api_settings_changed'));
        }
        $old = collect($entries)->keyBy('id');
        $result = [];
        // Validate ALL selected payloads before the first external request.
        foreach ($current['orders'] as $entry) {
            if ($entry['last_attempt_id'] !== ($old->get($entry['id'])['last_attempt_id'] ?? null)) {
                $this->fail(__('partner.erp_api_attempt_changed'));
            }
            if ($entry['previous'] && ! $resend) {
                $this->fail(__('partner.erp_api_resend_required'));
            }
            $payload = app(ErpOrderApiPayload::class)->build($entry['id'], $note, $overrides, $priceSource ?? 'order');
            $result[] = $entry + ['payload_hash' => app(ErpOrderApiPayload::class)->hash($payload), 'overrides' => $overrides, 'price_source' => $priceSource];
        }

        return $result;
    }

    public function send(array $entry, string $note, bool $resend, int $revision): array
    {
        [$partner, $admin] = app(ErpOrderApiAuthorization::class)->authorize();
        $settings = $this->settings();
        if ($settings->revision !== $revision) {
            $this->fail(__('partner.erp_api_settings_changed'));
        }
        // Decrypt and validate credentials BEFORE recording an in-flight attempt.
        try {
            $authorization = $settings->authorization_header;
        } catch (Throwable) {
            $this->fail(__('partner.erp_api_not_configured'));
        }
        if (! is_string($authorization) || trim($authorization) === '' || preg_match('/[\x00-\x1F\x7F]/', $authorization)) {
            $this->fail(__('partner.erp_api_not_configured'));
        }
        [$attempt, $payload] = DB::transaction(function () use ($entry, $note, $resend, $revision, $partner, $admin): array {
            $order = $partner->accessibleOrdersQuery()->whereKey($entry['id'])->where('season_id', PartnerSeasonContext::id())->lockForUpdate()->first();
            abort_unless($order, 403);
            $last = ErpOrderApiAttempt::where('order_id', $order->id)->orderByDesc('id')->lockForUpdate()->first();
            if ($last?->id !== ($entry['last_attempt_id'] ?? null)) {
                $this->fail(__('partner.erp_api_attempt_changed'));
            }
            if ($last?->status === 'sending' && $last->started_at->greaterThan(now()->subSeconds(self::REQUEST_TIMEOUT_SECONDS + self::IN_FLIGHT_GRACE_SECONDS))) {
                $this->fail(__('partner.erp_api_in_progress'));
            }
            if (($last || filled($order->sordid)) && ! $resend) {
                $this->fail(__('partner.erp_api_resend_required'));
            }
            $overrides = app(ErpOrderApiPayload::class)->normalizeOverrides($entry['overrides'] ?? []);
            $payload = app(ErpOrderApiPayload::class)->build($order->id, $note, $overrides, $entry['price_source'] ?? 'order');
            $hash = app(ErpOrderApiPayload::class)->hash($payload);
            if (! hash_equals($entry['payload_hash'], $hash)) {
                $this->fail(__('partner.erp_api_payload_changed'));
            }
            if ($last?->status === 'sending') {
                $last->update(['status' => 'uncertain', 'message' => __('partner.erp_api_uncertain'), 'finished_at' => now()]);
            }
            $descriptions = [];
            if ($overrides !== []) {
                $descriptions[] = __('partner.erp_api_target_audit', [
                    'partner' => $payload['Create']['Partnid'], 'address' => $payload['Create']['ShippingAddrid'], 'type' => $payload['Create']['Sorddocid'],
                ]);
            }
            if (($entry['price_source'] ?? null) !== null) {
                $descriptions[] = app(ErpOrderApiPricing::class)->description($entry['price_source'], $payload['Create']['Cart']['Curid']);
            }
            $description = mb_substr(implode(' ', $descriptions), 0, 600);
            $attempt = ErpOrderApiAttempt::create([
                'request_id' => (string) Str::uuid(), 'order_id' => $order->id, 'reference_number' => $order->reference_number,
                'partner_code' => $overrides['partner_code'] ?? $order->partner->erp_partner_code,
                'address_code' => $overrides['address_code'] ?? $order->partnerAddress->addrid,
                'partner_user_id' => $partner->id, 'admin_user_id' => $admin->id, 'user_name' => $partner->name,
                'user_email' => $partner->email, 'ip_address' => request()->ip(), 'settings_revision' => $revision,
                'payload_hash' => $hash, 'resend_confirmed' => $resend, 'status' => 'sending', 'started_at' => now(),
                'message' => $description !== '' ? $description : null,
            ]);

            return [$attempt, $payload];
        });
        // The claim is committed before POST. No database lock is held across the network.
        $result = ['status' => 'uncertain', 'http_status' => null, 'erp_sordid' => null, 'message' => __('partner.erp_api_uncertain')];
        $targetDescription = (string) $attempt->message;
        try {
            if ($targetDescription !== '') {
                Log::info('ERP order API sending-only destination', ['attempt_id' => $attempt->id,
                    'partnid' => $payload['Create']['Partnid'], 'shipping_addrid' => $payload['Create']['ShippingAddrid'], 'sorddocid' => $payload['Create']['Sorddocid'],
                    'price_source' => $entry['price_source'] ?? 'order', 'currency' => $payload['Create']['Cart']['Curid']]);
            }
            $verifyCertificate = $this->verifyCertificate($settings);
            if (! $verifyCertificate) {
                Log::warning('ERP order API certificate verification disabled for an explicitly approved endpoint', ['attempt_id' => $attempt->id]);
            }
            $response = Http::acceptJson()->asJson()->withHeaders(['Authorization' => $authorization])
                ->connectTimeout(5)->timeout(self::REQUEST_TIMEOUT_SECONDS)->withOptions(['allow_redirects' => false, 'verify' => $verifyCertificate])
                ->post($settings->endpoint_url, $payload);
            $json = $response->json();
            $sordid = is_array($json) ? ($json['sordid'] ?? null) : null;
            if ($response->status() === 200 && is_array($json) && ($json['success'] ?? null) === true
                && (is_int($sordid) || (is_string($sordid) && ctype_digit($sordid)))
                && (float) $sordid >= 1 && (float) $sordid <= 2147483647) {
                $result = ['status' => 'success', 'http_status' => 200, 'erp_sordid' => (int) $sordid, 'message' => __('partner.erp_api_success')];
            } elseif ($response->status() === 400) {
                $message = is_string($json) ? $json : (is_array($json) && is_string($json['message'] ?? null) ? $json['message'] : $response->body());
                $result = ['status' => 'rejected', 'http_status' => 400, 'erp_sordid' => null,
                    'message' => $this->safeMessage($message, $authorization) ?: __('partner.erp_api_rejected')];
            } else {
                $result['http_status'] = $response->status();
            }
        } catch (Throwable $exception) {
            $failure = app(ErpOrderApiFailure::class)->describe($exception, $authorization);
            $result['message'] = $failure['message'];
            // Only allowlisted descriptions/codes are persisted; never raw exceptions.
            Log::warning('ERP order API outcome uncertain', ['attempt_id' => $attempt->id, 'exception_type' => $exception::class,
                'error_reason' => $failure['reason'], 'curl_errno' => $failure['curl_errno'], 'safe_message' => $failure['message']]);
        }
        if ($targetDescription !== '') {
            $result['message'] = mb_substr($targetDescription.' '.$result['message'], 0, 1000);
        }
        try {
            DB::transaction(function () use ($attempt, &$result, $targetDescription, $partner, $entry): void {
                $order = Order::whereKey($attempt->order_id)->lockForUpdate()->first();
                $stored = ErpOrderApiAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
                if ($stored->status !== 'sending') {
                    throw new \RuntimeException('ERP attempt was already finalized');
                }
                if ($result['status'] === 'success') {
                    if ($order) {
                        $beforeStatus = $order->status;
                        $order->update(['sordid' => $result['erp_sordid'], 'status' => Order::STATUS_LOADED]);
                        if ($beforeStatus !== Order::STATUS_LOADED) {
                            app(OrderStatusAuditRecorder::class)->transition($order, $partner, $beforeStatus, 'erp_loaded', false,
                                ($entry['overrides'] ?? []) !== [] || ($entry['price_source'] ?? null) !== null ? 'erp_sheet' : 'erp_api');
                        }
                    } else {
                        $result['status'] = 'accepted_order_missing';
                        $result['message'] = trim($targetDescription.' '.__('partner.erp_api_order_missing'));
                    }
                }
                $stored->update($result + ['finished_at' => now()]);
            });
        } catch (Throwable $exception) {
            Log::error('ERP order API result could not be persisted', ['attempt_id' => $attempt->id, 'exception_type' => $exception::class]);

            // Leave the durable sending claim intact. A replay cannot create another order.
            return ['status' => 'uncertain', 'erp_sordid' => null, 'message' => __('partner.erp_api_uncertain')];
        }

        return $result;
    }

    private function verifyCertificate(ErpOrderApiSetting $settings): bool
    {
        // Explicitly approved temporary exceptions. Keep environment and exact
        // URL restrictions: no host-wide, port-wide or redirect exemptions.
        $stagingException = app()->environment('staging') && in_array((string) $settings->endpoint_url, [
            'https://194.149.43.250/api/Order/create',
            'https://194.149.43.250:443/api/Order/create',
        ], true);

        $extendedException = app()->environment('staging', 'production') && in_array((string) $settings->endpoint_url, [
            'https://194.149.43.250:19620/api/OrderExt/createext',
            'https://cloud7.erp2u.hu:19620/api/Order/createext',
        ], true);

        return ! ($stagingException || $extendedException);
    }

    private function settings(): ErpOrderApiSetting
    {
        $settings = ErpOrderApiSetting::current();
        if (! $settings->is_enabled || ! $settings->hasAuthorization()
            || ! app(ErpOrderApiSettingsService::class)->validUrl((string) $settings->endpoint_url)) {
            $this->fail(__('partner.erp_api_not_configured'));
        }

        return $settings;
    }

    private function safeMessage(string $message, string $authorization): string
    {
        $secrets = [$authorization];
        if (str_contains($authorization, ' ')) {
            $secrets[] = substr($authorization, strpos($authorization, ' ') + 1);
        }
        $message = str_replace(array_filter($secrets), '[redacted]', $message);

        return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', strip_tags($message)) ?? ''), 0, 1000);
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['erpApi' => $message]);
    }
}
