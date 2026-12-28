<?php

namespace App\Services\Scopes;

/** Stable digest independent of JSON object key order in the database. */
final class CurrencyAuditFingerprint
{
    public function for(array $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_THROW_ON_ERROR));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) return $value;
        if (! array_is_list($value)) ksort($value);
        foreach ($value as $key => $child) $value[$key] = $this->canonical($child);

        return $value;
    }
}
