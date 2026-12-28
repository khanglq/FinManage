<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\ScopeCapability;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamTransactionSplit;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\ScopeWriteFence;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class TeamSettlementService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly ScopeCapabilityResolver $capabilities,
    ) {}

    public function dateResolution(FinanceScope $team, User $actor, string $date, string $time, mixed $expectedVersion): array
    {
        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $actor, $date, $time, $expectedVersion): array {
            $team = $this->lockAccess($team, $actor);
            app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $team->id, $expectedVersion);
            try {
                $zone = (string) $team->business_timezone;
                $midnights = \App\Services\Scopes\LocalDateAnchor::candidates($date, $zone, '00:00:00');
                if (count($midnights) > 1 && $time !== '00:00:00') {
                    throw ValidationException::withMessages(['time' => __('lang.scope_date_choice_repeated_time')]);
                }
                return ['timezone' => $zone, 'date_exists' => \App\Services\Scopes\LocalDateAnchor::dateHasInstants($date, $zone),
                    'midnight_candidates' => $midnights, 'candidates' => \App\Services\Scopes\LocalDateAnchor::candidates($date, $zone, $time)];
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['date' => __('lang.business_timezone_unknown')]);
            }
        }, didWrite: static fn (): bool => false);
    }

    public function preview(FinanceScope $team, CarbonInterface|string $start, CarbonInterface|string $end, User $actor, mixed $expectedVersion = null, bool $checkSettingsVersion = false, array $dateResolutions = []): array
    {
        [$periodStart, $periodEnd] = $this->period($start, $end);

        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($team, $periodStart, $periodEnd, $actor, $expectedVersion, $checkSettingsVersion, $dateResolutions): array {
            $team = $this->lockAccess($team, $actor);
            if ($checkSettingsVersion) {
                app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)->assertCurrent((int) $team->id, $expectedVersion);
            }
            $draft = new TeamSettlementBatch(['finance_scope_id' => $team->id, 'period_start' => $periodStart, 'period_end' => $periodEnd]);
            app(\App\Services\Scopes\TransactionTimeAnchors::class)->prepare($draft, ['period_start', 'period_end'],
                (int) $team->id, 'team_settlement_batch', [], $dateResolutions);
            ksort($dateResolutions);
            $dateResolutions = array_map(fn (array $choice): array => ['time' => $choice['time'], 'offset_seconds' => (int) $choice['offset_seconds']], $dateResolutions);
            $cutoff = (int) TeamTransactionSplit::query()->where('finance_scope_id', $team->id)->max('id');
            $snapshot = $this->snapshot($team, $periodStart, $periodEnd, $actor, $cutoff);
            $snapshot['digest'] = $this->digestWithDateResolutions($snapshot['digest'], $dateResolutions);
            $payload = ['team' => (int) $team->id, 'start' => $periodStart, 'end' => $periodEnd,
                'cutoff' => $cutoff, 'digest' => $snapshot['digest'],
                'settings_version' => (int) $team->settings_version, 'business_timezone' => $team->business_timezone,
                'date_resolutions' => $dateResolutions];

            return [...$snapshot, 'generated_at' => now()->toIso8601String(),
                'token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))];
        }, didWrite: static fn (): bool => false);
    }

    public function closeBatch(FinanceScope $team, CarbonInterface|string $start, CarbonInterface|string $end, User $actor, string $expectedPreview): TeamSettlementBatch
    {
        [$periodStart, $periodEnd] = $this->period($start, $end);
        try {
            $payload = json_decode(Crypt::decryptString($expectedPreview), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
        }
        if (! is_array($payload) || ($payload['team'] ?? null) !== (int) $team->id
            || ($payload['start'] ?? null) !== $periodStart || ($payload['end'] ?? null) !== $periodEnd
            || ! is_int($payload['cutoff'] ?? null) || ! is_string($payload['digest'] ?? null)
            || ! is_int($payload['settings_version'] ?? null) || ! array_key_exists('business_timezone', $payload)) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
        }

        $basisEnabled = \Illuminate\Support\Facades\Schema::hasTable('team_split_currency_bases');
        $dependencies = app(\App\Services\Scopes\ScopeChangeDependencies::class);
        $scopeIds = $basisEnabled ? $dependencies->ids($team) : [(int) $team->id];
        $authorize = $basisEnabled ? function () use ($team, $actor, $dependencies, $scopeIds): void {
            $current = $this->lockAccess($team, $actor);
            if ($dependencies->ids($current, current: true) !== $scopeIds) {
                throw new \Symfony\Component\HttpKernel\Exception\ConflictHttpException(__('lang.scope_preview_changed'));
            }
        } : null;
        return app(ScopeWriteFence::class)->run($scopeIds, function () use ($team, $periodStart, $periodEnd, $actor, $payload, $basisEnabled): TeamSettlementBatch {
            $team = $this->lockAccess($team, $actor);
            $matches = [];
            foreach (($team->metadata['settlement_batches'] ?? []) as $id => $saved) {
                if (ctype_digit((string) $id) && is_array($saved) && is_string($saved['preview_digest'] ?? null)
                    && hash_equals($saved['preview_digest'], $payload['digest'])) {
                    $matches[] = (int) $id;
                }
            }
            if (count($matches) > 1) {
                throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
            }
            if (count($matches) === 1) {
                $previous = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)->lockForUpdate()->find($matches[0]);
                if (! $previous) {
                    throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
                }

                $this->assertBatchVisible($team, $actor, $previous);
                return $previous;
            }
            if ($payload['settings_version'] !== (int) $team->settings_version
                || $payload['business_timezone'] !== $team->business_timezone) {
                throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_changed')]);
            }
            $existing = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)
                ->whereDate('period_start', $periodStart)->whereDate('period_end', $periodEnd)->lockForUpdate()->first();
            if ($existing) {
                $saved = $team->metadata['settlement_batches'][(string) $existing->id]['preview_digest'] ?? null;
                if (! is_string($saved) || ! hash_equals($saved, $payload['digest'])) {
                    throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
                }

                $this->assertBatchVisible($team, $actor, $existing);
                return $existing;
            }

            $snapshot = $this->snapshot($team, $periodStart, $periodEnd, $actor, $payload['cutoff']);
            $snapshot['digest'] = $this->digestWithDateResolutions($snapshot['digest'], $payload['date_resolutions'] ?? []);
            if (! hash_equals($payload['digest'], $snapshot['digest'])) {
                throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_changed')]);
            }

            $splitIds = array_column($snapshot['items'], 'id');
            $splits = TeamTransactionSplit::query()->whereIn('id', $splitIds)->orderBy('id')->lockForUpdate()->get();
            $batch = new TeamSettlementBatch(['finance_scope_id' => $team->id,
                'period_start' => $periodStart, 'period_end' => $periodEnd, 'status' => TeamSettlementBatch::STATUS_DRAFT,
                'currency' => $snapshot['currency']]);
            $batch->chooseDateResolutions($payload['date_resolutions'] ?? [])->save();
            foreach ($splits->groupBy('member_user_id') as $memberUserId => $memberSplits) {
                $amountDue = $memberSplits->reduce(fn (BigDecimal $total, TeamTransactionSplit $split): BigDecimal => $total->plus($split->amount), BigDecimal::zero());
                $settlement = TeamMemberSettlement::query()->create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
                    'member_user_id' => (int) $memberUserId, 'amount_due' => (string) $amountDue->toScale(3),
                    'amount_paid' => '0.000', 'status' => TeamMemberSettlement::STATUS_OPEN]);
                TeamTransactionSplit::query()->whereIn('id', $memberSplits->pluck('id'))->where('status', TeamTransactionSplit::STATUS_PENDING)
                    ->update(['status' => TeamTransactionSplit::STATUS_INCLUDED, 'team_member_settlement_id' => $settlement->id]);
                if ($basisEnabled) {
                    app(\App\Services\Scopes\TeamSplitSettlementBasis::class)->close($team, $settlement, $memberSplits, (int) $actor->id);
                }
            }

            $metadata = $team->metadata ?? [];
            $metadata['settlement_batches'][(string) $batch->id] = [
                'cutoff_split_id' => (int) TeamTransactionSplit::query()->where('finance_scope_id', $team->id)->max('id'),
                'preview_digest' => $snapshot['digest'],
            ];
            $team->update(['metadata' => $metadata]);
            $batch->update(['status' => TeamSettlementBatch::STATUS_CLOSED, 'closed_by_user_id' => $actor->id, 'closed_at' => now()]);

            return $batch->refresh();
        }, didWrite: static fn (): bool => false, authorizeBeforeConflict: $authorize);
    }

    private function digestWithDateResolutions(string $digest, array $choices): string
    {
        return $choices === [] ? $digest : hash('sha256', json_encode([$digest, $choices], JSON_THROW_ON_ERROR));
    }

    private function period(CarbonInterface|string $start, CarbonInterface|string $end): array
    {
        $start = $start instanceof CarbonInterface ? CarbonImmutable::instance($start) : CarbonImmutable::parse($start);
        $end = $end instanceof CarbonInterface ? CarbonImmutable::instance($end) : CarbonImmutable::parse($end);
        if ($start->startOfDay()->greaterThan($end->startOfDay())) {
            throw ValidationException::withMessages(['period_end' => __('validation.after_or_equal', ['attribute' => 'period_end', 'date' => 'period_start'])]);
        }

        return [$start->toDateString(), $end->toDateString()];
    }

    private function assertBatchVisible(FinanceScope $team, User $actor, TeamSettlementBatch $batch): void
    {
        $settlementIds = TeamMemberSettlement::query()->where('finance_scope_id', $team->id)
            ->where('batch_id', $batch->id)->orderBy('id')->lockForUpdate()->pluck('id');
        $transactionIds = TeamTransactionSplit::query()->where('finance_scope_id', $team->id)
            ->whereIn('team_member_settlement_id', $settlementIds)->orderBy('id')->lockForUpdate()
            ->pluck('transaction_id')->unique()->values();
        $transactions = Transaction::withTrashed()->where('finance_scope_id', $team->id)
            ->whereIn('id', $transactionIds)->orderBy('id')->lockForUpdate()->get(['id', 'sub_category_id']);
        if ($transactions->count() !== $transactionIds->count()) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_not_authorized')]);
        }
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($actor, (int) $team->id, 'preview');
        $guard->lockMasters([], $transactions->pluck('sub_category_id')->filter()->map(fn ($id): int => (int) $id)->all(), $grants);
        $visible = app(CategoryScopeService::class)->includingArchived()
            ->applyToTransactions(Transaction::withTrashed()->where('finance_scope_id', $team->id), $actor, FinanceContext::team($team))
            ->whereIn('id', $transactionIds)->pluck('id');
        if ($visible->count() !== $transactionIds->count()) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_not_authorized')]);
        }
    }

    private function lockAccess(FinanceScope $team, User $actor): FinanceScope
    {
        $this->capabilities->assertSupports($team, ScopeCapability::TeamSettlement);
        $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
        app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'preview');
        $this->authorizeManagement($team, $actor);
        abort_unless(User::query()->whereKey($actor->id)->where('status', 'active')->exists()
            && app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.settlements.manage'), 403);

        return $team;
    }

    private function snapshot(FinanceScope $team, string $start, string $end, User $actor, int $cutoff): array
    {
        $last = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)
            ->whereIn('status', [TeamSettlementBatch::STATUS_CLOSED, TeamSettlementBatch::STATUS_SETTLING, TeamSettlementBatch::STATUS_SETTLED])
            ->orderByDesc('period_end')->first();
        if ($last && $last->period_end->toDateString() >= $start) {
            throw ValidationException::withMessages(['period_start' => __('lang.team_settlement_period_overlap')]);
        }
        $lastCutoff = $last ? ($team->metadata['settlement_batches'][(string) $last->id]['cutoff_split_id'] ?? null) : null;
        if ($last && ! is_int($lastCutoff)) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_cutoff_missing')]);
        }
        $currency = app(TeamCurrencyGuard::class)->inspect($team, null, 'currency');
        $olderPending = TeamTransactionSplit::query()->where('finance_scope_id', $team->id)
            ->where('status', TeamTransactionSplit::STATUS_PENDING)->whereNull('team_member_settlement_id')
            ->whereHas('transaction', fn ($query) => $query->where('finance_scope_id', $team->id)
                ->where('status', 'settled')->where('type', 'expense')->whereDate('transaction_date', '<', $start));
        $reinstated = [];
        if ($lastCutoff !== null) {
            // A replacement may retain an old split ID for audit. A pending generation
            // dated within an already closed period must go into the next batch.
            if (\Illuminate\Support\Facades\Schema::hasColumn('team_transaction_splits', 'currency_generation')) {
                $reinstated = (clone $olderPending)->where('id', '<=', $lastCutoff)
                    ->where('currency_generation', '>', 1)
                    ->whereHas('transaction', fn ($query) => $query->whereDate('transaction_date', '<=', $last->period_end->toDateString()))
                    ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            }
            $olderPending->where('id', '<=', $lastCutoff)->whereNotIn('id', $reinstated);
        }
        if ($olderPending->exists()) {
            throw ValidationException::withMessages(['period_start' => __('lang.team_settlement_earlier_pending')]);
        }
        $splits = TeamTransactionSplit::query()->where('finance_scope_id', $team->id)
            ->where('status', TeamTransactionSplit::STATUS_PENDING)->whereNull('team_member_settlement_id')
            ->whereHas('transaction', fn ($query) => $query->where('finance_scope_id', $team->id)
                ->where('status', 'settled')->where('type', 'expense')->whereDate('transaction_date', '<=', $end))
            ->where(function ($query) use ($start, $lastCutoff, $reinstated): void {
                $query->whereHas('transaction', fn ($transaction) => $transaction->whereDate('transaction_date', '>=', $start));
                if ($lastCutoff !== null) {
                    $query->orWhereIn('id', $reinstated);
                    $query->orWhere(fn ($late) => $late->where('id', '>', $lastCutoff)
                        ->whereHas('transaction', fn ($transaction) => $transaction->whereDate('transaction_date', '<', $start)));
                }
            })->with(['transaction', 'member:id,name'])->orderBy('id')->lockForUpdate()->get();

        $ids = $splits->pluck('transaction_id')->unique()->values();
        $allowed = app(CategoryScopeService::class)->includingArchived()
            ->applyToTransactions(Transaction::query(), $actor, FinanceContext::team($team))->whereIn('id', $ids)->pluck('id');
        if ($allowed->count() !== $ids->count()) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_not_authorized')]);
        }
        $grants = app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $team->id, 'preview');
        app(ImportAuthorizationSnapshotGuard::class)->lockMasters([], $splits->pluck('transaction.sub_category_id')->map(fn ($id): int => (int) $id)->all(), $grants);
        $versions = DB::table('team_transaction_split_revisions')->whereIn('transaction_id', $ids)
            ->selectRaw('transaction_id, MAX(version) AS version')->groupBy('transaction_id')->pluck('version', 'transaction_id');
        $total = BigDecimal::zero();
        $items = [];
        foreach ($splits as $split) {
            $historical = app(TransactionCurrencyReader::class)->historical($split->transaction);
            if (! $currency || strtoupper((string) $historical) !== $currency) {
                throw ValidationException::withMessages(['currency' => __('lang.team_settlement_currency_error')]);
            }
            app(MoneyAmountPrecision::class)->assertAllowed($split->amount, $currency, 'currency');
            $total = $total->plus($split->amount);
            $items[] = ['id' => (int) $split->id, 'transaction_id' => (int) $split->transaction_id,
                'transaction_name' => $split->transaction->name, 'transaction_date' => $split->transaction->transaction_date->toDateString(),
                'member_id' => (int) $split->member_user_id, 'member_name' => $split->member?->name,
                'amount' => $split->amount, 'version' => (int) ($versions[$split->transaction_id] ?? 0)];
        }
        $data = ['team' => (int) $team->id, 'period_start' => $start, 'period_end' => $end,
            'currency' => $currency, 'cutoff' => $cutoff, 'items' => $items, 'total' => (string) $total->toScale(3)];

        return [...$data, 'digest' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR))];
    }

    public function refreshBatchStatus(TeamSettlementBatch $batch): TeamSettlementBatch
    {
        $statuses = $batch->memberSettlements()->pluck('status');

        $status = match (true) {
            $statuses->isNotEmpty()
                && $statuses->every(fn (string $value): bool => $value === TeamMemberSettlement::STATUS_PAID) => TeamSettlementBatch::STATUS_SETTLED,
            $statuses->contains(TeamMemberSettlement::STATUS_PENDING_CONFIRMATION),
            $statuses->contains(TeamMemberSettlement::STATUS_PARTIAL),
            $statuses->contains(TeamMemberSettlement::STATUS_PAID) => TeamSettlementBatch::STATUS_SETTLING,
            default => TeamSettlementBatch::STATUS_CLOSED,
        };

        $batch->update(['status' => $status]);

        return $batch->refresh();
    }

    private function authorizeManagement(FinanceScope $team, User $actor): void
    {
        $isActiveMember = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $actor->id)
            ->where('status', 'active')
            ->exists();
        $canManage = (int) $team->owner_user_id === (int) $actor->id
            || $this->permissions->canInScope($actor, $team, 'teams.settlements.manage');

        if (! $isActiveMember || ! $canManage) {
            throw ValidationException::withMessages([
                'actor' => __('lang.settlement_close_forbidden'),
            ]);
        }
    }

    private function minorUnits(string|int|float $value): int
    {
        $normalized = number_format((float) $value, 3, '.', '');
        [$whole, $fraction] = explode('.', $normalized, 2);

        return ((int) $whole * 1000) + (int) $fraction;
    }

    private function formatMinorUnits(int $amount): string
    {
        return intdiv($amount, 1000).'.'.str_pad((string) ($amount % 1000), 3, '0', STR_PAD_LEFT);
    }
}
