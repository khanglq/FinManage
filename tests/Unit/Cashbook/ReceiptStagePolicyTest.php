<?php

namespace Tests\Unit\Cashbook;

use App\Services\Receipts\ReceiptStagePolicy;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ReceiptStagePolicyTest extends TestCase
{
    public function test_uncommitted_receipt_expires_at_the_boundary_but_linked_receipt_does_not(): void
    {
        $policy = new ReceiptStagePolicy;
        $created = new DateTimeImmutable('2026-12-01T00:00:00+00:00');
        $expires = $policy->expiresAt($created, 48, 24);

        self::assertSame('ready', $policy->state(false, $expires, $expires->modify('-1 second')));
        self::assertSame('expired', $policy->state(false, $expires, $expires));
        self::assertSame('linked', $policy->state(true, $expires, $expires->modify('+1 year')));
    }

    public function test_retention_cannot_expire_before_an_import_preview(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ReceiptStagePolicy)->expiresAt(new DateTimeImmutable('2026-12-01T00:00:00+00:00'), 23, 24);
    }
}
