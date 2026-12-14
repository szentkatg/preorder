<?php

namespace App\Filament\Resources\PartnerUsers\Schemas;

use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerUser;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class PartnerUserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('partner_id')
                    ->label('Partner')
                    ->relationship('partner', 'name')
                    ->getOptionLabelFromRecordUsing(
                        fn (Partner $record): string => "{$record->erp_partner_code} - {$record->name}"
                    )
                    ->searchable(['erp_partner_code', 'name'])
                    ->preload()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn ($set) => $set('addresses', [])),

                Select::make('role')
                    ->label('Szerepkör')
                    ->options([
                        PartnerUser::ROLE_PARTNER_ADMIN => 'Partner admin - minden saját cím',
                        PartnerUser::ROLE_ADDRESS_USER => 'Cím felhasználó - kijelölt címek',
                        PartnerUser::ROLE_SALES_REP => 'Területi képviselő',
                    ])
                    ->default(PartnerUser::ROLE_PARTNER_ADMIN)
                    ->required()
                    ->live(),

                TextInput::make('name')
                    ->label('Név')
                    ->required()
                    ->maxLength(255),

                TextInput::make('email')
                    ->label('Email')
                    ->email()
                    ->required()
                    ->maxLength(255),

                TextInput::make('password')
                    ->label('Jelszó')
                    ->password()
                    ->revealable()
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->maxLength(255),

                Toggle::make('active')
                    ->label('Aktív')
                    ->default(true)
                    ->required(),

                Select::make('addresses')
                    ->label('Engedélyezett címek')
                    ->relationship(
                        name: 'addresses',
                        titleAttribute: 'addrid',
                        modifyQueryUsing: fn ($query, $get) => $query
                            ->where('partner_id', $get('partner_id'))
                            ->orderBy('addrid')
                    )
                    ->getOptionLabelFromRecordUsing(function (PartnerAddress $record): string {
                        $fullAddress = trim(implode(' ', array_filter([
                            $record->country,
                            $record->zip,
                            $record->city,
                            $record->street,
                        ])));

                        return trim(implode(' - ', array_filter([
                            $record->addrid,
                            $record->name,
                            $fullAddress,
                        ])));
                    })
                    ->getOptionLabelUsing(function ($value): ?string {
                        $address = PartnerAddress::find($value);

                        if (! $address) {
                            return null;
                        }

                        return trim(implode(' - ', array_filter([
                            $address->addrid,
                            $address->name,
                        ])));
                    })
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->disabled(fn ($get): bool => blank($get('partner_id')))
                    ->visible(fn ($get): bool => in_array($get('role'), [
                        PartnerUser::ROLE_ADDRESS_USER,
                        PartnerUser::ROLE_SALES_REP,
                    ], true))
                    ->helperText('Cím felhasználónál kötelező megadni, mely címekhez férhet hozzá.'),

                Select::make('additionalAddresses')
                    ->label('Poolból csatolt további címek')
                    ->relationship('additionalAddresses', 'addrid',
                        modifyQueryUsing: fn ($query, ?PartnerUser $record) => $query
                            ->whereHas('additionalUsers', fn ($query) => $query->whereKey($record?->id ?? 0))->orderBy('addrid'))
                    ->getOptionLabelFromRecordUsing(fn (PartnerAddress $record): string => $record->partner?->erp_partner_code.' — '.$record->addrid.' — '.$record->name)
                    ->multiple()->searchable()->preload()->visible(fn (?PartnerUser $record): bool => $record !== null)
                    ->helperText('Csak a felsorolt címekre érvényes, nem a teljes partnerre. Eltávolítás és Mentés után a külön hozzáférés megszűnik. Új csatolás az ERP-partnerpool Átvétel ablakában hagyható jóvá; a saját partner és a korábbi képviselői beállítások változatlanok.'),

                Select::make('partners')
                    ->label('Engedélyezett partnerek és képviselői partnerkörök')
                    ->hintAction(
                        Action::make('clearPartnerAssignments')
                            ->label('Összes hozzárendelés törlése')
                            ->icon('heroicon-o-trash')
                            ->color('danger')
                            ->visible(fn (Get $get, string $operation): bool => in_array($operation, ['create', 'edit'], true)
                                && $get('role') === PartnerUser::ROLE_SALES_REP)
                            ->requiresConfirmation()
                            ->modalHeading('Összes partner-hozzárendelés törlése?')
                            ->modalDescription(fn (Get $get): string => 'Az összes ('.count((array) $get('partners')).' db) közvetlen partner- és képviselői partnerkör-kijelölést eltávolítod erről az adatlapról. '
                                .'A törlés csak a Mentés gombbal válik véglegessé. A partnertörzs, a saját partner és a címhozzárendelések nem változnak; az ezekből eredő hozzáférés megmaradhat.')
                            ->modalSubmitActionLabel('Összes kijelölés törlése')
                            ->modalCancelActionLabel('Mégse')
                            ->action(fn (Set $set) => $set('partners', []))
                    )
                    ->relationship(
                        name: 'partners',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn ($query) => $query->withCount('representedPartners')->orderBy('name')
                    )
                    ->getOptionLabelFromRecordUsing(fn (Partner $record): string => (filled($record->erp_partner_code) ? $record->erp_partner_code.' - '.$record->name : $record->name)
                        .(filled($record->erp_partner_code) && ($record->represented_partners_count ?? 0) > 0
                            ? ' — teljes partnerkör ('.$record->represented_partners_count.' partner)' : ''))
                    ->multiple()
                    ->searchable(['erp_partner_code', 'name'])
                    ->preload()
                    ->visible(fn ($get): bool => $get('role') === PartnerUser::ROLE_SALES_REP)
                    ->helperText('A kijelölt képviselő ERP-kódjához tartozó teljes partnerkör automatikusan elérhetővé válik, a később felvett partnerekkel együtt. Ugyanaz a képviselő több felhasználóhoz is hozzárendelhető. Az egyedi partnerkijelölések megmaradnak.'),
            ]);
    }
}
