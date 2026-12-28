<?php

namespace App\Models;

use App\Finance\FinanceContext;
use App\Models\Concerns\HasFinanceScope;
use App\Models\Concerns\HasDateResolutionChoices;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Scopes\LocalDateAnchor;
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
    use HasDateResolutionChoices;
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
    private ?LocalDateAnchor $sourceDateAnchor = null;

    /** Create a linked leg whose date is the projection of an existing source instant. */
    public static function recordForDateAnchor(LocalDateAnchor $anchor, array $attributes): self
    {
        $entry = new static($attributes);
        $entry->sourceDateAnchor = $anchor;
        $entry->save();

        return $entry;
    }

    public function sourceDateAnchor(): ?LocalDateAnchor
    {
        return $this->sourceDateAnchor;
    }

    public static function recordForCurrency(?string $currency, array $attributes, array $dateResolutions = []): self
    {
        $entry = new static($attributes);
        $entry->expectedAccountCurrency = $currency;
        $entry->chooseDateResolutions($dateResolutions);
        $entry->save();

        return $entry;
    }

    public function save(array $options = [])
    {
        if ($this->exists && $this->isDirty('finance_scope_id')) {
            throw ValidationException::withMessages(['finance_scope_id' => __('lang.transaction_scope_transfer_unavailable')]);
        }
        $dateChanged = ! $this->exists || $this->isDirty(['transaction_date', 'due_date']);
        $accountChanged = $this->account_id && (! $this->exists || $this->isDirty('account_id'));
        $wrote = false;
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $this->finance_scope_id], function () use ($options, $dateChanged, $accountChanged, &$wrote) {
            $before = $this->getRawOriginal();
            $wasNew = ! $this->exists;
            $anchors = app(\App\Services\Scopes\TransactionTimeAnchors::class);
            $choices = $this->dateResolutionChoices;
            $this->dateResolutionChoices = [];
            $changes = $dateChanged || $choices !== [] ? $anchors->prepare($this, choices: $choices) : [];
            $moneyChanged = ! $this->exists || $this->isDirty(['amount', 'account_id', 'type', 'status', 'currency_snapshot']);
            if ($moneyChanged) {
                $scopeCurrency = $this->getConnection()->table('finance_scopes')
                    ->where('id', $this->finance_scope_id)->value('currency_code');
                if ($scopeCurrency === null || ($this->exists && $this->currency_snapshot !== $scopeCurrency)) {
                    throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
                }
            }
            if ($accountChanged) {
                $account = Account::lockForMoneyWrite($this->getConnection(), (int) $this->account_id);
                $currency = strtoupper(trim((string) $account?->currency));
                if (! $account || $currency === '' || $currency === 'UNKNOWN') {
                    throw ValidationException::withMessages(['account_id' => __('lang.transaction_currency_mismatch')]);
                }
                $scopeCurrency = $this->getConnection()->table('finance_scopes')
                    ->where('id', $this->finance_scope_id)->value('currency_code');
                if ($scopeCurrency === null || $scopeCurrency !== $currency) {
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
                if (! $account->currency_locked_at) {
                    $account->newQuery()->whereKey($account->id)->toBase()->update(['currency_locked_at' => now()]);
                }
            }

            $saved = parent::save($options);
            if ($saved && $changes !== []) {
                $anchors->save($this, $changes);
            }
            $wrote = $saved && ($wasNew || $before !== $this->getRawOriginal());
            return $saved;
        }, $this->getConnection(), didWrite: function () use (&$wrote): bool { return $wrote; });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $this->finance_scope_id],
            fn () => parent::delete(), $this->getConnection());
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
        return $this->hasMany(TeamTransactionSplit::class)
            ->where('status', '!=', TeamTransactionSplit::STATUS_SUPERSEDED)->orderBy('id');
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

    public function transactionDateAnchor(): HasOne
    {
        return $this->hasOne(ScopeTimeAnchor::class, 'entity_id')
            ->where('entity_type', 'transaction')->where('field_key', 'transaction_date');
    }

    public function scopeWithinHistoricalCategoryScope(Builder $query, User $user, FinanceContext $context): Builder
    {
        return app(CategoryScopeService::class)->includingArchived()->applyToTransactions($query, $user, $context);
    }

    public function scopeWithinCategoryScope(Builder $query, User $user, FinanceContext $context): Builder
    {
        return app(CategoryScopeService::class)->applyToTransactions($query, $user, $context);
    }

    public function scopeWhereEffectiveDate(Builder $query, string $operator, string $date): Builder
    {
        $plannedTypes = ['upcoming_income', 'upcoming_expense'];
        return $query->where(fn (Builder $outer) => $outer
            ->where(fn (Builder $planned) => $planned->whereIn('transactions.type', $plannedTypes)
                ->whereDate('transactions.due_date', $operator, $date))
            ->orWhere(fn (Builder $actual) => $actual->whereNotIn('transactions.type', $plannedTypes)
                ->whereDate('transactions.transaction_date', $operator, $date)));
    }

    public function effectiveDate(): ?\Carbon\CarbonInterface
    {
        return in_array($this->type, ['upcoming_income', 'upcoming_expense'], true)
            ? $this->due_date : $this->transaction_date;
    }

    public function scopeOrderByEffectiveDate(Builder $query, string $direction = 'asc'): Builder
    {
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Invalid transaction date sort direction.');
        }
        return $query->orderByRaw("CASE WHEN transactions.type IN ('upcoming_income', 'upcoming_expense') THEN transactions.due_date ELSE transactions.transaction_date END ".$direction);
    }
}
