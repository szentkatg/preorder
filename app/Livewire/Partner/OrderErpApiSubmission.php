<?php

namespace App\Livewire\Partner;

use App\Livewire\Partner\Concerns\RequiresSelectedPartnerSeason;
use App\Models\OrderType;
use App\Services\Partner\ErpOrderApiAuthorization;
use App\Services\Partner\ErpOrderApiPayload;
use App\Services\Partner\ErpOrderApiPricing;
use App\Services\Partner\ErpOrderApiService;
use App\Services\Partner\ErpOrderExportService;
use App\Services\Partner\PartnerSeasonContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class OrderErpApiSubmission extends Component
{
    use RequiresSelectedPartnerSeason;

    #[Locked]
    public ?int $seasonId = null;

    #[Locked]
    public array $batch = [];

    public string $note = '';

    public bool $confirmResend = false;

    #[Locked]
    public ?int $sheetOrderId = null;

    public array $overrides = [];

    public string $priceSource = 'order';

    public function boot(): void
    {
        app()->setLocale((string) session('partner.locale', 'hu'));
    }

    public function mount(?int $sheetOrderId = null): void
    {
        $this->seasonId = PartnerSeasonContext::id();
        if ($sheetOrderId !== null) {
            app(ErpOrderApiAuthorization::class)->authorize();
            app(ErpOrderExportService::class)->selectedOrders([$sheetOrderId]);
        }
        $this->sheetOrderId = $sheetOrderId;
    }

    #[On('open-order-erp-api')]
    public function prepare(array $orderIds): void
    {
        abort_if($this->batch['running'] ?? false, 409);
        if ($this->sheetOrderId !== null) {
            abort_unless(array_values(array_unique(array_map('intval', $orderIds))) === [$this->sheetOrderId], 403);
        }
        $preview = app(ErpOrderApiService::class)->preview($orderIds);
        $this->resetValidation();
        $this->note = '';
        $this->confirmResend = false;
        $this->priceSource = 'order';
        $this->overrides = $this->sheetOrderId !== null ? array_intersect_key($preview['orders'][0],
            array_flip(['partner_code', 'address_code', 'order_type'])) : [];
        $this->batch = $preview + ['started' => false, 'running' => false, 'position' => 0, 'results' => [],
            'season_id' => PartnerSeasonContext::id(), 'partner_user_id' => auth('partner')->id(),
            'resend_count' => count(array_filter($preview['orders'], fn ($entry) => $entry['previous']))];
    }

    public function start(): void
    {
        abort_unless($this->batch !== [] && ! $this->batch['started'], 409);
        $this->assertSeason();
        Validator::make(['note' => $this->note], ['note' => ['nullable', 'string', 'max:250']])->validate();
        $overrides = [];
        if ($this->sheetOrderId !== null) {
            abort_unless(count($this->batch['orders']) === 1 && $this->batch['orders'][0]['id'] === $this->sheetOrderId, 403);
            $this->validate(['overrides.partner_code' => 'required|string', 'overrides.address_code' => 'required|string', 'overrides.order_type' => 'required|string']);
            $overrides = app(ErpOrderApiPayload::class)->normalizeOverrides($this->overrides);
        }
        $priceSource = $this->sheetOrderId !== null ? app(ErpOrderApiPricing::class)->normalize($this->priceSource) : null;
        $entries = app(ErpOrderApiService::class)->prepare($this->batch['orders'], $this->note, $this->confirmResend, $this->batch['revision'], $overrides, $priceSource);
        $this->batch['orders'] = $entries;
        $this->batch['note'] = $this->note;
        $this->batch['resend'] = $this->confirmResend;
        $this->batch['started'] = $this->batch['running'] = true;
        $this->process();
    }

    public function process(): void
    {
        if (! ($this->batch['running'] ?? false)) {
            return;
        }
        $this->assertSeason();
        $entry = $this->batch['orders'][$this->batch['position']];
        try {
            $result = app(ErpOrderApiService::class)->send($entry, $this->batch['note'], $this->batch['resend'], $this->batch['revision']);
        } catch (ValidationException $exception) {
            $result = ['status' => 'not_sent', 'erp_sordid' => null, 'message' => collect($exception->errors())->flatten()->first()];
        }
        $this->batch['results'][] = ['reference' => $entry['reference']] + $result;
        $this->batch['position']++;
        if ($this->batch['position'] >= count($this->batch['orders'])) {
            $this->batch['running'] = false;
            $this->dispatch('orders-erp-api-finished');
        }
    }

    public function close(): void
    {
        abort_if($this->batch['running'] ?? false, 409);
        $this->batch = [];
        $this->note = '';
        $this->confirmResend = false;
        $this->overrides = [];
        $this->priceSource = 'order';
        $this->resetValidation();
    }

    private function assertSeason(): void
    {
        abort_unless(($this->batch['season_id'] ?? null) === PartnerSeasonContext::id()
            && ($this->batch['partner_user_id'] ?? null) === auth('partner')->id(), 403);
    }

    public function render()
    {
        return view('livewire.partner.order-erp-api-submission', ['orderTypes' => $this->sheetOrderId !== null
            ? OrderType::where('active', true)->orderBy('code')->get() : collect(),
            'priceLists' => $this->sheetOrderId !== null && $this->batch !== [] && ! $this->batch['started']
                ? app(ErpOrderApiPricing::class)->options((int) $this->seasonId) : []]);
    }
}
