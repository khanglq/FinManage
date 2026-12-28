<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/** Called in the same database transaction as the source transaction write. */
final class TransactionTimeAnchors
{
    /** @return array<string, array{next: LocalDateAnchor|null, legacy_before: ?array}> */
    public function prepare(Model $transaction, array $fields = ['transaction_date', 'due_date'], ?int $scopeId = null, string $entityType = 'transaction', array $sources = [], array $choices = []): array
    {
        $changes = [];
        $scopeId ??= (int) $transaction->finance_scope_id;
        foreach ($choices as $field => $choice) {
            if (! is_string($field) || ! in_array($field, $fields, true)
                || ! is_array($choice)
                || ($transaction->exists && ! $transaction->isDirty($field))
                || $transaction->getAttribute($field) === null) {
                throw ValidationException::withMessages(['date_resolution' => __('validation.date', ['attribute' => 'date_resolution'])]);
            }
        }
        foreach ($fields as $field) {
            if ($transaction->exists && ! $transaction->isDirty($field)) {
                continue;
            }
            $scope = FinanceScope::on($transaction->getConnection()->getName())->findOrFail($scopeId);
            $legacyBefore = null;
            $original = $transaction->getRawOriginal($field);
            if ($transaction->exists && $original !== null) {
                $existing = $transaction->getConnection()->table('scope_time_anchors')
                    ->where('entity_type', $entityType)->where('entity_id', $transaction->id)
                    ->where('field_key', $field)->lockForUpdate()->exists();
                if (! $existing) {
                    if (! app(BusinessTimezone::class)->hasVerifiedLegacySource($scope)) {
                        throw ValidationException::withMessages([$field => __('lang.scope_timezone_legacy_unconfirmed')]);
                    }
                    try {
                        $old = LocalDateAnchor::fromDate(substr((string) $original, 0, 10), $scope->business_timezone);
                    } catch (\InvalidArgumentException) {
                        throw ValidationException::withMessages([$field => __('lang.scope_timezone_legacy_unconfirmed')]);
                    }
                    $legacyBefore = ['instant_utc' => $old->utc()->format('Y-m-d H:i:s.u'),
                        'source_kind' => 'local_midnight', 'original_local_date' => $old->originalDate(),
                        'origin_zone' => $old->originZone(), 'origin_offset_seconds' => $old->originOffsetSeconds(),
                        'zone_rules_version' => timezone_version_get(), 'source_revision' => 0];
                }
            }
            $date = $transaction->getAttribute($field)?->toDateString();
            if ($date === null) {
                $changes[$field] = ['next' => null, 'legacy_before' => $legacyBefore];
                continue;
            }
            try {
                $source = ! $transaction->exists ? ($sources[$field] ?? ($field === 'transaction_date' && $transaction instanceof Transaction ? $transaction->sourceDateAnchor() : null)) : null;
                if ($source && $source->inZone((string) $scope->business_timezone)->format('Y-m-d') !== $date) {
                    throw new \InvalidArgumentException('The linked date must project from its source instant.');
                }
                $choice = $choices[$field] ?? null;
                if ($source && $choice !== null) throw new \InvalidArgumentException('A linked source cannot be overridden.');
                if ($choice !== null) {
                    if (! is_array($choice) || ! is_string($choice['time'] ?? null)
                        || filter_var($choice['offset_seconds'] ?? null, FILTER_VALIDATE_INT) === false) {
                        throw new \InvalidArgumentException('Invalid explicit local-time choice.');
                    }
                    $source = LocalDateAnchor::fromExplicit($date, (string) $scope->business_timezone,
                        $choice['time'], (int) $choice['offset_seconds']);
                }
                $changes[$field] = ['next' => $source ?? LocalDateAnchor::fromUserDate($date, (string) $scope->business_timezone),
                    'legacy_before' => $legacyBefore];
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages([$field => ScopeDateError::message($date, (string) $scope->business_timezone)]);
            }
        }

        return $changes;
    }

    /** @param array<string, array{next: LocalDateAnchor|null, legacy_before: ?array}> $changes */
    public function save(Model $transaction, array $changes, ?int $scopeId = null, string $entityType = 'transaction'): void
    {
        $connection = $transaction->getConnection();
        $scopeId ??= (int) $transaction->finance_scope_id;
        foreach ($changes as $field => $change) {
            $anchor = $change['next'];
            $query = $connection->table('scope_time_anchors')->where('entity_type', $entityType)
                ->where('entity_id', $transaction->id)->where('field_key', $field);
            $before = (clone $query)->lockForUpdate()->first();
            if ($before) {
                $connection->table('scope_time_anchor_history')->insert([
                    'scope_id' => $before->scope_id, 'entity_type' => $entityType, 'entity_id' => $transaction->id,
                    'field_key' => $field, 'before_state' => json_encode($before, JSON_THROW_ON_ERROR),
                    'source_revision' => $before->source_revision,
                    'change_kind' => $anchor === null ? 'cleared' : 'replaced', 'created_at' => now(),
                ]);
            } elseif ($change['legacy_before'] !== null) {
                $connection->table('scope_time_anchor_history')->insert([
                    'scope_id' => $scopeId, 'entity_type' => $entityType, 'entity_id' => $transaction->id,
                    'field_key' => $field, 'before_state' => json_encode($change['legacy_before'], JSON_THROW_ON_ERROR),
                    'source_revision' => 0, 'change_kind' => $anchor === null ? 'cleared' : 'replaced', 'created_at' => now(),
                ]);
            }
            if ($anchor === null) {
                if ($before) {
                    $query->delete();
                }
                continue;
            }
            $priorRevision = $before ? (int) $before->source_revision : (int) $connection->table('scope_time_anchor_history')
                ->where('entity_type', $entityType)->where('entity_id', $transaction->id)->where('field_key', $field)
                ->max('source_revision');
            $data = [
                'scope_id' => $scopeId,
                'instant_utc' => $anchor->utc()->format('Y-m-d H:i:s.u'),
                'source_kind' => $anchor->sourceKind(), 'original_local_date' => $anchor->originalDate(),
                'origin_zone' => $anchor->originZone(), 'origin_offset_seconds' => $anchor->originOffsetSeconds(),
                'zone_rules_version' => timezone_version_get(), 'source_revision' => $priorRevision + 1,
                'updated_at' => now(),
            ];
            if ($before) {
                $query->update($data);
            } else {
                $connection->table('scope_time_anchors')->insert([...$data, 'entity_type' => $entityType,
                    'entity_id' => $transaction->id, 'field_key' => $field, 'created_at' => now()]);
            }
        }
    }
}
