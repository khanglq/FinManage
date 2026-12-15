<?php

namespace App\Services\Scopes;

use InvalidArgumentException;

final class IdentityTransactionPolicy
{
    public function attempts(): int
    {
        $value = config('finmanage.identity.transaction_attempts');
        if ((! is_int($value) && ! is_string($value)) || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]) === false) {
            throw new InvalidArgumentException('Identity transaction attempts must be an integer between 1 and 100.');
        }

        return (int) $value;
    }
}
