<?php

namespace App\Services\Teams;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\TeamContribution;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementBatch;
use App\Models\TeamSettlementPayment;
use App\Models\TeamTransactionSplit;
use App\Models\User;
use App\Services\Organizations\OrganizationAccessAudit;
use App\Services\Scopes\ScopeWriteFence;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class TeamLifecycleService
{
    public function version(FinanceScope $team): string
    {
        return hash_hmac('sha256', json_encode([$team->id, $team->status,
            (int) ($team->metadata['_team_lifecycle_version'] ?? 0)], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function assertOwner(User $actor, FinanceScope $team): void
    {
        abort_unless($team->type === FinanceScopeType::Team && (int) $team->owner_user_id === (int) $actor->id
            && $actor->status === 'active' && FinanceScopeMember::query()->where('finance_scope_id', $team->id)
                ->where('user_id', $actor->id)->where('status', 'active')->exists(), 403);
    }

    /** @return list<string> */
    public function blockers(FinanceScope $team): array
    {
        $id = (int) $team->id;
        $blockers = [];
        if (TeamTransactionSplit::query()->where('finance_scope_id', $id)->where('status', TeamTransactionSplit::STATUS_PENDING)->exists()
            || TeamSettlementBatch::query()->where('finance_scope_id', $id)->where('status', TeamSettlementBatch::STATUS_DRAFT)->exists()) {
            $blockers[] = 'split';
        }
        if (TeamSettlementPayment::query()->where('finance_scope_id', $id)->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)->exists()) {
            $blockers[] = 'payment';
        }
        if (TeamContribution::query()->where('finance_scope_id', $id)
            ->whereHas('operation', fn ($query) => $query->where('status', 'pending_confirmation'))->exists()) {
            $blockers[] = 'contribution';
        }
        $settlements = TeamMemberSettlement::query()->where('finance_scope_id', $id)->get();
        $adjustments = DB::table('settlement_adjustments')->whereIn('team_member_settlement_id', $settlements->pluck('id'))
            ->get(['team_member_settlement_id', 'amount'])->groupBy('team_member_settlement_id');
        foreach ($settlements as $settlement) {
            $due = BigDecimal::of((string) $settlement->amount_due);
            foreach ($adjustments->get($settlement->id, collect()) as $adjustment) {
                $due = $due->plus((string) $adjustment->amount);
            }
            if ($settlement->status !== TeamMemberSettlement::STATUS_PAID
                || ! $due->isEqualTo((string) $settlement->amount_paid)) {
                $blockers[] = 'debt';
                break;
            }
        }
        return $blockers;
    }

    public function change(User $actor, FinanceScope $team, string $status, string $version): void
    {
        Validator::make(['status' => $status, 'version' => $version], [
            'status' => ['required', Rule::in(['active', 'archived'])], 'version' => ['required', 'string', 'size:64'],
        ])->validate();

        app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($actor, $team, $status, $version): void {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('user_id', $actor->id)->lockForUpdate()->first();
            $this->assertOwner($actor, $team);
            abort_unless(in_array($team->status, ['active', 'archived'], true), 404);
            if (! hash_equals($this->version($team), $version)) {
                throw ValidationException::withMessages(['version' => __('lang.team_lifecycle_changed')]);
            }
            if ($team->status === $status) return;
            if ($status === 'archived' && ($blockers = $this->blockers($team)) !== []) {
                $messages = [
                    'split' => __('lang.team_lifecycle_block_split'),
                    'payment' => __('lang.team_lifecycle_block_payment'),
                    'contribution' => __('lang.team_lifecycle_block_contribution'),
                    'debt' => __('lang.team_lifecycle_block_debt'),
                ];
                throw ValidationException::withMessages(['status' => array_map(fn ($key) => $messages[$key], $blockers)]);
            }

            $before = $team->status;
            $metadata = $team->metadata ?? [];
            $metadata['_team_lifecycle_version'] = (int) ($metadata['_team_lifecycle_version'] ?? 0) + 1;
            $team->update(['status' => $status, 'metadata' => $metadata]);
            app(OrganizationAccessAudit::class)->record($team, $actor, $status === 'archived' ? 'team.archived' : 'team.restored',
                details: ['before' => ['status' => $before], 'after' => ['status' => $status]]);
        });
    }
}
