<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\OrderResource;
use App\Models\Partner;
use App\Services\Orders\OrderReferenceNumbers;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    #[Locked]
    public ?string $suggestedReferenceNumber = null;

    #[Locked]
    public ?int $suggestionPartnerId = null;

    public function suggestReferenceNumber(?int $partnerId): ?string
    {
        $this->suggestionPartnerId = $partnerId;
        $partner = $partnerId ? Partner::find($partnerId) : null;
        try {
            return $this->suggestedReferenceNumber = $partner ? app(OrderReferenceNumbers::class)->suggest($partner) : null;
        } catch (ValidationException $error) {
            $this->addError('data.reference_number', $error->errors()['reference_number'][0]);

            return $this->suggestedReferenceNumber = null;
        }
    }

    protected function handleRecordCreation(array $data): Model
    {
        $automatic = $this->suggestionPartnerId === (int) $data['partner_id']
            && $this->suggestedReferenceNumber !== null && trim((string) $data['reference_number']) === $this->suggestedReferenceNumber;

        try {
            return app(OrderReferenceNumbers::class)->create($data, $automatic);
        } catch (ValidationException $error) {
            throw ValidationException::withMessages(['data.reference_number' => $error->errors()['reference_number'] ?? $error->getMessage()]);
        }
    }
}
