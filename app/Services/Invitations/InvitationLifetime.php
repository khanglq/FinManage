<?php

namespace App\Services\Invitations;

use Carbon\CarbonInterface;
use InvalidArgumentException;

class InvitationLifetime
{
    public function expiresAt(): CarbonInterface
    {
        $value = config('finmanage.invitation.ttl_hours');
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('Invitation TTL must be a positive integer number of hours.');
        }

        return now()->addHours((int) $value);
    }
}
