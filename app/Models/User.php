<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'phone', 'status', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasRoles, Notifiable, SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->exists && $user->isDirty('email') && Str::lower(trim((string) $user->getOriginal('email'))) !== Str::lower(trim((string) $user->email))) {
                $user->email_verified_at = null;
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function createdAccounts(): HasMany
    {
        return $this->hasMany(Account::class, 'created_by_user_id');
    }

    public function createdProjects(): HasMany
    {
        return $this->hasMany(Project::class, 'created_by_user_id');
    }

    public function createdTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'created_by_user_id');
    }

    public function createdBudgets(): HasMany
    {
        return $this->hasMany(Budget::class, 'created_by_user_id');
    }

    public function createdGoals(): HasMany
    {
        return $this->hasMany(Goal::class, 'created_by_user_id');
    }

    public function settings(): HasMany
    {
        return $this->hasMany(Setting::class);
    }
}
