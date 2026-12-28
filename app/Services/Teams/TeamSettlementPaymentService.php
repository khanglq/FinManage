<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceOperationType;
use App\Enums\FinanceScopeType;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceOperation;
use App\Models\FinanceOperationTransaction;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamMemberSettlement;
use App\Models\TeamSettlementPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Finance\OperationLegGuard;
use App\Services\Finance\TransactionCurrencyReader;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\ScopeWriteFence;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class TeamSettlementPaymentService
{
    public function __construct(
        private readonly PersonalFinanceScopeService $personalFinanceScopeService,
        private readonly PermissionProvider $permissions,
        private readonly TeamSettlementService $settlementService,
    ) {}

    /**
     * @param  array<string, mixed>  $personalInput
     */
    public function submitPayment(
        TeamMemberSettlement $settlement,
        string|int|float $amount,
        User $member,
        array $personalInput,
        string $entryPoint = 'team',
    ): TeamSettlementPayment {
        if ((int) $settlement->member_user_id !== (int) $member->id) {
            throw ValidationException::withMessages([
                'member' => __('lang.settlement_only_own'),
            ]);
        }
        if (! in_array($entryPoint, ['team', 'personal'], true)) {
            throw new \InvalidArgumentException('Invalid settlement entry point.');
        }
        $data = Validator::make($personalInput, [
            'idempotency_key' => ['required', 'uuid'],
            'personal_account_id' => ['required', 'integer'],
            'personal_sub_category_id' => ['required', 'integer'],
            'team_account_id' => [$entryPoint === 'team' ? 'required' : 'prohibited', 'integer'],
            'team_sub_category_id' => [$entryPoint === 'team' ? 'required' : 'prohibited', 'integer'],
            'paid_at' => ['required', 'date'],
            'date_resolutions' => ['sometimes', 'array:paid_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'scope_settings_version' => ['nullable', 'integer', 'min:0'],
            'linked_settings_version' => ['nullable', 'integer', 'min:0'],
            'exchange_rate' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $team = $settlement->financeScope()->firstOrFail();
        $personalScope = $this->personalFinanceScopeService->getOrCreateForUser($member);
        $paymentAmount = $this->minorUnits($amount, 'amount');
        $paidAt = CarbonImmutable::parse($data['paid_at'])->toDateString();
        $currency = $this->settlementCurrency($settlement, 'amount');
        $intent = ['team_id' => (int) $team->id, 'settlement_id' => (int) $settlement->id, 'debtor_id' => (int) $member->id,
            'entry_point' => $entryPoint, 'amount' => $this->formatMinorUnits($paymentAmount), 'currency' => $currency,
            'personal_account_id' => (int) $data['personal_account_id'], 'personal_sub_category_id' => (int) $data['personal_sub_category_id'],
            'team_account_id' => isset($data['team_account_id']) ? (int) $data['team_account_id'] : null,
            'team_sub_category_id' => isset($data['team_sub_category_id']) ? (int) $data['team_sub_category_id'] : null,
            'paid_at' => $paidAt, 'note' => $data['note'] ?? null];
        if (isset($data['exchange_rate'])) $intent['exchange_rate'] = $data['exchange_rate'];
        if (isset($data['date_resolutions']['paid_at'])) {
            $choice = $data['date_resolutions']['paid_at'];
            $intent['date_resolution'] = ['time' => $choice['time'], 'offset_seconds' => (int) $choice['offset_seconds']];
        }
        $lockedTeam = null;
        $lockedSettlement = null;
        $grants = [];
        $authorize = function () use ($team, $settlement, $member, $entryPoint, $personalScope, $data, &$lockedTeam, &$lockedSettlement, &$grants): void {
            $lockedTeam = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $lockedSettlement = TeamMemberSettlement::query()->where('finance_scope_id', $lockedTeam->id)->lockForUpdate()->findOrFail($settlement->id);
            abort_unless((int) $lockedSettlement->member_user_id === (int) $member->id
                && User::query()->whereKey($member->id)->where('status', 'active')->lockForUpdate()->exists(), 403);
            $lockedPersonal = FinanceScope::query()->lockForUpdate()->findOrFail($personalScope->id);
            abort_unless($lockedPersonal->type === FinanceScopeType::Personal && $lockedPersonal->status === 'active'
                && (int) $lockedPersonal->owner_user_id === (int) $member->id, 403);
            if ($entryPoint === 'team') {
                $grants = app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($member, (int) $lockedTeam->id, 'team_sub_category_id');
                $this->assertActiveMember($lockedTeam, $member);
                abort_unless($this->permissions->canInScope($member, $lockedTeam, 'teams.settlements.view')
                    && app(ScopedPermissionReadLock::class)->allows($member, $lockedTeam, 'teams.settlements.view'), 403);
                app(ImportAuthorizationSnapshotGuard::class)->lockMasters([], [(int) $data['team_sub_category_id']], $grants);
                app(CategoryScopeService::class)->assertAllowsSubCategory($member, (int) $data['team_sub_category_id'], FinanceContext::team($lockedTeam), 'team_sub_category_id');
            }
        };
        $prepare = function () use ($member, $personalScope, $paymentAmount, $data, $amount, $currency, $entryPoint, &$lockedTeam, &$lockedSettlement, &$grants): array {
            $team = $lockedTeam;
            $personalScope = FinanceScope::query()->lockForUpdate()->findOrFail($personalScope->id);
            $guard = app(\App\Services\Scopes\ScopeSettingsVersionGuard::class);
            $guard->assertCurrent((int) ($entryPoint === 'team' ? $team->id : $personalScope->id), $data['scope_settings_version'] ?? null);
            $guard->assertCurrent((int) ($entryPoint === 'team' ? $personalScope->id : $team->id), $data['linked_settings_version'] ?? null);
            if ($entryPoint === 'personal') {
                $settings = app(TeamContributionSettingService::class)->lockDefaultsForContribution($team);
                $teamAccountId = (int) $settings->default_contribution_account_id;
                $teamLeafId = (int) $settings->default_contribution_sub_category_id;
            } else {
                $teamAccountId = (int) $data['team_account_id'];
                $teamLeafId = (int) $data['team_sub_category_id'];
            }
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters(
                [$teamAccountId, (int) $data['personal_account_id']], [$teamLeafId, (int) $data['personal_sub_category_id']], $grants,
            );
            $teamAccount = $this->accountInScope($teamAccountId, $team, 'team_account_id');
            $teamSubCategory = $this->subCategoryInScope($teamLeafId, $team, 'income', 'team_sub_category_id');
            $personalAccount = $this->accountInScope((int) $data['personal_account_id'], $personalScope, 'personal_account_id');
            $personalSubCategory = $this->subCategoryInScope((int) $data['personal_sub_category_id'], $personalScope, 'expense', 'personal_sub_category_id');
            if ($entryPoint === 'team') {
                app(CategoryScopeService::class)->assertAllowsSubCategory($member, $teamLeafId, FinanceContext::team($team), 'team_sub_category_id');
            }
            $this->assertIndependentReviewer($team, $member, $teamLeafId);
            if ($currency !== $this->settlementCurrency($lockedSettlement, 'amount')) {
                throw ValidationException::withMessages(['amount' => __('lang.team_settlement_currency_error')]);
            }
            app(TeamCurrencyGuard::class)->inspect($team, $currency, 'team_account_id');
            if ($teamAccount->currency !== $currency || $personalAccount->currency !== $personalScope->currency_code) {
                throw ValidationException::withMessages(['personal_account_id' => __('lang.team_settlement_account_currency_error')]);
            }
            app(MoneyAmountPrecision::class)->assertAllowed($amount, $currency);

            if ($lockedSettlement->status === TeamMemberSettlement::STATUS_PAID) {
                throw ValidationException::withMessages([
                    'settlement' => __('lang.settlement_already_paid'),
                ]);
            }

            $pendingAmount = TeamSettlementPayment::query()
                ->where('settlement_id', $lockedSettlement->id)
                ->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)
                ->lockForUpdate()
                ->get()
                ->reduce(fn (BigDecimal $sum, TeamSettlementPayment $payment): BigDecimal => $sum->plus($payment->amount), BigDecimal::zero());
            $remaining = $this->effectiveDue($lockedSettlement)->minus($lockedSettlement->amount_paid)->minus($pendingAmount);

            if (BigDecimal::of($this->formatMinorUnits($paymentAmount))->isGreaterThan($remaining)) {
                throw ValidationException::withMessages([
                    'amount' => __('lang.settlement_payment_exceeds_due'),
                ]);
            }

            $basis = DB::table('team_settlement_currency_bases')->where('settlement_id', $lockedSettlement->id)
                ->orderByDesc('version')->lockForUpdate()->first();
            $allocation = null;
            $manualRate = null;
            if ($basis) {
                $validOrigin = $basis->migration_run_id === null
                    ? app(\App\Services\Scopes\TeamSplitSettlementBasis::class)->validOrigin($basis)
                    : DB::table('migration_runs')->where('id', $basis->migration_run_id)->where('status', 'published')
                        ->lockForUpdate()->exists();
                if (! $validOrigin || (int) $basis->team_scope_id !== (int) $team->id
                    || (int) $basis->personal_scope_id !== (int) $personalScope->id
                    || $basis->team_currency !== $currency || $basis->personal_currency !== $personalScope->currency_code
                    || app(\App\Services\Scopes\CurrencyObligationPreview::class)->blocking($team,
                        app(\App\Services\Scopes\TeamObligationCurrencyInspector::class)->inspect($team, $currency, current: true)) !== []) {
                    throw ValidationException::withMessages(['amount' => __('lang.team_settlement_currency_error')]);
                }
                $basisProof = json_decode((string) $basis->source_evidence, true);
                $newAdjustments = app(\App\Services\Scopes\ManualSettlementAllocation::class)->hasUntrackedAdjustments($basis);
                if ($basis->personal_remaining === null || ! empty($basisProof['payment_components']) || $newAdjustments) {
                    $needsRate = app(\App\Services\Scopes\ManualSettlementAllocation::class)->requiresUserRate($basis);
                    $rate = $needsRate ? (string) ($data['exchange_rate'] ?? '') : '1';
                    $mixed = app(\App\Services\Scopes\ManualSettlementAllocation::class)
                        ->plan($basis, $this->formatMinorUnits($paymentAmount), $rate);
                    $manualRate = ['basis_id' => (int) $basis->id, 'team_currency' => $currency,
                        'team_amount' => $this->formatMinorUnits($paymentAmount), 'personal_currency' => $personalScope->currency_code,
                        ...$mixed,
                        'rate' => $rate, 'entered_by_user_id' => $member->id];
                } else {
                    $allocation = app(\App\Services\Scopes\SettlementPaymentAllocation::class)
                        ->plan($basis, $this->formatMinorUnits($paymentAmount));
                }
            } elseif ($personalAccount->currency !== $currency) {
                throw ValidationException::withMessages(['personal_account_id' => __('lang.team_settlement_account_currency_error')]);
            }
            return compact('team', 'teamAccount', 'teamSubCategory', 'personalAccount', 'personalSubCategory', 'allocation', 'manualRate');
        };
        $created = false;
        $create = function (array $prepared) use ($member, $personalScope, $paymentAmount, $paidAt, $data, $currency, $entryPoint, &$lockedSettlement, &$created): FinanceOperation {
            $created = true;
            ['team' => $team, 'teamAccount' => $teamAccount, 'teamSubCategory' => $teamSubCategory,
                'personalAccount' => $personalAccount, 'personalSubCategory' => $personalSubCategory,
                'allocation' => $allocation, 'manualRate' => $manualRate] = $prepared;
            $personalAmount = $manualRate['personal_amount'] ?? $allocation['personal_amount'] ?? $this->formatMinorUnits($paymentAmount);
            app(TeamCurrencyGuard::class)->assertWritable($team, $currency, 'team_account_id');

            $personalScope = FinanceScope::query()->lockForUpdate()->findOrFail($personalScope->id);
            $originZone = $entryPoint === 'team' ? $team->business_timezone : $personalScope->business_timezone;
            try {
                $choice = $data['date_resolutions']['paid_at'] ?? null;
                $dateAnchor = $choice === null
                    ? \App\Services\Scopes\LocalDateAnchor::fromUserDate($paidAt, (string) $originZone)
                    : \App\Services\Scopes\LocalDateAnchor::fromExplicit($paidAt, (string) $originZone,
                        $choice['time'], (int) $choice['offset_seconds']);
                $teamDate = $dateAnchor->inZone((string) $team->business_timezone)->format('Y-m-d');
                $personalDate = $dateAnchor->inZone((string) $personalScope->business_timezone)->format('Y-m-d');
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['paid_at' => \App\Services\Scopes\ScopeDateError::message($paidAt, (string) $originZone)]);
            }

            $teamTransaction = Transaction::recordForDateAnchor($dateAnchor, [
                'created_by_user_id' => $member->id,
                'project_id' => null,
                'finance_scope_id' => $team->id,
                'account_id' => $teamAccount->id,
                'sub_category_id' => $teamSubCategory->id,
                'type' => 'income',
                'status' => 'pending_confirmation',
                'name' => __('lang.settlement_team_transaction_name', ['member' => $member->name]),
                'amount' => $this->formatMinorUnits($paymentAmount),
                'transaction_date' => $teamDate,
                'reference' => "TEAM-SETTLEMENT-{$lockedSettlement->id}",
                'description' => $data['note'] ?? null,
            ]);
            $personalTransaction = Transaction::recordForDateAnchor($dateAnchor, [
                'created_by_user_id' => $member->id,
                'project_id' => null,
                'finance_scope_id' => $personalScope->id,
                'account_id' => $personalAccount->id,
                'sub_category_id' => $personalSubCategory->id,
                'type' => 'expense',
                'status' => 'settled',
                'name' => __('lang.settlement_personal_transaction_name', ['team' => $team->name]),
                'amount' => $personalAmount,
                'transaction_date' => $personalDate,
                'reference' => "TEAM-SETTLEMENT-{$lockedSettlement->id}",
                'description' => $data['note'] ?? null,
            ]);
            $operation = FinanceOperation::create(['type' => FinanceOperationType::TeamSettlementPayment,
                'status' => FinanceOperationStatus::PendingConfirmation, 'idempotency_key' => (string) Str::uuid(),
                'initiated_by_user_id' => $member->id, 'occurred_at' => $dateAnchor->utc()]);
            $legGuard = app(OperationLegGuard::class);
            $legGuard->attach($operation, $teamTransaction, FinanceOperationTransactionRole::TeamInflow,
                (int) $team->id, (int) $member->id, $this->formatMinorUnits($paymentAmount), $currency, 'pending_confirmation');
            $legGuard->attach($operation, $personalTransaction, FinanceOperationTransactionRole::PersonalOutflow,
                (int) $personalScope->id, (int) $member->id, $personalAmount, $personalScope->currency_code, 'settled');
            $payment = TeamSettlementPayment::query()->create([
                'settlement_id' => $lockedSettlement->id,
                'finance_operation_id' => $operation->id,
                'finance_scope_id' => $team->id,
                'member_user_id' => $member->id,
                'amount' => $this->formatMinorUnits($paymentAmount),
                'team_payment_transaction_id' => $teamTransaction->id,
                'personal_transaction_id' => $personalTransaction->id,
                'status' => TeamSettlementPayment::STATUS_PENDING_CONFIRMATION,
                'initiated_by_user_id' => $member->id,
                'paid_at' => $dateAnchor->utc(),
            ]);

            if ($allocation) {
                app(\App\Services\Scopes\CurrencyStoredBasisVerifier::class)->insert('team_settlement_currency_allocations', [
                    ...$allocation, 'payment_id' => $payment->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            if ($manualRate) {
                app(\App\Services\Scopes\CurrencyStoredBasisVerifier::class)->insert('team_settlement_manual_rates', [
                    ...$manualRate, 'payment_id' => $payment->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            $lockedSettlement->update([
                'status' => TeamMemberSettlement::STATUS_PENDING_CONFIRMATION,
            ]);
            $this->settlementService->refreshBatchStatus($lockedSettlement->batch()->firstOrFail());

            return $operation;
        };
        $operation = app(ScopeWriteFence::class)->run([(int) $team->id, (int) $personalScope->id],
            function () use ($member, $data, $intent, $authorize, $create, $prepare, &$created): FinanceOperation {
                $created = false;
                return app(FinanceIntentCoordinator::class)->execute($member, FinanceOperationType::TeamSettlementPayment,
                    $data['idempotency_key'], $intent, $authorize, $create, $prepare);
            },
            didWrite: function () use (&$created): bool { return $created; });

        return TeamSettlementPayment::query()->where('finance_operation_id', $operation->id)->firstOrFail();
    }

    public function confirmPayment(TeamSettlementPayment $payment, User $teamActor): TeamSettlementPayment
    {
        $team = $payment->financeScope()->firstOrFail();
        $this->authorizeConfirmation($team, $teamActor);
        $personalScopeId = $this->linkedPersonalScopeId($payment);
        $changed = false;

        return app(ScopeWriteFence::class)->run([(int) $team->id, $personalScopeId], function () use ($payment, $teamActor, $team, $personalScopeId, &$changed): TeamSettlementPayment {
            $changed = false;
            [$lockedPayment, $settlement, $operation] = $this->lockPaymentForReview($payment, $teamActor, $team, $personalScopeId);

            if ($lockedPayment->status === TeamSettlementPayment::STATUS_CONFIRMED) {
                return $lockedPayment;
            }

            if ($lockedPayment->status !== TeamSettlementPayment::STATUS_PENDING_CONFIRMATION) {
                throw new ConflictHttpException(__('lang.payment_already_processed'));
            }

            $currency = $this->settlementCurrency($settlement, 'payment');
            app(MoneyAmountPrecision::class)->assertAllowed($lockedPayment->amount, $currency, 'payment');
            $newPaidAmount = BigDecimal::of($settlement->amount_paid)->plus($lockedPayment->amount);
            $amountDue = $this->effectiveDue($settlement);

            if ($newPaidAmount->isGreaterThan($amountDue)) {
                throw ValidationException::withMessages([
                    'payment' => __('lang.settlement_confirmation_exceeds_due'),
                ]);
            }

            $changed = true;
            $lockedPayment->update([
                'status' => TeamSettlementPayment::STATUS_CONFIRMED,
                'confirmed_by_user_id' => $teamActor->id,
                'confirmed_at' => now(),
            ]);
            $operation->update(['status' => FinanceOperationStatus::Confirmed, 'confirmed_by_user_id' => $teamActor->id, 'confirmed_at' => now()]);
            $lockedPayment->teamTransaction()->update(['status' => 'settled']);
            $hasPending = TeamSettlementPayment::query()->where('settlement_id', $settlement->id)
                ->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)->exists();
            $settlement->update([
                'amount_paid' => (string) $newPaidAmount->toScale(3),
                'status' => match (true) {
                    $hasPending => TeamMemberSettlement::STATUS_PENDING_CONFIRMATION,
                    $newPaidAmount->isEqualTo($amountDue) => TeamMemberSettlement::STATUS_PAID,
                    default => TeamMemberSettlement::STATUS_PARTIAL,
                },
            ]);
            $this->settlementService->refreshBatchStatus($settlement->batch()->firstOrFail());

            return $lockedPayment->refresh();
        }, didWrite: function () use (&$changed): bool { return $changed; });
    }

    public function rejectPayment(
        TeamSettlementPayment $payment,
        User $teamActor,
        ?string $reason = null,
    ): TeamSettlementPayment {
        $team = $payment->financeScope()->firstOrFail();
        $this->authorizeConfirmation($team, $teamActor);
        $reason = trim((string) $reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => __('lang.team_contribution_rejection_reason_invalid')]);
        }
        $personalScopeId = $this->linkedPersonalScopeId($payment);
        $changed = false;

        return app(ScopeWriteFence::class)->run([(int) $team->id, $personalScopeId], function () use ($payment, $teamActor, $reason, $team, $personalScopeId, &$changed): TeamSettlementPayment {
            $changed = false;
            [$lockedPayment, $settlement, $operation] = $this->lockPaymentForReview($payment, $teamActor, $team, $personalScopeId);

            if ($lockedPayment->status === TeamSettlementPayment::STATUS_REJECTED && $lockedPayment->rejection_reason === $reason) {
                return $lockedPayment;
            }
            if ($lockedPayment->status !== TeamSettlementPayment::STATUS_PENDING_CONFIRMATION) {
                throw new ConflictHttpException(__('lang.payment_already_processed'));
            }

            $changed = true;
            $lockedPayment->update([
                'status' => TeamSettlementPayment::STATUS_REJECTED,
                'rejected_by_user_id' => $teamActor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);
            $operation->update(['status' => FinanceOperationStatus::Rejected, 'rejected_by_user_id' => $teamActor->id,
                'rejected_at' => now(), 'rejection_reason' => $reason]);
            $lockedPayment->teamTransaction()->update(['status' => 'rejected']);

            $hasPending = TeamSettlementPayment::query()
                ->where('settlement_id', $settlement->id)
                ->where('status', TeamSettlementPayment::STATUS_PENDING_CONFIRMATION)
                ->exists();
            $paid = BigDecimal::of($settlement->amount_paid);
            $due = $this->effectiveDue($settlement);
            $status = match (true) {
                $hasPending => TeamMemberSettlement::STATUS_PENDING_CONFIRMATION,
                $paid->isGreaterThanOrEqualTo($due) => TeamMemberSettlement::STATUS_PAID,
                $paid->isZero() => TeamMemberSettlement::STATUS_OPEN,
                default => TeamMemberSettlement::STATUS_PARTIAL,
            };

            $settlement->update(['status' => $status]);
            $this->settlementService->refreshBatchStatus($settlement->batch()->firstOrFail());

            return $lockedPayment->refresh();
        }, didWrite: function () use (&$changed): bool { return $changed; });
    }

    /** Identify both scope locks before locking obligations and payment rows. */
    private function linkedPersonalScopeId(TeamSettlementPayment $payment): int
    {
        $scopeId = DB::table('team_settlement_payments as payment')
            ->join('transactions as personal', 'personal.id', '=', 'payment.personal_transaction_id')
            ->where('payment.id', $payment->id)->value('personal.finance_scope_id');
        if (! $scopeId) {
            throw ValidationException::withMessages(['payment' => __('lang.team_settlement_currency_error')]);
        }

        return (int) $scopeId;
    }

    /** The scope fence is already held in ID order before Team → debt → payment. */
    private function lockPaymentForReview(TeamSettlementPayment $payment, User $actor, FinanceScope $team, int $expectedPersonalScopeId): array
    {
        $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
        $guard = app(ImportAuthorizationSnapshotGuard::class);
        $grants = $guard->lockAndVerify($actor, (int) $team->id, 'payment');
        $this->authorizeConfirmation($team, $actor);
        abort_unless(User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->exists()
            && app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.settlements.confirm'), 403);
        $settlement = TeamMemberSettlement::query()->where('finance_scope_id', $team->id)
            ->lockForUpdate()->findOrFail($payment->settlement_id);
        $locked = TeamSettlementPayment::query()->where('finance_scope_id', $team->id)
            ->where('settlement_id', $settlement->id)->lockForUpdate()->findOrFail($payment->id);
        abort_if((int) $locked->initiated_by_user_id === (int) $actor->id, 403);
        $operation = FinanceOperation::query()->lockForUpdate()->findOrFail($locked->finance_operation_id);
        if ($operation->type !== FinanceOperationType::TeamSettlementPayment || $operation->status->value !== $locked->status) {
            throw ValidationException::withMessages(['payment' => __('lang.team_settlement_currency_error')]);
        }
        $links = FinanceOperationTransaction::query()->where('finance_operation_id', $operation->id)
            ->orderBy('id')->lockForUpdate()->get();
        if ($links->count() !== 2
            || (int) $links->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)?->transaction_id !== (int) $locked->team_payment_transaction_id
            || (int) $links->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)?->transaction_id !== (int) $locked->personal_transaction_id) {
            throw ValidationException::withMessages(['payment' => __('lang.team_settlement_currency_error')]);
        }
        $transactions = Transaction::query()->whereIn('id', [$locked->team_payment_transaction_id, $locked->personal_transaction_id])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $teamTransaction = $transactions->get($locked->team_payment_transaction_id);
        $personalTransaction = $transactions->get($locked->personal_transaction_id);
        $personalScope = $personalTransaction ? FinanceScope::withTrashed()->find($personalTransaction->finance_scope_id) : null;
        $teamStatus = match ($locked->status) {
            TeamSettlementPayment::STATUS_PENDING_CONFIRMATION => 'pending_confirmation',
            TeamSettlementPayment::STATUS_CONFIRMED => 'settled',
            TeamSettlementPayment::STATUS_REJECTED => 'rejected',
            default => null,
        };
        if (! $teamTransaction || ! $personalTransaction || ! $personalScope
            || (int) $personalScope->id !== $expectedPersonalScopeId
            || (int) $locked->member_user_id !== (int) $settlement->member_user_id
            || (int) $operation->initiated_by_user_id !== (int) $locked->member_user_id
            || (int) $locked->initiated_by_user_id !== (int) $locked->member_user_id
            || (int) $teamTransaction->created_by_user_id !== (int) $locked->member_user_id
            || (int) $personalTransaction->created_by_user_id !== (int) $locked->member_user_id
            || (int) $teamTransaction->finance_scope_id !== (int) $team->id
            || $personalScope->type !== FinanceScopeType::Personal || (int) $personalScope->owner_user_id !== (int) $locked->member_user_id
            || $teamTransaction->type !== 'income' || $teamTransaction->status !== $teamStatus
            || $personalTransaction->type !== 'expense' || $personalTransaction->status !== 'settled') {
            throw ValidationException::withMessages(['payment' => __('lang.team_settlement_currency_error')]);
        }
        $currency = $this->settlementCurrency($settlement, 'payment');
        app(TeamCurrencyGuard::class)->inspect($team, $currency, 'payment');
        $inspection = app(\App\Services\Scopes\TeamObligationCurrencyInspector::class)->inspect($team, $currency, current: true);
        if (collect($inspection['issues'])->contains(fn (array $issue): bool =>
            $issue['entity'] === 'payment' && (int) $issue['id'] === (int) $locked->id)) {
            throw ValidationException::withMessages(['payment' => __('lang.team_settlement_currency_error')]);
        }
        $guard->lockMasters([], [(int) $teamTransaction->sub_category_id], $grants);
        app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($actor, $teamTransaction, FinanceContext::team($team));

        return [$locked, $settlement, $operation];
    }

    private function settlementCurrency(TeamMemberSettlement $settlement, string $field): string
    {
        $currencies = $settlement->splits()->with('transaction')->get()->map(function ($split): string {
            return $split->transaction
                ? app(TransactionCurrencyReader::class)->historical($split->transaction)
                : '';
        })->unique();
        $batchCurrency = strtoupper(trim((string) $settlement->batch()->value('currency')));
        if ($currencies->count() !== 1 || $currencies->contains('') || $currencies->contains('UNKNOWN')
            || $batchCurrency === '' || $batchCurrency !== $currencies->first()) {
            throw ValidationException::withMessages([$field => __('lang.team_settlement_currency_error')]);
        }

        return $currencies->first();
    }

    private function effectiveDue(TeamMemberSettlement $settlement): BigDecimal
    {
        $adjustments = DB::table('settlement_adjustments')->where('team_member_settlement_id', $settlement->id)
            ->orderBy('id')->lockForUpdate()->get(['amount'])
            ->reduce(fn (BigDecimal $sum, $adjustment): BigDecimal => $sum->plus($adjustment->amount), BigDecimal::zero());

        return BigDecimal::of($settlement->amount_due)->plus($adjustments);
    }

    private function assertActiveMember(FinanceScope $team, User $member): void
    {
        $active = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $member->id)
            ->where('status', 'active')
            ->exists();

        if (! $active) {
            throw ValidationException::withMessages([
                'member' => __('lang.settlement_member_inactive'),
            ]);
        }
    }

    private function assertIndependentReviewer(FinanceScope $team, User $member, int $teamLeafId): void
    {
        $members = FinanceScopeMember::query()->where('finance_scope_id', $team->id)->where('status', 'active')
            ->where('user_id', '!=', $member->id)->orderBy('user_id')->lockForUpdate()->get();
        foreach ($members as $membership) {
            $reviewer = User::query()->whereKey($membership->user_id)->where('status', 'active')->lockForUpdate()->first();
            if (! $reviewer || ! $this->permissions->canInScope($reviewer, $team, 'teams.settlements.confirm')) {
                continue;
            }
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($reviewer, (int) $team->id, 'team');
            $guard->lockMasters([], [$teamLeafId], $grants);
            if (app(ScopedPermissionReadLock::class)->allows($reviewer, $team, 'teams.settlements.confirm')
                && app(CategoryScopeService::class)->allowsSubCategory($reviewer, $teamLeafId, FinanceContext::team($team))) {
                return;
            }
        }

        throw ValidationException::withMessages(['team' => __('lang.team_settlement_reviewer_required')]);
    }

    private function authorizeConfirmation(FinanceScope $team, User $actor): void
    {
        $this->assertActiveMember($team, $actor);
        $canConfirm = (int) $team->owner_user_id === (int) $actor->id
            || $this->permissions->canInScope($actor, $team, 'teams.settlements.confirm');

        if (! $canConfirm) {
            throw ValidationException::withMessages([
                'actor' => __('lang.settlement_confirm_forbidden'),
            ]);
        }
    }

    private function accountInScope(int $accountId, FinanceScope $scope, string $field): Account
    {
        $account = Account::query()
            ->whereKey($accountId)
            ->where('finance_scope_id', $scope->id)
            ->where('is_active', true)
            ->first();

        if (! $account) {
            throw ValidationException::withMessages([
                $field => __('lang.settlement_account_scope_invalid'),
            ]);
        }

        return $account;
    }

    private function subCategoryInScope(
        int $subCategoryId,
        FinanceScope $scope,
        string $type,
        string $field,
    ): SubCategory {
        $subCategory = SubCategory::query()
            ->whereKey($subCategoryId)
            ->where('finance_scope_id', $scope->id)
            ->where('is_active', true)
            ->whereHas('category', fn ($query) => $query
                ->where('finance_scope_id', $scope->id)
                ->where('type', $type)
                ->where('is_active', true))
            ->first();

        $invalidAncestor = $subCategory && $subCategory->ancestors()->withTrashed()->lockForUpdate()->get()
            ->contains(fn (SubCategory $ancestor): bool => ! $ancestor->is_active || $ancestor->trashed());
        if (! $subCategory || $subCategory->children()->exists() || $invalidAncestor) {
            throw ValidationException::withMessages([
                $field => __('lang.settlement_category_scope_invalid'),
            ]);
        }

        return $subCategory;
    }

    private function minorUnits(string|int|float $value, string $field): int
    {
        $amount = $this->parseMinorUnits($value, $field);

        if ($amount <= 0) {
            throw ValidationException::withMessages([
                $field => __('lang.amount_positive_message'),
            ]);
        }

        return $amount;
    }

    private function minorUnitsAllowZero(string|int|float $value): int
    {
        return $this->parseMinorUnits($value, 'amount_paid');
    }

    private function parseMinorUnits(string|int|float $value, string $field): int
    {
        $normalized = trim((string) $value);

        if (! preg_match('/^\d+(?:\.\d{1,3})?$/', $normalized)) {
            throw ValidationException::withMessages([
                $field => __('lang.team_settlement_amount_invalid'),
            ]);
        }

        [$whole, $fraction] = array_pad(explode('.', $normalized, 2), 2, '');
        $digits = ltrim($whole.str_pad($fraction, 3, '0'), '0') ?: '0';
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw ValidationException::withMessages([
                $field => __('lang.team_settlement_amount_invalid'),
            ]);
        }

        return (int) $digits;
    }

    private function formatMinorUnits(int $amount): string
    {
        return intdiv($amount, 1000).'.'.str_pad((string) ($amount % 1000), 3, '0', STR_PAD_LEFT);
    }
}
