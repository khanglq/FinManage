<?php

namespace App\Models;

use App\Models\Concerns\HasScopedDateAnchors;
use Illuminate\Database\Eloquent\Model;

final class GoalProgressHistory extends Model
{
    use HasScopedDateAnchors;

    protected function scopedDateFields(): array { return ['recorded_on']; }
    protected function scopedDateEntityType(): string { return 'goal_progress_history'; }
    protected function scopedDateOwnerField(): string { return 'goal_id'; }
    protected function scopedDateScopeId(): int
    {
        return (int) Goal::on($this->getConnection()->getName())->findOrFail($this->goal_id)->finance_scope_id;
    }

    protected $table = 'goal_progress_history';

    protected $fillable = ['goal_id', 'actor_user_id', 'amount', 'recorded_on', 'idempotency_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'recorded_on' => 'date'];
    }
}
