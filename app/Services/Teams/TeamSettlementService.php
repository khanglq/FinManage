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

    public function preview(FinanceScope $team, CarbonInterface|string $start, CarbonInterface|string $end, User $actor): array
    {
        [$periodStart, $periodEnd] = $this->period($start, $end);

        return DB::transaction(function () use ($team, $periodStart, $periodEnd, $actor): array {
            $team = $this->lockAccess($team, $actor);
            $cutoff = (int) TeamTransactionSplit::query()->where('finance_scope_id', $team->id)->max('id');
            $snapshot = $this->snapshot($team, $periodStart, $periodEnd, $actor, $cutoff);
            $payload = ['team' => (int) $team->id, 'start' => $periodStart, 'end' => $periodEnd,
                'cutoff' => $cutoff, 'digest' => $snapshot['digest']];

            return [...$snapshot, 'generated_at' => now()->toIso8601String(),
                'token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))];
        });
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
            || ! is_int($payload['cutoff'] ?? null) || ! is_string($payload['digest'] ?? null)) {
            throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
        }

        return DB::transaction(function () use ($team, $periodStart, $periodEnd, $actor, $payload): TeamSettlementBatch {
            $team = $this->lockAccess($team, $actor);
            $existing = TeamSettlementBatch::query()->where('finance_scope_id', $team->id)
                ->whereDate('period_start', $periodStart)->whereDate('period_end', $periodEnd)->lockForUpdate()->first();
            if ($existing) {
                $saved = $team->metadata['settlement_batches'][(string) $existing->id]['preview_digest'] ?? null;
                if (! is_string($saved) || ! hash_equals($saved, $payload['digest'])) {
                    throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_invalid')]);
                }

                return $existing;
            }

            $snapshot = $this->snapshot($team, $periodStart, $periodEnd, $actor, $payload['cutoff']);
            if (! hash_equals($payload['digest'], $snapshot['digest'])) {
                throw ValidationException::withMessages(['preview' => __('lang.team_settlement_preview_changed')]);
            }

            $splitIds = array_column($snapshot['items'], 'id');
            $splits = TeamTransactionSplit::query()->whereIn('id', $splitIds)->orderBy('id')->lockForUpdate()->get();
            $batch = TeamSettlementBatch::query()->create(['finance_scope_id' => $team->id,
                'period_start' => $periodStart, 'period_end' => $periodEnd, 'status' => TeamSettlementBatch::STATUS_DRAFT,
                'currency' => $snapshot['currency']]);
            foreach ($splits->groupBy('member_user_id') as $memberUserId => $memberSplits) {
                $amountDue = $memberSplits->reduce(fn (BigDecimal $total, TeamTransactionSplit $split): BigDecimal => $total->plus($split->amount), BigDecimal::zero());
                $settlement = TeamMemberSettlement::query()->create(['batch_id' => $batch->id, 'finance_scope_id' => $team->id,
                    'member_user_id' => (int) $memberUserId, 'amount_due' => (string) $amountDue->toScale(3),
                    'amount_paid' => '0.000', 'status' => TeamMemberSettlement::STATUS_OPEN]);
                TeamTransactionSplit::query()->whereIn('id', $memberSplits->pluck('id'))->where('status', TeamTransactionSplit::STATUS_PENDING)
                    ->update(['status' => TeamTransactionSplit::STATUS_INCLUDED, 'team_member_settlement_id' => $settlement->id]);
            }

            $metadata = $team->metadata ?? [];
            $metadata['settlement_batches'][(string) $batch->id] = [
                'cutoff_split_id' => (int) TeamTransactionSplit::query()->where('finance_scope_id', $team->id)->max('id'),
                'preview_digest' => $snapshot['digest'],
            ];
            $team->update(['metadata' => $metadata]);
            $batch->update(['status' => TeamSettlementBatch::STATUS_CLOSED, 'closed_by_user_id' => $actor->id, 'closed_at' => now()]);

            return $batch->refresh();
        });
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
        if ($lastCutoff !== null) {
            $olderPending->where('id', '<=', $lastCutoff);
        }
        if ($olderPending->exists()) {
            throw ValidationException::withMessages(['period_start' => __('lang.team_settlement_earlier_pending')]);
        }
        $splits = TeamTransactionSplit::query()->where('finance_scope_id', $team->id)
            ->where('status', TeamTransactionSplit::STATUS_PENDING)->whereNull('team_member_settlement_id')
            ->whereHas('transaction', fn ($query) => $query->where('finance_scope_id', $team->id)
                ->where('status', 'settled')->where('type', 'expense')->whereDate('transaction_date', '<=', $end))
            ->where(function ($query) use ($start, $lastCutoff): void {
                $query->whereHas('transaction', fn ($transaction) => $transaction->whereDate('transaction_date', '>=', $start));
                if ($lastCutoff !== null) {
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
