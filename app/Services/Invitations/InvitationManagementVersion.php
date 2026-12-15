<?php

namespace App\Services\Invitations;

use App\Models\FinanceScopeInvitation;
use Illuminate\Validation\ValidationException;

final class InvitationManagementVersion
{
    public function assertCurrent(FinanceScopeInvitation $invitation, mixed $version): void
    {
        if (! is_string($version) || ! hash_equals($invitation->managementVersion(), $version)) {
            throw ValidationException::withMessages(['invitation' => __('lang.invitation_cannot_revoke')]);
        }
    }
}
