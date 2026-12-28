<?php

namespace App\Models\Concerns;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

trait HasPublishedPeriodSlot
{
    /** Scope lock must already be held. The conversion engine uses direct, fenced SQL. */
    protected function assertPublishedPeriodSlot(): void
    {
        $connection = $this->getConnection();
        if (! $connection->getSchemaBuilder()->hasColumn($this->getTable(), 'period_slot')) return;
        if ((int) $this->getAttribute('period_slot') !== 0) {
            throw new ConflictHttpException(__('lang.scope_change_in_progress'));
        }
        if ($this->exists && (int) $connection->table($this->getTable())->where('id', $this->getKey())
            ->lockForUpdate()->value('period_slot') !== 0) {
            throw new ConflictHttpException(__('lang.scope_change_in_progress'));
        }
    }
}
