<?php

namespace App\Services\Partner;

use App\Models\ErpOrderApiSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ErpOrderApiSettingsService
{
    public function update(array $input, int $revision): ErpOrderApiSetting
    {
        Gate::authorize('Update:ErpOrderApiSettings');
        $data = Validator::make($input, [
            'is_enabled' => ['required', 'boolean'],
            'endpoint_url' => ['nullable', 'string', 'max:2048', function ($attribute, $value, $fail): void {
                if (! $this->validUrl($value)) {
                    $fail('Érvényes HTTPS API URL szükséges, beágyazott jelszó, vezérlőkarakter és fragmentum nélkül.');
                }
            }],
            'authorization_header' => ['nullable', 'string', 'max:4096', 'not_regex:/[\x00-\x1F\x7F]/'],
        ])->validate();

        return DB::transaction(function () use ($data, $revision): ErpOrderApiSetting {
            $setting = ErpOrderApiSetting::lockForUpdate()->findOrFail(1);
            if ($setting->revision !== $revision) {
                throw ValidationException::withMessages(['settings' => 'A beállítást más már módosította. Töltsd újra az oldalt.']);
            }
            $newAuthorization = trim($data['authorization_header'] ?? '');
            if ($data['is_enabled'] && (blank($data['endpoint_url'] ?? null) || ($newAuthorization === '' && ! $setting->hasAuthorization()))) {
                throw ValidationException::withMessages(['settings' => 'Bekapcsoláshoz API URL és Authorization érték is szükséges.']);
            }
            $setting->fill(['is_enabled' => $data['is_enabled'], 'endpoint_url' => $data['endpoint_url'] ?? null,
                'updated_by' => auth('web')->id(), 'revision' => $revision + 1]);
            if ($newAuthorization !== '') {
                $setting->authorization_header = $newAuthorization;
            }
            $setting->save();

            return $setting;
        });
    }

    public function validUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) !== false && ! preg_match('/[\x00-\x20\x7F]/', $url)
            && is_array($parts) && ($parts['scheme'] ?? '') === 'https' && filled($parts['host'] ?? null)
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment']);
    }
}
