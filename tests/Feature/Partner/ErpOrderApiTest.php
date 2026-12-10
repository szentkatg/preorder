<?php

namespace Tests\Feature\Partner;

use App\Livewire\Partner\OrderErpApiSubmission;
use App\Livewire\Partner\SalesRepOrderSummary;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ErpOrderApiAttempt;
use App\Models\ErpOrderApiSetting;
use App\Models\ItemAssortment;
use App\Models\ItemMainGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSheetType;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Season;
use App\Models\Size;
use App\Models\Sku;
use App\Models\SkuReplacement;
use App\Models\User;
use App\Services\Partner\ErpOrderApiPayload;
use App\Services\Partner\ErpOrderApiService;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ErpOrderApiTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    private PartnerUser $user;

    private User $admin;

    private Sku $sku;

    private Sku $target;

    private PriceList $list;

    private \Closure $apiStub;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8)), 'app.locale' => 'hu']);
        app()->setLocale('hu');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 23:30:00', 'UTC'));
        Http::preventStrayRequests();
        $this->apiStub = fn () => Http::response(['sordid' => 331330, 'success' => true], 200);
        Http::fake(fn ($request, $options) => ($this->apiStub)($request, $options));
        $season = Season::create(['code' => 'W27', 'name' => 'Tél', 'visible_to_partners' => true]);
        session(['partner.season_id' => $season->id, 'partner.locale' => 'hu']);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Heavy Tools']);
        $sheet = OrderSheetType::create(['code' => 'T', 'name' => 'Textil']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint', 'active' => true]);
        $this->list = PriceList::create(['code' => 'Wholesale_HU', 'name' => 'Nagyker', 'type' => 'wholesale', 'currency_id' => $currency->id, 'active' => true]);
        $partner = Partner::create(['erp_partner_code' => 'P00045447', 'name' => 'Partner']);
        $address = PartnerAddress::create(['partner_id' => $partner->id, 'addrid' => '00113717', 'name' => 'Bolt', 'country' => 'hu']);
        $this->order = Order::create(['partner_id' => $partner->id, 'partner_address_id' => $address->id,
            'season_id' => $season->id, 'brand_id' => $brand->id, 'order_sheet_type_id' => $sheet->id,
            'order_type_id' => OrderType::where('code', 'VRELO')->firstOrFail()->id, 'reference_number' => 'VEK-005496',
            'price_list_id' => $this->list->id, 'currency_id' => $currency->id, 'status' => 'submitted']);
        $this->user = PartnerUser::create(['partner_id' => $partner->id, 'role' => 'sales_rep', 'name' => 'Képviselő',
            'email' => 'API@example.test', 'password' => 'password', 'active' => true]);
        $this->user->partners()->attach($partner);
        $this->admin = User::factory()->create(['email' => 'api@example.test']);
        $this->actingAs($this->user, 'partner');
        $group = ItemMainGroup::create(['code' => 'T01', 'name' => 'Textil']);
        $size = Size::create(['code' => 'S', 'sort_order' => 1]);
        foreach (['T04038W27' => 10800, 'T05053W27' => 5000] as $code => $price) {
            $product = Product::create(['season_id' => $season->id, 'brand_id' => $brand->id, 'order_sheet_type_id' => $sheet->id,
                'item_main_group_id' => $group->id, 'model_code' => $code, 'name_hu' => $code, 'active' => true, 'visible_to_partners' => true]);
            $color = Color::create(['product_id' => $product->id, 'code' => '03', 'name_hu' => 'BLACK']);
            $skus[] = Sku::create(['product_id' => $product->id, 'color_id' => $color->id, 'size_id' => $size->id,
                'sku_code' => $code.'03.S', 'sku_name' => $code.' BLACK S', 'type' => 'piece']);
            PriceListItem::create(['product_id' => $product->id, 'season_id' => $season->id, 'price_list_id' => $this->list->id, 'net_price' => $price]);
        }
        [$this->sku, $this->target] = $skus;
        OrderItem::create(['order_id' => $this->order->id, 'sku_id' => $this->sku->id, 'quantity' => 4, 'unit_price' => 777, 'line_total' => 3108]);
        ErpOrderApiSetting::current()->update(['is_enabled' => true, 'endpoint_url' => 'https://erp.example.test/orders', 'authorization_header' => 'Bearer private-test-token']);
    }

    private function prepared(array $ids = [], string $note = 'Közös megjegyzés', bool $resend = false): array
    {
        $service = app(ErpOrderApiService::class);
        $preview = $service->preview($ids ?: [$this->order->id]);

        return [$service->prepare($preview['orders'], $note, $resend, $preview['revision']), $preview['revision']];
    }

    private function send(bool $resend = false): array
    {
        [$entries, $revision] = $this->prepared(resend: $resend);

        return app(ErpOrderApiService::class)->send($entries[0], 'Közös megjegyzés', $resend, $revision);
    }

    public function test_exact_payload_and_success_write_only_sordid_and_audit(): void
    {
        $before = $this->order->getAttributes();
        $items = DB::table('order_items')->get()->toJson();
        $result = $this->send();
        $this->assertSame('success', $result['status']);
        Http::assertSent(function ($request): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame(['Bearer private-test-token'], $request->header('Authorization'));
            $this->assertSame(['Create' => ['Sorddocid' => 'VRELO', 'OrderNumber' => 'VEK-005496', 'OrderDate' => '2026-12-09',
                'Note' => 'Közös megjegyzés', 'Partnid' => 45447, 'ShippingAddrid' => 113717, 'ShippingId' => 'GH', 'PaymentId' => 'UT',
                'Cart' => ['Curid' => 'HUF', 'CountryId' => 'HU', 'Items' => [['CartId' => 1, 'ItemCode' => $this->sku->sku_code,
                    'Quantity' => 4, 'OrignalSelPrc' => 10800.0, 'SelPrc' => 10800.0]]]]], $request->data());

            return true;
        });
        Http::assertSentCount(1);
        $this->assertSame(331330, $this->order->fresh()->sordid);
        $this->assertSame($before['status'], $this->order->fresh()->status);
        $this->assertSame($items, DB::table('order_items')->get()->toJson());
        $this->assertDatabaseHas('erp_order_api_attempts', ['order_id' => $this->order->id, 'status' => 'success', 'erp_sordid' => 331330, 'admin_user_id' => $this->admin->id]);
        $this->assertStringNotContainsString('private-test-token', ErpOrderApiAttempt::first()->toJson());
    }

    public function test_replacements_deletions_and_full_assortment_prices_use_current_target_prices(): void
    {
        SkuReplacement::create(['season_id' => $this->order->season_id, 'old_sku_code' => $this->sku->sku_code, 'new_sku_code' => $this->target->sku_code]);
        OrderItem::create(['order_id' => $this->order->id, 'sku_id' => $this->target->id, 'quantity' => 2, 'unit_price' => 123, 'line_total' => 246]);
        $payload = app(ErpOrderApiPayload::class)->build($this->order->id, '');
        $this->assertCount(1, $payload['Create']['Cart']['Items']);
        $this->assertSame(['CartId' => 1, 'ItemCode' => $this->target->sku_code, 'Quantity' => 6, 'OrignalSelPrc' => 5000.0, 'SelPrc' => 5000.0], $payload['Create']['Cart']['Items'][0]);
        $pack = Sku::create(['product_id' => $this->sku->product_id, 'color_id' => $this->sku->color_id, 'sku_code' => 'T04038W2703.PACK', 'sku_name' => 'PACK', 'type' => 'assortment']);
        ItemAssortment::create(['product_id' => $this->sku->product_id, 'color_id' => $this->sku->color_id, 'assortment_sku_id' => $pack->id, 'component_sku_id' => $this->sku->id, 'quantity' => 6]);
        OrderItem::create(['order_id' => $this->order->id, 'sku_id' => $pack->id, 'quantity' => 2, 'unit_price' => 1, 'line_total' => 12]);
        SkuReplacement::where('new_sku_code', $this->target->sku_code)->update(['new_sku_code' => 'TÖRÖLT']);
        $payload = app(ErpOrderApiPayload::class)->build($this->order->id, '');
        $this->assertCount(2, $payload['Create']['Cart']['Items']);
        $item = collect($payload['Create']['Cart']['Items'])->firstWhere('ItemCode', $pack->sku_code);
        $this->assertSame(2, $item['Quantity']);
        $this->assertSame(64800.0, $item['SelPrc']);
        $this->assertSame($item['SelPrc'], $item['OrignalSelPrc']);
    }

    #[DataProvider('badResponses')]
    public function test_only_documented_success_updates_sordid(int $httpStatus, mixed $body, string $expected): void
    {
        $this->order->update(['sordid' => 12345]);
        $this->apiStub = fn () => Http::response($body, $httpStatus);
        $result = $this->send(resend: true);
        $this->assertSame($expected, $result['status']);
        $this->assertSame(12345, $this->order->fresh()->sordid);
        Http::assertSentCount(1);
    }

    public static function badResponses(): array
    {
        return [
            'duplicate' => [400, '"Duplicate OrderNumber:VEK-005496"', 'rejected'],
            'address mismatch' => [400, '"Partner és címazonosító partner nem azonos!"', 'rejected'],
            'plain text error' => [400, 'Invalid order', 'rejected'],
            'false success' => [200, ['success' => false, 'sordid' => 331330], 'uncertain'],
            'zero id' => [200, ['success' => true, 'sordid' => 0], 'uncertain'],
            'too large id' => [200, ['success' => true, 'sordid' => 2147483648], 'uncertain'],
            'missing id' => [200, ['success' => true], 'uncertain'],
            'invalid json' => [200, '<html>Error</html>', 'uncertain'],
            'wrong success status' => [201, ['success' => true, 'sordid' => 331330], 'uncertain'],
            'server error' => [500, ['success' => true, 'sordid' => 331330], 'uncertain'],
            'redirect' => [302, '', 'uncertain'],
        ];
    }

    public function test_timeout_is_uncertain_does_not_retry_and_does_not_log_credentials(): void
    {
        Log::spy();
        $this->apiStub = fn () => throw new ConnectionException('Authorization: Bearer private-test-token');
        $result = $this->send();
        $this->assertSame('uncertain', $result['status']);
        $this->assertNull($this->order->fresh()->sordid);
        $this->assertDatabaseHas('erp_order_api_attempts', ['status' => 'uncertain']);
        $this->assertStringNotContainsString('private-test-token', json_encode($result));
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), 'private-test-token'));
    }

    public function test_connection_refused_is_saved_in_audit_and_technical_log_and_displayed_in_results(): void
    {
        Log::spy();
        $this->apiStub = fn () => throw new ConnectionException('cURL error 7: Connection refused; Authorization: Bearer private-test-token');
        $page = Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id])->call('start')
            ->assertHasNoErrors()->assertSet('batch.running', false)->assertSee('Connection refused')->assertSee('cURL 7');
        $attempt = ErpOrderApiAttempt::sole();
        $this->assertSame('uncertain', $attempt->status);
        $this->assertNull($attempt->http_status);
        $this->assertNull($this->order->fresh()->sordid);
        $this->assertStringContainsString('Connection refused', $attempt->message);
        $this->assertStringNotContainsString('private-test-token', $attempt->message);
        $this->assertStringNotContainsString('private-test-token', $page->html());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($message, $context) => $context['error_reason'] === 'refused'
            && $context['curl_errno'] === 7 && str_contains($context['safe_message'], 'Connection refused')
            && ! str_contains(json_encode($context), 'private-test-token'));
    }

    public function test_replay_is_blocked_but_newly_confirmed_resend_preserves_order_number(): void
    {
        [$entries, $revision] = $this->prepared();
        $service = app(ErpOrderApiService::class);
        $service->send($entries[0], 'Közös megjegyzés', false, $revision);
        try {
            $service->send($entries[0], 'Közös megjegyzés', true, $revision);
            $this->fail('Replayed confirmation must not resend.');
        } catch (ValidationException) {
            Http::assertSentCount(1);
        }
        try {
            $this->prepared();
            $this->fail('A new resend requires explicit confirmation.');
        } catch (ValidationException) {
            Http::assertSentCount(1);
        }
        $this->apiStub = fn () => Http::response('"Duplicate OrderNumber:VEK-005496"', 400);
        $this->assertSame('rejected', $this->send(resend: true)['status']);
        $this->assertSame(331330, $this->order->fresh()->sordid);
        $this->assertSame(2, ErpOrderApiAttempt::count());
        Http::assertSent(fn ($request) => $request['Create']['OrderNumber'] === 'VEK-005496');
    }

    public function test_parallel_send_is_blocked_and_post_does_not_hold_the_order_transaction(): void
    {
        $baseline = DB::transactionLevel();
        $this->apiStub = function () use ($baseline) {
            $this->assertSame($baseline, DB::transactionLevel());
            try {
                $this->send(resend: true);
                $this->fail('In-flight order must not be posted twice.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('folyamatban', collect($exception->errors())->flatten()->first());
            }

            return Http::response(['success' => true, 'sordid' => 331330]);
        };
        $this->assertSame('success', $this->send()['status']);
        Http::assertSentCount(1);
        $this->assertSame(1, ErpOrderApiAttempt::count());
    }

    public function test_changed_price_or_settings_after_confirmation_is_not_sent(): void
    {
        [$entries, $revision] = $this->prepared();
        PriceListItem::where('product_id', $this->sku->product_id)->update(['net_price' => 9999]);
        try {
            app(ErpOrderApiService::class)->send($entries[0], 'Közös megjegyzés', false, $revision);
            $this->fail('Changed payload must not be sent.');
        } catch (ValidationException) {
            Http::assertNothingSent();
            $this->assertSame(0, ErpOrderApiAttempt::count());
        }
        ErpOrderApiSetting::current()->increment('revision');
        $this->expectException(ValidationException::class);
        app(ErpOrderApiService::class)->send($entries[0], 'Közös megjegyzés', false, $revision);
    }

    #[DataProvider('ineligibleUsers')]
    public function test_authorization_is_enforced_server_side(string $role, bool $active, bool $adminExists): void
    {
        $this->user->update(['role' => $role, 'active' => $active]);
        if (! $adminExists) {
            $this->admin->delete();
        }
        Livewire::test(SalesRepOrderSummary::class)->set('selectedSummaryOrderIds', [$this->order->id])->call('openErpApi')->assertForbidden();
        Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id])->assertForbidden();
        Http::assertNothingSent();
    }

    public static function ineligibleUsers(): array
    {
        return [['partner_admin', true, true], ['address_user', true, true], ['sales_rep', false, true], ['sales_rep', true, false]];
    }

    public function test_modal_freezes_note_and_selection_and_processes_one_order_per_request(): void
    {
        $other = $this->order->replicate();
        $other->reference_number = 'VEK-005497';
        $other->save();
        $item = $this->order->items()->first()->replicate();
        $item->order_id = $other->id;
        $item->save();
        $page = Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id, $other->id])
            ->set('note', 'Közös')->call('start')->assertHasNoErrors()->assertSet('batch.position', 1)->assertSet('batch.running', true);
        Http::assertSentCount(1);
        $page->set('note', 'Utólag átírt')->call('process')->assertHasNoErrors()->assertSet('batch.running', false);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['Create']['OrderNumber'] === 'VEK-005497' && $request['Create']['Note'] === 'Közös');
        $page->call('close')->assertSet('batch', []);
    }

    public function test_locked_batch_cannot_be_forged(): void
    {
        $page = Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id]);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $page->set('batch.orders.0.id', 999999);
    }

    public function test_payload_validation_blocks_alphanumeric_ids_and_missing_country_or_price(): void
    {
        $this->order->partner->update(['erp_partner_code' => 'P50300X']);
        $this->expectException(ValidationException::class);
        app(ErpOrderApiPayload::class)->build($this->order->id, '');
    }

    public function test_error_messages_redact_authorization_and_escape_html(): void
    {
        $this->apiStub = fn () => Http::response('"<script>private-test-token</script> Bearer private-test-token"', 400);
        $message = $this->send()['message'];
        $this->assertStringNotContainsString('private-test-token', $message);
        $this->assertStringNotContainsString('<script>', $message);
        $this->assertStringContainsString('[redacted]', $message);
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_payloads_are_never_posted(string $reason): void
    {
        match ($reason) {
            'country' => $this->order->partnerAddress->update(['country' => 'Magyarország']),
            'address' => $this->order->partnerAddress->update(['addrid' => 'A113717']),
            'price' => PriceListItem::where('product_id', $this->sku->product_id)->delete(),
            'empty' => $this->order->items()->delete(),
            'reference' => $this->order->update(['reference_number' => '']),
            'deleted' => SkuReplacement::create(['season_id' => $this->order->season_id, 'old_sku_code' => $this->sku->sku_code, 'new_sku_code' => 'TÖRÖLT']),
            default => null,
        };
        try {
            $this->prepared(note: $reason === 'note' ? str_repeat('á', 251) : '');
            $this->fail('Invalid order must fail before POST.');
        } catch (ValidationException) {
            Http::assertNothingSent();
            $this->assertSame(0, ErpOrderApiAttempt::count());
        }
    }

    public static function invalidPayloads(): array
    {
        return array_map(fn ($reason) => [$reason], ['country', 'address', 'price', 'empty', 'reference', 'deleted', 'note']);
    }

    public function test_access_and_admin_email_are_rechecked_after_preparation(): void
    {
        [$entries, $revision] = $this->prepared();
        $this->admin->delete();
        try {
            app(ErpOrderApiService::class)->send($entries[0], 'Közös megjegyzés', false, $revision);
            $this->fail('Removed admin eligibility must block delivery.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        Http::assertNothingSent();
    }

    public function test_out_of_scope_or_mixed_season_selection_is_rejected_as_a_whole(): void
    {
        $denied = $this->order->replicate();
        $denied->season_id = Season::create(['code' => 'S28', 'name' => 'Másik', 'visible_to_partners' => true])->id;
        $denied->reference_number = 'DENIED';
        $denied->save();
        Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id, $denied->id])->assertForbidden();
        Http::assertNothingSent();
        $this->assertSame(0, ErpOrderApiAttempt::count());
    }

    public function test_foreign_prices_are_sent_without_conversion_and_redirects_are_not_followed(): void
    {
        $currency = Currency::create(['code' => 'EUR', 'name' => 'Euro', 'active' => true]);
        $this->list->update(['currency_id' => $currency->id]);
        $this->order->update(['currency_id' => $currency->id]);
        $this->order->partnerAddress->update(['country' => 'SK']);
        PriceListItem::where('product_id', $this->sku->product_id)->update(['net_price' => 12.34]);
        $this->apiStub = function ($request, $options) {
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertSame('EUR', $request['Create']['Cart']['Curid']);
            $this->assertSame('SK', $request['Create']['Cart']['CountryId']);
            $this->assertSame(12.34, $request['Create']['Cart']['Items'][0]['SelPrc']);

            return Http::response('', 302, ['Location' => 'https://other.example.test/steal']);
        };
        $this->assertSame('uncertain', $this->send()['status']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'other.example.test'));
    }

    #[DataProvider('tlsVerificationCases')]
    public function test_tls_exception_is_limited_to_the_exact_approved_staging_endpoint(string $environment, string $url, bool $verify): void
    {
        $this->app->detectEnvironment(fn () => $environment);
        ErpOrderApiSetting::current()->update(['endpoint_url' => $url]);
        $this->apiStub = function ($request, $options) use ($url, $verify) {
            $this->assertSame((string) new Uri($url), $request->url());
            $this->assertSame($verify, $options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(['Bearer private-test-token'], $request->header('Authorization'));

            return Http::response(['success' => true, 'sordid' => 331330], 200);
        };

        $this->assertSame('success', $this->send()['status']);
        Http::assertSentCount(1);
    }

    public static function tlsVerificationCases(): array
    {
        return [
            'approved staging endpoint' => ['staging', 'https://194.149.43.250/api/Order/create', false],
            'approved staging endpoint explicit port' => ['staging', 'https://194.149.43.250:443/api/Order/create', false],
            'production retains verification' => ['production', 'https://194.149.43.250/api/Order/create', true],
            'production explicit port retains verification' => ['production', 'https://194.149.43.250:443/api/Order/create', true],
            'local retains verification' => ['local', 'https://194.149.43.250/api/Order/create', true],
            'testing retains verification' => ['testing', 'https://194.149.43.250/api/Order/create', true],
            'other staging host' => ['staging', 'https://erp.example.test/orders', true],
            'other staging port' => ['staging', 'https://194.149.43.250:19620/api/Order/create', true],
            'other staging path' => ['staging', 'https://194.149.43.250/api/Order/other', true],
            'staging query is not allowlisted' => ['staging', 'https://194.149.43.250/api/Order/create?other=1', true],
            'similar staging host is not allowlisted' => ['staging', 'https://194.149.43.250.other.test/api/Order/create', true],
        ];
    }

    public function test_timeout_requires_a_new_confirmation_but_allows_an_explicit_resend(): void
    {
        $calls = 0;
        $this->apiStub = function () use (&$calls) {
            $calls++;
            throw new ConnectionException('timeout');
        };
        $this->assertSame('uncertain', $this->send()['status']);
        $this->assertSame(1, $calls);
        $this->apiStub = fn () => Http::response(['success' => true, 'sordid' => 331330]);
        $this->assertSame('success', $this->send(resend: true)['status']);
        $this->assertSame(2, ErpOrderApiAttempt::count());
        $this->assertSame(331330, $this->order->fresh()->sordid);
    }

    public function test_expired_in_flight_attempt_is_preserved_as_uncertain_before_confirmed_resend(): void
    {
        $this->send();
        $attempt = ErpOrderApiAttempt::first();
        $attempt->update(['status' => 'sending', 'started_at' => now()->subMinutes(3), 'finished_at' => null]);
        $this->assertSame('success', $this->send(resend: true)['status']);
        $this->assertSame('uncertain', $attempt->fresh()->status);
        $this->assertSame(2, ErpOrderApiAttempt::count());
    }

    public function test_invalid_second_order_prevents_the_entire_batch_from_starting(): void
    {
        $other = $this->order->replicate();
        $other->reference_number = 'VEK-005497';
        $other->save();
        // The second order has no items, even though the first one is valid.
        Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id, $other->id])
            ->call('start')->assertHasErrors()->assertSet('batch.started', false);
        Http::assertNothingSent();
        $this->assertSame(0, ErpOrderApiAttempt::count());
    }

    public function test_changed_season_cannot_start_a_prepared_batch(): void
    {
        $page = Livewire::test(OrderErpApiSubmission::class)->call('prepare', [$this->order->id]);
        $season = Season::create(['code' => 'S28', 'name' => 'Másik', 'visible_to_partners' => true]);
        session(['partner.season_id' => $season->id]);
        // The shared stale-season guard rejects the old tab before start() runs.
        $page->call('start')->assertNotFound();
        Http::assertNothingSent();
        $this->assertSame(0, ErpOrderApiAttempt::count());
    }

    public function test_success_is_retained_in_audit_if_the_order_disappears_during_the_request(): void
    {
        $this->apiStub = function () {
            DB::table('order_items')->where('order_id', $this->order->id)->delete();
            DB::table('orders')->where('id', $this->order->id)->delete();

            return Http::response(['success' => true, 'sordid' => 331330], 200);
        };
        $result = $this->send();
        $this->assertSame('accepted_order_missing', $result['status']);
        $this->assertSame(331330, $result['erp_sordid']);
        $this->assertDatabaseHas('erp_order_api_attempts', ['order_id' => $this->order->id,
            'reference_number' => 'VEK-005496', 'status' => 'accepted_order_missing', 'erp_sordid' => 331330]);
        Http::assertSentCount(1);
    }
}
