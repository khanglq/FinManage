<?php

namespace App\Models\Concerns;

use App\Services\Scopes\ScopeWriteFence;

/** Keep scoped model writes synchronized with changes to scope settings. */
trait HasScopeWriteFence
{
    public function save(array $options = [])
    {
        $scopeIds = [(int) $this->finance_scope_id];
        if ($this->exists && $this->isDirty('finance_scope_id')) {
            $scopeIds[] = (int) $this->getRawOriginal('finance_scope_id');
        }

        $wrote = false;
        return app(ScopeWriteFence::class)->run($scopeIds, function () use ($options, &$wrote) {
            $before = $this->getRawOriginal();
            $wasNew = ! $this->exists;
            $saved = parent::save($options);
            $wrote = $saved && ($wasNew || $before !== $this->getRawOriginal());

            return $saved;
        }, $this->getConnection(), didWrite: function () use (&$wrote): bool { return $wrote; });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return app(ScopeWriteFence::class)->run([(int) $this->finance_scope_id], fn () => parent::delete(), $this->getConnection());
    }
}
