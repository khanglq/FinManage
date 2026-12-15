<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class GoalProgressHistory extends Model
{
    protected $table = 'goal_progress_history';

    protected $fillable = ['goal_id', 'actor_user_id', 'amount', 'recorded_on', 'idempotency_key'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:3', 'recorded_on' => 'date'];
    }
}
