<?php

namespace App\Models;

use App\Models\Concerns\HasScopedDateAnchors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceCategoryMapping extends Model
{
    use HasScopedDateAnchors;

    protected function scopedDateFields(): array { return ['effective_from', 'effective_to']; }
    protected function scopedDateEntityType(): string { return 'finance_category_mapping'; }
    protected function scopedDateScopeId(): int { return (int) $this->target_scope_id; }
    protected function scopedDateOwnerField(): string { return 'target_scope_id'; }

    public function delete()
    {
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $this->target_scope_id], function () {
            $connection = $this->getConnection();
            $query = $connection->table('scope_time_anchors')->where('entity_type', 'finance_category_mapping')
                ->where('entity_id', $this->id);
            $anchors = (clone $query)->lockForUpdate()->get();
            $deleted = parent::delete();
            if ($deleted) {
                foreach ($anchors as $anchor) {
                    $connection->table('scope_time_anchor_history')->insert([
                        'scope_id' => $anchor->scope_id, 'entity_type' => $anchor->entity_type, 'entity_id' => $anchor->entity_id,
                        'field_key' => $anchor->field_key, 'before_state' => json_encode($anchor, JSON_THROW_ON_ERROR),
                        'source_revision' => $anchor->source_revision, 'change_kind' => 'deleted', 'created_at' => now(),
                    ]);
                }
                if ($anchors->isNotEmpty()) {
                    $query->delete();
                }
            }

            return $deleted;
        }, $this->getConnection());
    }

    protected $fillable = [
        'source_sub_category_id',
        'target_scope_id',
        'target_sub_category_id',
        'mapping_type',
        'allocation_percent',
        'priority',
        'effective_from',
        'effective_to',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'allocation_percent' => 'decimal:2',
            'priority' => 'integer',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }

    public function sourceSubCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class, 'source_sub_category_id')->withTrashed();
    }

    public function targetScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class, 'target_scope_id');
    }

    public function targetSubCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class, 'target_sub_category_id')->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
