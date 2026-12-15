<?php

namespace App\Models;

use App\Finance\FinanceContext;
use App\Models\Concerns\HasFinanceScope;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Transaction extends Model
{
    use HasFinanceScope;
    use SoftDeletes;

    protected $fillable = [
        'created_by_user_id',
        'project_id',
        'finance_scope_id',
        'account_id',
        'sub_category_id',
        'type',
        'status',
        'name',
        'amount',
        'transaction_date',
        'due_date',
        'reference',
        'description',
        'receipt_path',
        'receipt_original_name',
        'receipt_mime',
        'receipt_size',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:3',
            'transaction_date' => 'date',
            'due_date' => 'date',
            'receipt_size' => 'integer',
        ];
    }

    private ?string $expectedAccountCurrency = null;

    public static function recordForCurrency(?string $currency, array $attributes): self
    {
        $entry = new static($attributes);
        $entry->expectedAccountCurrency = $currency;
        $entry->save();

        return $entry;
    }

    public function save(array $options = [])
    {
        if (! $this->account_id || ($this->exists && ! $this->isDirty('account_id'))) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options) {
            $account = Account::lockForMoneyWrite($this->getConnection(), (int) $this->account_id);
            $currency = strtoupper(trim((string) $account?->currency));
            if (! $account || $currency === '' || $currency === 'UNKNOWN') {
                throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
            }
            if (($this->exists && $this->currency_snapshot !== $currency)
                || ($this->expectedAccountCurrency !== null && strtoupper($this->expectedAccountCurrency) !== $currency)) {
                throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
            }
            app(MoneyAmountPrecision::class)->assertAllowed($this->getAttributes()['amount'], $currency);
            if (! $this->exists) {
                $this->currency_snapshot = $currency;
            }
            if ($account && ! $account->currency_locked_at) {
                $account->newQuery()->whereKey($account->id)->toBase()->update(['currency_locked_at' => now()]);
            }

            return parent::save($options);
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class)->withTrashed();
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function subCategory(): BelongsTo
    {
        return $this->belongsTo(SubCategory::class)->withTrashed();
    }

    public function teamSplits(): HasMany
    {
        return $this->hasMany(TeamTransactionSplit::class)->orderBy('id');
    }

    public function teamSplitRevisions(): HasMany
    {
        return $this->hasMany(TeamTransactionSplitRevision::class)->orderByDesc('version');
    }

    public function categoryOverrides(): HasMany
    {
        return $this->hasMany(TransactionCategoryOverride::class);
    }

    public function financeOperationLink(): HasOne
    {
        return $this->hasOne(FinanceOperationTransaction::class);
    }

    public function scopeWithinHistoricalCategoryScope(Builder $query, User $user, FinanceContext $context): Builder
    {
        return app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $user, $context);
    }

    public function scopeWithinCategoryScope(Builder $query, User $user, FinanceContext $context): Builder
    {
        return app(CategoryScopeService::class)->applyToTransactions($query, $user, $context);
    }
}
