<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ErpOrderApiSetting extends Model
{
    protected $fillable = ['is_enabled', 'endpoint_url', 'authorization_header', 'revision', 'updated_by'];

    protected $hidden = ['authorization_header'];

    protected function casts(): array
    {
        return ['is_enabled' => 'boolean', 'authorization_header' => 'encrypted', 'revision' => 'integer'];
    }

    public static function current(): self
    {
        return static::findOrFail(1);
    }

    public function hasAuthorization(): bool
    {
        return filled($this->getRawOriginal('authorization_header'));
    }
}
