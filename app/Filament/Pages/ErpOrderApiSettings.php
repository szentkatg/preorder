<?php

namespace App\Filament\Pages;

use App\Models\ErpOrderApiAttempt;
use App\Models\ErpOrderApiSetting;
use App\Services\Partner\ErpOrderApiSettingsService;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class ErpOrderApiSettings extends Page implements HasForms, HasTable
{
    use HasPageShield;
    use InteractsWithForms;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cloud-arrow-up';

    protected static string|\UnitEnum|null $navigationGroup = 'Rendszerbeállítások';

    protected static ?string $title = 'ERP rendelés API';

    protected string $view = 'filament.pages.erp-order-api-settings';

    public ?array $data = [];

    #[Locked]
    public int $loadedRevision = 0;

    #[Locked]
    public bool $hasAuthorization = false;

    public static function canAccess(): bool
    {
        return auth('web')->user()?->can('View:ErpOrderApiSettings') ?? false;
    }

    public function mount(): void
    {
        Gate::authorize('View:ErpOrderApiSettings');
        $this->loadSettings();
    }

    public function hydrate(): void
    {
        Gate::authorize('View:ErpOrderApiSettings');
    }

    private function loadSettings(): void
    {
        $setting = ErpOrderApiSetting::current();
        $this->loadedRevision = $setting->revision;
        $this->hasAuthorization = $setting->hasAuthorization();
        // Never put the stored secret into a Livewire snapshot or an HTML input.
        $this->form->fill($setting->only(['is_enabled', 'endpoint_url']) + ['authorization_header' => '']);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Toggle::make('is_enabled')->label('ERP API-beküldés engedélyezett'),
            TextInput::make('endpoint_url')->label('API URL (HTTPS)')->url()->maxLength(2048)
                ->helperText('A szerver erről a környezetről küldi a POST kéréseket erre a megbízható ERP-végpontra. Átirányítást nem követünk.'),
            TextInput::make('authorization_header')->label('Authorization fejléc teljes értéke')->password()->maxLength(4096)
                ->autocomplete('new-password')->helperText(fn () => $this->hasAuthorization
                    ? 'Van elmentett titkosított érték. Üresen hagyva megmarad; cseréhez írd be az új teljes értéket.'
                    : 'Például Bearer … vagy Basic …; az Authorization: mezőnevet ne írd elé. Titkosítva mentjük, nem jelenítjük meg újra.'),
        ])->statePath('data')->disabled(fn () => ! Gate::allows('Update:ErpOrderApiSettings'));
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('saveApiSettings')->label('Beállítások mentése')->requiresConfirmation()
            ->authorize(fn () => Gate::allows('Update:ErpOrderApiSettings'))
            ->modalDescription('Csak ennek a környezetnek az API-beállításait módosítja. Nem küld rendelést és nem teszteli a végpontot.')
            ->action(function (): void {
                try {
                    app(ErpOrderApiSettingsService::class)->update($this->form->getState(), $this->loadedRevision);
                } catch (ValidationException $exception) {
                    throw ValidationException::withMessages(['settings' => collect($exception->errors())->flatten()->first()]);
                }
                $this->loadSettings();
                Notification::make()->success()->title('ERP API-beállítások mentve')->send();
            })];
    }

    public function table(Table $table): Table
    {
        return $table->query(ErpOrderApiAttempt::query())->columns([
            TextColumn::make('started_at')->label('Küldés kezdete')->dateTime('Y.m.d. H:i:s', timezone: 'Europe/Budapest')->sortable(),
            TextColumn::make('reference_number')->label('Hivatkozási szám')->searchable(),
            TextColumn::make('partner_code')->label('Partnerkód')->searchable(),
            TextColumn::make('address_code')->label('Címkód'),
            TextColumn::make('status')->label('Eredmény')->badge()->formatStateUsing(fn ($state) => ErpOrderApiAttempt::STATUS_LABELS[$state] ?? $state),
            TextColumn::make('erp_sordid')->label('ERP sordid')->placeholder('—'),
            TextColumn::make('http_status')->label('HTTP'),
            TextColumn::make('user_email')->label('Képviselő')->searchable(),
            TextColumn::make('message')->label('Üzenet')->wrap(),
            TextColumn::make('request_id')->label('Kérésazonosító')->toggleable(isToggledHiddenByDefault: true),
        ])->filters([SelectFilter::make('status')->label('Eredmény')->options(ErpOrderApiAttempt::STATUS_LABELS)])
            ->defaultSort('id', 'desc')->defaultPaginationPageOption(25)
            ->recordActions([])->toolbarActions([])->recordAction(null)->recordUrl(null);
    }
}
