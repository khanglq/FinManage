<?php

namespace App\Console\Commands;

use App\Services\Receipts\ReceiptStagingInventory;
use Illuminate\Console\Command;

class InventoryReceiptStaging extends Command
{
    protected $signature = 'finmanage:receipt-staging-inventory';

    protected $description = 'Report linked, uncommitted, expired and inconsistent receipt staging objects without deleting them';

    public function handle(ReceiptStagingInventory $inventory): int
    {
        $this->line(json_encode($inventory->items(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
