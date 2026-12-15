<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceScopeInvitation extends Model
{
    public ?string $plainToken = null;

    protected $fillable = [
        'finance_scope_id',
        'email',
        'role_id',
        'role_key',
        'invited_by_user_id',
        'status',
        'token_hash',
        'token_digest',
        'expires_at',
        'accepted_at',
        'declined_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'declined_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function managementVersion(): string
    {
        return hash_hmac('sha256', $this->getKey().'|'.$this->token_hash, (string) config('app.key'));
    }

    public function financeScope(): BelongsTo
    {
        return $this->belongsTo(FinanceScope::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }
}
