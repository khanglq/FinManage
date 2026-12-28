<?php

namespace App\Services\Scopes;

use App\Models\FinanceScope;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Records both ledger values for a reconciled split that is not yet in a settlement. */
final class TeamSplitBasisWriter
{
    /** Versions are unique across generations. Only the current chain may be consumed. */
    public function current(object $split): ?object
    {
        $latest = DB::table('team_split_currency_bases')->where('split_id', $split->id)
            ->orderByDesc('version')->lockForUpdate()->first();
        if (! $latest) return null;
        $generation = (int) ($split->currency_generation ?? 1);
        $recorded = (int) ($latest->currency_generation ?? 1);
        if ($recorded > $generation) throw new ConflictHttpException(__('lang.scope_preview_changed'));

        return $recorded === $generation ? $latest : null;
    }

    private function firstVersion(object $split): int
    {
        return 1 + (int) DB::table('team_split_currency_bases')->where('split_id', $split->id)
            ->orderByDesc('version')->lockForUpdate()->value('version');
    }

    public function stageTeam(FinanceScope $team, object $split, string $convertedAmount, array $preview, int $runId): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('A fenced conversion is required.');
        $current = DB::table('team_transaction_splits')->where('id', $split->id)->lockForUpdate()->first();
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        if (! $current || $current->status !== 'pending' || $current->team_member_settlement_id !== null
            || (int) $current->finance_scope_id !== (int) $team->id || ! $run || $run->status !== 'applying'
            || $run->run_type !== 'currency_change' || (int) $run->scope_id !== (int) $team->id
            || $team->currency_code !== $preview['from']) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        \App\Models\User::query()->whereKey($current->member_user_id)->lockForUpdate()->firstOrFail();
        $personals = FinanceScope::withTrashed()->where('type', 'personal')->where('owner_user_id', $current->member_user_id)
            ->orderBy('id')->lockForUpdate()->limit(2)->get();
        if ($personals->count() > 1) throw new ConflictHttpException(__('lang.scope_preview_changed'));
        if ($personals->isEmpty()) return;
        $personal = $personals->first();
        if ($personal->trashed() || $personal->status !== 'active') throw new ConflictHttpException(__('lang.scope_preview_changed'));
        $old = $this->current($current);
        if (! $old) {
            if ($team->currency_code !== $personal->currency_code) {
                if ($preview['to'] !== $personal->currency_code) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
                    'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
                    'version' => $this->firstVersion($current), 'previous_basis_id' => null,
                    'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
                    'source_currency' => $team->currency_code, 'source_amount' => (string) $current->amount,
                    'team_currency' => $preview['to'], 'team_amount' => $convertedAmount,
                    'personal_currency' => $personal->currency_code, 'personal_amount' => $convertedAmount,
                    'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
                    'source_evidence' => json_encode(['origin' => 'unpriced_split', 'transaction_id' => (int) $current->transaction_id,
                        'member_user_id' => (int) $current->member_user_id, 'personal_before' => null,
                        'from' => $preview['from'], 'to' => $preview['to'], 'rate' => $preview['rate']], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                return;
            }
            $evidence = ['transaction_id' => (int) $current->transaction_id, 'member_user_id' => (int) $current->member_user_id,
                'amount' => (string) $current->amount, 'status' => $current->status];
            $id = app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
                'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
                'version' => $this->firstVersion($current), 'previous_basis_id' => null,
                'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
                'source_currency' => $team->currency_code, 'source_amount' => (string) $current->amount,
                'team_currency' => $team->currency_code, 'team_amount' => $current->amount,
                'personal_currency' => $personal->currency_code, 'personal_amount' => $current->amount,
                'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
                'source_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $old = DB::table('team_split_currency_bases')->where('id', $id)->lockForUpdate()->first();
        } else {
            $priorRun = DB::table('migration_runs')->where('id', $old->migration_run_id)->lockForUpdate()->first();
            if (! $priorRun || $priorRun->status !== 'published') throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        if ((int) $old->team_scope_id !== (int) $team->id || (int) $old->personal_scope_id !== (int) $personal->id
            || $old->team_currency !== $team->currency_code || $old->personal_currency !== $personal->currency_code
            || ! BigDecimal::of((string) $old->team_amount)->isEqualTo((string) $current->amount)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
            'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
            'version' => (int) $old->version + 1, 'previous_basis_id' => $old->id,
            'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
            'source_currency' => $old->source_currency, 'source_amount' => $old->source_amount,
            'team_currency' => $preview['to'], 'team_amount' => $convertedAmount,
            'personal_currency' => $old->personal_currency, 'personal_amount' => $old->personal_amount,
            'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
            'source_evidence' => json_encode(['previous_basis_id' => (int) $old->id, 'from' => $preview['from'],
                'to' => $preview['to'], 'rate' => $preview['rate']], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function stagePersonal(FinanceScope $personal, object $split, array $preview, int $runId): void
    {
        if (DB::transactionLevel() < 1) throw new LogicException('A fenced conversion is required.');
        $team = FinanceScope::query()->lockForUpdate()->findOrFail($split->finance_scope_id);
        $run = DB::table('migration_runs')->where('id', $runId)->lockForUpdate()->first();
        $current = DB::table('team_transaction_splits')->where('id', $split->id)->lockForUpdate()->first();
        if (! $run || $run->status !== 'applying' || $run->run_type !== 'currency_change'
            || (int) $run->scope_id !== (int) $personal->id || ! $current
            || (int) $current->member_user_id !== (int) $personal->owner_user_id
            || $current->status !== 'pending' || $current->team_member_settlement_id !== null
            || $personal->currency_code !== $preview['from']) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $issues = app(TeamObligationCurrencyInspector::class)->inspect($team, $team->currency_code, current: true)['issues'];
        if (collect($issues)->contains(fn (array $issue): bool => $issue['entity'] === 'split' && $issue['id'] === (int) $current->id)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $old = $this->current($current);
        if (! $old) {
            if ($team->currency_code !== $personal->currency_code) {
                if ($preview['to'] !== $team->currency_code) throw new ConflictHttpException(__('lang.scope_preview_changed'));
                app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
                    'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
                    'version' => $this->firstVersion($current), 'previous_basis_id' => null,
                    'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
                    'source_currency' => $team->currency_code, 'source_amount' => (string) $current->amount,
                    'team_currency' => $team->currency_code, 'team_amount' => $current->amount,
                    'personal_currency' => $preview['to'], 'personal_amount' => $current->amount,
                    'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
                    'source_evidence' => json_encode(['origin' => 'unpriced_split', 'transaction_id' => (int) $current->transaction_id,
                        'member_user_id' => (int) $current->member_user_id, 'personal_before' => null,
                        'from' => $preview['from'], 'to' => $preview['to'], 'rate' => $preview['rate']], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                return;
            }
            $evidence = ['transaction_id' => (int) $current->transaction_id, 'member_user_id' => (int) $current->member_user_id,
                'amount' => (string) $current->amount, 'status' => $current->status];
            $id = app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
                'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
                'version' => $this->firstVersion($current), 'previous_basis_id' => null,
                'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
                'source_currency' => $team->currency_code, 'source_amount' => (string) $current->amount,
                'team_currency' => $team->currency_code, 'team_amount' => $current->amount,
                'personal_currency' => $personal->currency_code, 'personal_amount' => $current->amount,
                'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
                'source_evidence' => json_encode($evidence, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $old = DB::table('team_split_currency_bases')->where('id', $id)->lockForUpdate()->first();
        } else {
            $priorRun = DB::table('migration_runs')->where('id', $old->migration_run_id)->lockForUpdate()->first();
            if (! $priorRun || $priorRun->status !== 'published') throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        if ((int) $old->team_scope_id !== (int) $team->id || (int) $old->personal_scope_id !== (int) $personal->id
            || $old->team_currency !== $team->currency_code || $old->personal_currency !== $personal->currency_code
            || ! BigDecimal::of((string) $old->team_amount)->isEqualTo((string) $current->amount)) {
            throw new ConflictHttpException(__('lang.scope_preview_changed'));
        }
        $next = app(\App\Services\Finance\CurrencyConversionMath::class)
            ->convert((string) $old->personal_amount, $preview['rate'], $preview['to']);
        app(CurrencyStoredBasisVerifier::class)->insert('team_split_currency_bases', [
            'split_id' => $current->id, 'currency_generation' => $current->currency_generation,
            'version' => (int) $old->version + 1, 'previous_basis_id' => $old->id,
            'team_scope_id' => $team->id, 'personal_scope_id' => $personal->id,
            'source_currency' => $old->source_currency, 'source_amount' => $old->source_amount,
            'team_currency' => $old->team_currency, 'team_amount' => $old->team_amount,
            'personal_currency' => $preview['to'], 'personal_amount' => $next,
            'migration_run_id' => $runId, 'created_by_user_id' => $run->started_by_user_id,
            'source_evidence' => json_encode(['previous_basis_id' => (int) $old->id, 'from' => $preview['from'],
                'to' => $preview['to'], 'rate' => $preview['rate']], JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
