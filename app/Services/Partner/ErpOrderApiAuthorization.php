<?php

namespace App\Services\Partner;

use App\Models\PartnerUser;
use App\Models\User;

class ErpOrderApiAuthorization
{
    public function adminFor(?PartnerUser $user): ?User
    {
        if (! $user?->active || $user->role !== PartnerUser::ROLE_SALES_REP || blank($user->email)) {
            return null;
        }

        return User::whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($user->email))])->first();
    }

    public function authorize(): array
    {
        $partner = PartnerUser::find(auth('partner')->id());
        $admin = $this->adminFor($partner);
        abort_unless($partner && $admin, 403);

        return [$partner, $admin];
    }
}
