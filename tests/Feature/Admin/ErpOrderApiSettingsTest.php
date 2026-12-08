<?php

namespace Tests\Feature\Admin;

use App\Filament\Pages\ErpOrderApiSettings;
use App\Models\ErpOrderApiSetting;
use App\Models\User;
use App\Services\Partner\ErpOrderApiSettingsService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ErpOrderApiSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8))]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Http::preventStrayRequests();
        Http::fake();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user, 'web');

        return $user;
    }

    public function test_new_api_is_disabled_and_credentials_are_encrypted_and_never_redisplayed(): void
    {
        $this->admin();
        $this->assertFalse(ErpOrderApiSetting::current()->is_enabled);
        Livewire::test(ErpOrderApiSettings::class)->fillForm(['is_enabled' => true,
            'endpoint_url' => 'https://erp.example.test/orders', 'authorization_header' => 'Bearer secret-only-for-api'])
            ->callAction('saveApiSettings')->assertHasNoErrors();
        $setting = ErpOrderApiSetting::current();
        $this->assertTrue($setting->is_enabled);
        $this->assertSame('Bearer secret-only-for-api', $setting->authorization_header);
        $this->assertStringNotContainsString('secret-only-for-api', $setting->getRawOriginal('authorization_header'));
        $this->assertArrayNotHasKey('authorization_header', $setting->toArray());
        $page = Livewire::test(ErpOrderApiSettings::class)->assertSet('hasAuthorization', true)->assertSet('data.authorization_header', '');
        $this->assertStringNotContainsString('secret-only-for-api', $page->html());
        $page->fillForm(['is_enabled' => true, 'endpoint_url' => 'https://erp.example.test/new', 'authorization_header' => ''])
            ->callAction('saveApiSettings')->assertHasNoErrors();
        $this->assertSame('Bearer secret-only-for-api', ErpOrderApiSetting::current()->authorization_header);
        $this->assertSame(3, ErpOrderApiSetting::current()->revision);
        Http::assertNothingSent();
    }

    public function test_view_and_update_permissions_are_separate_and_enforced_on_save(): void
    {
        $reader = User::factory()->create();
        $this->actingAs($reader, 'web');
        Livewire::test(ErpOrderApiSettings::class)->assertForbidden();
        $reader->givePermissionTo(Permission::findOrCreate('View:ErpOrderApiSettings', 'web'));
        Livewire::test(ErpOrderApiSettings::class)->assertSuccessful()->mountAction('saveApiSettings')->assertActionNotMounted();
        $this->expectException(AuthorizationException::class);
        app(ErpOrderApiSettingsService::class)->update(['is_enabled' => false], 1);
    }

    public function test_stale_settings_revision_cannot_overwrite_another_admins_change(): void
    {
        $this->admin();
        app(ErpOrderApiSettingsService::class)->update(['is_enabled' => false], 1);
        $this->expectException(ValidationException::class);
        app(ErpOrderApiSettingsService::class)->update(['is_enabled' => false, 'endpoint_url' => 'https://other.example.test'], 1);
    }

    public function test_enabling_without_credentials_shows_a_visible_settings_error(): void
    {
        $this->admin();
        Livewire::test(ErpOrderApiSettings::class)->fillForm(['is_enabled' => true,
            'endpoint_url' => 'https://erp.example.test/orders', 'authorization_header' => ''])
            ->callAction('saveApiSettings')->assertHasErrors(['settings']);
        $this->assertFalse(ErpOrderApiSetting::current()->is_enabled);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_endpoints_and_header_injection_are_rejected(array $overrides): void
    {
        $this->admin();
        $this->expectException(ValidationException::class);
        app(ErpOrderApiSettingsService::class)->update(array_replace(['is_enabled' => true,
            'endpoint_url' => 'https://erp.example.test/orders', 'authorization_header' => 'Bearer test'], $overrides), 1);
    }

    public static function invalidSettings(): array
    {
        return [
            'no endpoint' => [['endpoint_url' => null]],
            'no authorization' => [['authorization_header' => '']],
            'http' => [['endpoint_url' => 'http://erp.example.test/orders']],
            'userinfo' => [['endpoint_url' => 'https://user:password@erp.example.test/orders']],
            'fragment' => [['endpoint_url' => 'https://erp.example.test/orders#secret']],
            'file' => [['endpoint_url' => 'file:///etc/passwd']],
            'header injection' => [['authorization_header' => "Bearer test\r\nX-Injected: yes"]],
        ];
    }
}
