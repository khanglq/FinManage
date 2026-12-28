<?php

namespace App\Console\Commands;

use App\Services\Scopes\BusinessTimezoneInventory;
use Illuminate\Console\Command;

final class InventoryBusinessTimezones extends Command
{
    protected $signature = 'finmanage:timezones:inventory';

    protected $description = 'List scopes with missing or invalid business timezones without changing data';

    public function handle(BusinessTimezoneInventory $inventory): int
    {
        $this->line(json_encode($inventory->exceptions(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
