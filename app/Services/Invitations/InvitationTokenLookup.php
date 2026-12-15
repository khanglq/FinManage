<?php

namespace App\Services\Invitations;

use App\Models\FinanceScopeInvitation;
use Illuminate\Support\Facades\Hash;

final class InvitationTokenLookup
{
    public function find(string $token): ?FinanceScopeInvitation
    {
        if ($token === '' || strlen($token) > 1024) {
            return null;
        }

        $indexed = FinanceScopeInvitation::query()->with(['financeScope', 'role'])
            ->where('token_digest', hash('sha256', $token))->first();

        return $indexed && Hash::check($token, $indexed->token_hash) ? $indexed : null;
    }
}
