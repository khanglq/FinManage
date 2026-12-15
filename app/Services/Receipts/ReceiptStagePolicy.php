<?php

namespace App\Services\Receipts;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final class ReceiptStagePolicy
{
    public function expiresAt(DateTimeInterface $createdAt, int $retentionHours, int $previewHours): DateTimeImmutable
    {
        if ($retentionHours < 1 || $retentionHours > 87600 || $previewHours < 1 || $retentionHours < $previewHours) {
            throw new InvalidArgumentException('Invalid receipt staging retention.');
        }

        return DateTimeImmutable::createFromInterface($createdAt)->modify('+'.$retentionHours.' hours');
    }

    public function state(bool $linked, DateTimeInterface $expiresAt, DateTimeInterface $now): string
    {
        if ($linked) {
            return 'linked';
        }

        return $now >= $expiresAt ? 'expired' : 'ready';
    }
}
