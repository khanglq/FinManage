<?php

namespace App\Models\Concerns;

use App\Services\Scopes\LocalDateAnchor;
use App\Services\Scopes\ScopeWriteFence;
use App\Services\Scopes\TransactionTimeAnchors;
use Illuminate\Validation\ValidationException;

/** Persist each business DATE and its source instant atomically. */
trait HasScopedDateAnchors
{
    use HasDateResolutionChoices;
    private array $dateAnchorSources = [];

    /** @param array<string, mixed> $attributes */
    public static function createWithDateAnchor(string $field, LocalDateAnchor $anchor, array $attributes): static
    {
        $record = new static($attributes);
        $record->dateAnchorSources[$field] = $anchor;
        $record->save();

        return $record;
    }

    /** @return list<string> */
    abstract protected function scopedDateFields(): array;

    abstract protected function scopedDateEntityType(): string;

    protected function scopedDateScopeId(): int
    {
        return (int) $this->finance_scope_id;
    }

    protected function scopedDateOwnerField(): string
    {
        return 'finance_scope_id';
    }

    public function save(array $options = [])
    {
        $owner = $this->scopedDateOwnerField();
        if ($this->exists && $this->isDirty($owner)) {
            throw ValidationException::withMessages([$owner => __('lang.transaction_scope_transfer_unavailable')]);
        }
        $fields = $this->scopedDateFields();
        $scopeId = $this->scopedDateScopeId();
        $wrote = false;
        return app(ScopeWriteFence::class)->run([$scopeId], function () use ($options, $fields, $scopeId, &$wrote) {
            if (method_exists($this, 'assertPublishedPeriodSlot')) $this->assertPublishedPeriodSlot();
            $before = $this->getRawOriginal();
            $wasNew = ! $this->exists;
            $anchors = app(TransactionTimeAnchors::class);
            $entityType = $this->scopedDateEntityType();
            $choices = $this->dateResolutionChoices;
            $this->dateResolutionChoices = [];
            $changes = ! $this->exists || $this->isDirty($fields) || $choices !== []
                ? $anchors->prepare($this, $fields, $scopeId, $entityType, $this->dateAnchorSources, $choices) : [];
            $saved = parent::save($options);
            if ($saved && $changes !== []) {
                $anchors->save($this, $changes, $scopeId, $entityType);
            }

            $wrote = $saved && ($wasNew || $before !== $this->getRawOriginal());

            return $saved;
        }, $this->getConnection(), didWrite: function () use (&$wrote): bool { return $wrote; });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }
        return app(ScopeWriteFence::class)->run([$this->scopedDateScopeId()], function () {
            if (method_exists($this, 'assertPublishedPeriodSlot')) $this->assertPublishedPeriodSlot();

            return parent::delete();
        }, $this->getConnection());
    }
}
