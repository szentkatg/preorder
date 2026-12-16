<?php

namespace App\Providers;

use App\Filament\Support\AdminTable;
use App\Filament\Support\AdminTableState;
use App\Http\Middleware\EnsurePartnerPortalIsAvailable;
use App\Http\Middleware\RequirePartnerSeason;
use App\Models\User;
use App\Services\Auth\LoginAuditRecorder;
use App\Services\Partner\OrderSummaryCacheVersion;
use App\Services\Pricing\PricingOperationCache;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Filament\Tables\Table;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(PricingOperationCache::class);
        $this->app->scoped(OrderSummaryCacheVersion::class);
        $this->app->bind(Table::class, AdminTable::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(Login::class, fn (Login $event) => app(LoginAuditRecorder::class)->record($event));
        Event::listen(QueryExecuted::class, fn (QueryExecuted $event) => app(OrderSummaryCacheVersion::class)->queryExecuted($event));
        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $event) => app(OrderSummaryCacheVersion::class)->rolledBack($event));
        Livewire::addPersistentMiddleware([EnsurePartnerPortalIsAvailable::class, RequirePartnerSeason::class]);
        Table::configureUsing(AdminTableState::configure(...));
        FilamentShield::prohibitDestructiveCommands($this->app->isProduction());

        Gate::before(function (mixed $user, string $ability, array $arguments): ?bool {
            if (! $user instanceof User) {
                return null;
            }

            static $rolesTableExists;

            $rolesTableExists ??= Schema::hasTable(
                (string) config('permission.table_names.roles', 'roles'),
            );

            if (! $rolesTableExists) {
                return null;
            }

            $superAdminRole = (string) config(
                'filament-shield.super_admin.name',
                'super_admin',
            );

            if (! $user->hasRole($superAdminRole)) {
                return null;
            }

            $authorizationTarget = $arguments[0] ?? null;

            if ($authorizationTarget instanceof Role
                || $authorizationTarget === Role::class
                || $authorizationTarget instanceof User
                || $authorizationTarget === User::class) {
                return null;
            }

            return true;
        });
    }
}
