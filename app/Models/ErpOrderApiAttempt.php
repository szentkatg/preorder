<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErpOrderApiAttempt extends Model
{
    public const STATUS_LABELS = ['sending' => 'Küldés folyamatban', 'success' => 'Sikeres', 'rejected' => 'ERP elutasította',
        'uncertain' => 'Bizonytalan – ellenőrizendő', 'accepted_order_missing' => 'ERP elfogadta, helyi rendelés hiányzik'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime', 'resend_confirmed' => 'boolean',
            'http_status' => 'integer', 'erp_sordid' => 'integer'];
    }
}
