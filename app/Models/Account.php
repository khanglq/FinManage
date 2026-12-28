<?php

namespace App\Models;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\TransactionType;
use App\Finance\FinanceContext;
use App\Models\Concerns\HasFinanceScope;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\TransactionCurrencyReader;
use Brick\Math\BigDecimal;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class Account extends Model
{
    use HasFinanceScope;
    use SoftDeletes;

    /** Both first use and a currency/opening edit must acquire this lock before reading the account. */
    public static function lockForMoneyWrite(Connection $connection, int $accountId): ?self
    {
        $query = static::on($connection->getName())->withTrashed()->whereKey($accountId);
        if ($connection->getDriverName() === 'sqlite') {
            (clone $query)->toBase()->update(['id' => $connection->raw('id')]);
        }

        return $query->lockForUpdate()->first();
    }

    public function save(array $options = [])
    {
        $scopeIds = [(int) $this->finance_scope_id];
        if ($this->exists && $this->isDirty('finance_scope_id')) {
            $scopeIds[] = (int) $this->getRawOriginal('finance_scope_id');
        }
        $wrote = false;
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run($scopeIds, function () use ($options, &$wrote) {
            if (! $this->exists || $this->isDirty(['currency', 'opening_balance', 'finance_scope_id'])) {
                $scopeCurrency = $this->getConnection()->table('finance_scopes')
                    ->where('id', $this->finance_scope_id)->lockForUpdate()->value('currency_code');
                if ($scopeCurrency === null) {
                    throw ValidationException::withMessages(['currency' => __('lang.scope_currency_unreconciled')]);
                }
                $original = $this->exists ? $this->getRawOriginal('currency') : null;
                $requested = strtoupper(trim((string) $this->currency));
                if ($scopeCurrency !== null && (($requested !== '' && $requested !== $scopeCurrency)
                    || ($this->exists && $original !== $scopeCurrency))) {
                    throw ValidationException::withMessages(['currency' => __('lang.account_scope_currency_mismatch')]);
                }
                if ($this->exists && $requested !== '' && $requested !== $original) {
                    throw ValidationException::withMessages(['currency' => __('lang.account_currency_locked')]);
                }
                $this->currency = $scopeCurrency ?? $original ?? ($requested ?: null);
                if (! $this->currency) {
                    throw ValidationException::withMessages(['currency' => __('lang.currency_unknown')]);
                }
            }
            $before = $this->getRawOriginal();
            $wasNew = ! $this->exists;
            $current = $this->exists && $this->isDirty(['currency', 'opening_balance'])
                ? static::lockForMoneyWrite($this->getConnection(), $this->getKey()) : null;
            if ($current && $this->isDirty('currency') && strtoupper((string) $current->currency) !== strtoupper((string) $this->currency)
                && ($current->currency_locked_at || ! BigDecimal::of($current->opening_balance ?? '0')->isZero()
                    || $current->transactions()->withTrashed()->exists())) {
                throw ValidationException::withMessages(['currency' => __('lang.account_currency_locked')]);
            }
            if ($current && ! $this->isDirty('currency') && $this->isDirty('opening_balance')) {
                app(MoneyAmountPrecision::class)->assertAllowed($this->opening_balance, $current->currency, 'opening_balance');
            }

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
        return app(\App\Services\Scopes\ScopeWriteFence::class)->run([(int) $this->finance_scope_id],
            fn () => parent::delete(), $this->getConnection());
    }

    protected static function booted(): void
    {
        static::saving(function (Account $account): void {
            $previousOpening = BigDecimal::of((string) ($account->getRawOriginal('opening_balance') ?? '0'));
            $newOpening = BigDecimal::of((string) ($account->opening_balance ?? '0'));
            $hasTransactions = $account->exists
                && Transaction::withTrashed()->where('account_id', $account->getKey())->exists();
            $locked = $account->getRawOriginal('currency_locked_at') !== null
                || ! $previousOpening->isZero() || $hasTransactions;
            $defaultCurrency = (string) config('finmanage.currency', 'VND');
            if (! $account->exists || $account->isDirty('currency')) {
                $account->currency = strtoupper(trim((string) $account->currency)) ?: strtoupper($defaultCurrency);
            }
            $previousCurrency = strtoupper((string) ($account->getRawOriginal('currency') ?: $defaultCurrency));
            $newCurrency = strtoupper((string) ($account->currency ?: $defaultCurrency));
            if ($account->exists && $previousCurrency !== $newCurrency && $locked) {
                throw ValidationException::withMessages(['currency' => __('lang.account_currency_locked')]);
            }
            if (! $account->exists || $account->isDirty('opening_balance') || $previousCurrency !== $newCurrency) {
                app(MoneyAmountPrecision::class)->assertAllowed((string) $newOpening, $newCurrency, 'opening_balance');
            }
            if (($locked || ! $newOpening->isZero()) && ! $account->getAttribute('currency_locked_at')) {
                $account->setAttribute('currency_locked_at', now());
            }
        });
    }

    protected $fillable = [
        'created_by_user_id',
        'project_id',
        'finance_scope_id',
        'name',
        'account_number',
        'opening_balance',
        'description',
        'type',
        'currency',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:3',
            'is_active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function goals(): HasMany
    {
        return $this->hasMany(Goal::class);
    }

    /** Compute the visible movement and disclose balances only with complete coverage. */
    public function reportAmountsFor(User $user, ?string $from, ?string $to, ?FinanceContext $context = null, bool $allowOpening = true, array $movementFilters = []): array
    {
        if ($context === null) {
            throw new \InvalidArgumentException('Account report requires an explicit finance context.');
        }
        $currency = strtoupper(trim((string) $this->currency));
        $posted = Transaction::query()->where('account_id', $this->id)
            ->where('status', 'settled')->whereIn('type', ['income', 'expense']);
        $visible = app(CategoryScopeService::class)->includingArchived()->applyToTransactions(clone $posted, $user, $context);
        $scope = FinanceScope::query()->find($context->financeScopeId());
        $canSeeBalance = $scope !== null && app(PermissionProvider::class)->canInScope($user, $scope, 'accounts.balance.view');
        $full = $allowOpening && $canSeeBalance && (clone $visible)->count() === $posted->count();
        $entries = $visible->when($to, fn ($query) => $query->whereDate('transaction_date', '<=', $to))
            ->select(['type', 'amount', 'currency_snapshot', 'transaction_date'])->cursor();
        $opening = BigDecimal::of((string) ($this->opening_balance ?? '0'));
        $movement = BigDecimal::zero();
        $reader = app(TransactionCurrencyReader::class);
        foreach ($entries as $entry) {
            $inPeriod = ! $from || $entry->transaction_date->toDateString() >= $from;
            if ($reader->historical($entry) !== $currency || $currency === '') {
                if ($inPeriod) {
                    $movement = null;
                } else {
                    $opening = null;
                }

                continue;
            }
            $delta = BigDecimal::of($entry->amount);
            if ($entry->type === TransactionType::Expense->value) {
                $delta = $delta->negated();
            }
            if ($inPeriod) {
                $movement = $movement?->plus($delta);
            } else {
                $opening = $opening?->plus($delta);
            }
        }

        $visibleMovement = $movement;
        if (array_filter($movementFilters, fn ($value) => $value !== null && $value !== '') !== []) {
            $filtered = clone $visible;
            if ($from) {
                $filtered->whereDate('transaction_date', '>=', $from);
            }
            foreach (['type', 'sub_category_id'] as $filter) {
                if (! empty($movementFilters[$filter])) {
                    $filtered->where($filter, $movementFilters[$filter]);
                }
            }
            if (! empty($movementFilters['search'])) {
                $search = '%'.trim((string) $movementFilters['search']).'%';
                $filtered->where(fn ($query) => $query->where('name', 'like', $search)->orWhere('reference', 'like', $search)->orWhere('description', 'like', $search));
            }
            $visibleMovement = BigDecimal::zero();
            foreach ($filtered->select(['type', 'amount', 'currency_snapshot'])->cursor() as $entry) {
                if ($currency === '' || $reader->historical($entry) !== $currency) {
                    $visibleMovement = null;
                    break;
                }
                $delta = BigDecimal::of($entry->amount);
                $visibleMovement = $visibleMovement->plus($entry->type === TransactionType::Expense->value ? $delta->negated() : $delta);
            }
        }
        $amounts = ['visible_movement' => $visibleMovement === null ? null : (string) $visibleMovement->toScale(3)];
        if ($full) {
            $amounts['opening_balance'] = $opening === null ? null : (string) $opening->toScale(3);
            $amounts['current_balance'] = $movement === null || $opening === null ? null
                : (string) $movement->plus($opening)->toScale(3);
        }

        return $amounts;
    }

    public function balanceFor(User $user, FinanceContext $context): ?string
    {
        return $this->reportAmountsFor($user, null, null, $context)['current_balance'] ?? null;
    }

    public function balanceInOwnScope(): string
    {
        $balance = BigDecimal::of((string) ($this->opening_balance ?? '0'));
        $transactions = $this->transactions()->where('finance_scope_id', $this->finance_scope_id)->where('status', 'settled');
        foreach ($transactions->select(['amount', 'type'])->cursor() as $transaction) {
            $balance = match ($transaction->type) {
                TransactionType::Income->value => $balance->plus($transaction->amount),
                TransactionType::Expense->value => $balance->minus($transaction->amount),
                default => $balance,
            };
        }

        return (string) $balance->toScale(3);
    }

    public function projectBalanceFor(User $user, Project $project): ?string
    {
        return $this->projectReportAmountsFor($user, $project)['current_balance'] ?? null;
    }

    public function projectReportAmountsFor(User $user, Project $project): array
    {
        return $this->reportAmountsFor($user, null, null, FinanceContext::project($project),
            (int) $this->finance_scope_id === (int) $project->finance_scope_id);
    }

    public function projectTransactionsCountFor(User $user, Project $project): int
    {
        return $this->projectTransactionsFor($user, $project)->count();
    }

    private function projectTransactionsFor(User $user, Project $project): Builder
    {
        $query = Transaction::query()->where('account_id', $this->id);

        return app(CategoryScopeService::class)
            ->applyToTransactions($query, $user, FinanceContext::project($project));
    }
}
