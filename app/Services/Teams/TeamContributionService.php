<?php

namespace App\Services\Teams;

use App\Contracts\Auth\PermissionProvider;
use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\FinanceOperationStatus;
use App\Enums\FinanceOperationTransactionRole;
use App\Enums\FinanceOperationType;
use App\Enums\FinanceScopeType;
use App\Enums\ScopeCapability;
use App\Enums\TeamContributionEntryMode;
use App\Enums\TransactionType;
use App\Events\TeamContributionConfirmed;
use App\Events\TeamContributionRecorded;
use App\Events\TeamContributionRejected;
use App\Events\TeamContributionSubmitted;
use App\Finance\FinanceContext;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceOperation;
use App\Models\FinanceOperationTransaction;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\SubCategory;
use App\Models\TeamContribution;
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

final class TeamContributionService
{
    public function __construct(
        private readonly PermissionProvider $permissions,
        private readonly ScopeCapabilityResolver $capabilities,
        private readonly TeamContributionSettingService $settings,
        private readonly PersonalFinanceScopeService $personalScopes,
    ) {}

    public function recordedDateResolution(User $actor, FinanceScope $team, string $date, string $time, mixed $expectedVersion): array
    {
        return app(ScopeWriteFence::class)->run([(int) $team->id], function () use ($actor, $team, $date, $time, $expectedVersion): array {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $this->assertNewContributionAllowed($team, $actor, 'teams.contributions.record');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.contributions.record'), 403);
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

    public function submitFromPersonal(User $member, FinanceScope $team, array $input): FinanceOperation
    {
        $this->assertNewContributionAllowed($team, $member, 'teams.contributions.create');
        $data = $this->validateMemberInput($input);
        $personalScope = $this->personalScopes->getOrCreateForUser($member);
        $account = Account::withTrashed()->where('finance_scope_id', $personalScope->id)->findOrFail($data['personal_account_id']);
        $intent = ['team_id' => (int) $team->id, 'contributor_id' => (int) $member->id,
            'entry_mode' => TeamContributionEntryMode::MemberPersonal->value, 'amount' => $this->normalizeAmount($data['amount']),
            'currency' => strtoupper(trim((string) $account->currency)), 'contributed_at' => CarbonImmutable::parse($data['contributed_at'])->toDateString(),
            'personal_account_id' => (int) $data['personal_account_id'], 'personal_sub_category_id' => (int) $data['personal_sub_category_id'],
            'description' => $data['description'] ?? null];
        if (isset($data['date_resolutions']['contributed_at'])) {
            $choice = $data['date_resolutions']['contributed_at'];
            $intent['date_resolution'] = ['time' => $choice['time'], 'offset_seconds' => (int) $choice['offset_seconds']];
        }
        $authorize = function () use ($team, $member, $personalScope): void {
            $lockedTeam = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($member, (int) $lockedTeam->id, 'team_id');
            $this->assertNewContributionAllowed($lockedTeam, $member, 'teams.contributions.create');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($member, $lockedTeam, 'teams.contributions.create'), 403);
            $personal = FinanceScope::query()->lockForUpdate()->findOrFail($personalScope->id);
            abort_unless($personal->type === FinanceScopeType::Personal && $personal->status === 'active'
                && (int) $personal->owner_user_id === (int) $member->id, 403);
        };
        $created = false;
        $operation = app(ScopeWriteFence::class)->run([(int) $team->id, (int) $personalScope->id],
            function () use ($member, $team, $personalScope, $data, $intent, $authorize, $input, &$created): FinanceOperation {
                $created = false;
                return app(TeamContributionIdempotencyService::class)->execute($member, FinanceOperationType::TeamContribution,
                    $data['idempotency_key'], $intent, $authorize, function () use ($member, $team, $input, &$created): FinanceOperation {
                        $created = true;
                        return $this->createPersonalContribution($member, $team, [...$input, 'idempotency_key' => (string) Str::uuid()]);
                    }, function () use ($team, $personalScope, $input): void {
                        $guard = app(\App\Services\Scopes\ScopeSettingsVersionGuard::class);
                        $guard->assertCurrent((int) $personalScope->id, $input['scope_settings_version'] ?? null);
                        $guard->assertCurrent((int) $team->id, $input['team_settings_version'] ?? null);
                    });
            }, didWrite: function () use (&$created): bool { return $created; });

        return $this->loadOperation($operation);
    }

    public function recordByTeam(User $actor, FinanceScope $team, array $input): FinanceOperation
    {
        $this->assertNewContributionAllowed($team, $actor, 'teams.contributions.record');
        $data = Validator::make($input, [
            'idempotency_key' => ['required', 'uuid'], 'contributor_user_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'contributed_at' => ['required', 'date'],
            'team_account_id' => ['nullable', 'integer'], 'team_sub_category_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:5000'],
            'date_resolutions' => ['sometimes', 'array:contributed_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
        ])->validate();
        $currency = app(TeamCurrencyGuard::class)->inspect($team, null, 'team_id');
        $intent = ['team_id' => (int) $team->id, 'contributor_id' => (int) $data['contributor_user_id'],
            'entry_mode' => TeamContributionEntryMode::TeamRecorded->value, 'amount' => $this->normalizeAmount($data['amount']),
            'currency' => $currency, 'contributed_at' => CarbonImmutable::parse($data['contributed_at'])->toDateString(),
            'team_account_id' => isset($data['team_account_id']) ? (int) $data['team_account_id'] : null,
            'team_sub_category_id' => isset($data['team_sub_category_id']) ? (int) $data['team_sub_category_id'] : null,
            'note' => $data['note'] ?? null];
        if (isset($data['date_resolutions']['contributed_at'])) {
            $choice = $data['date_resolutions']['contributed_at'];
            $intent['date_resolution'] = ['time' => $choice['time'], 'offset_seconds' => (int) $choice['offset_seconds']];
        }
        $lockedTeam = null;
        $grants = [];
        $authorize = function () use ($team, $actor, $data, &$lockedTeam, &$grants): void {
            $lockedTeam = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $grants = app(ImportAuthorizationSnapshotGuard::class)->lockAndVerify($actor, (int) $lockedTeam->id, 'team_sub_category_id');
            $this->assertNewContributionAllowed($lockedTeam, $actor, 'teams.contributions.record');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($actor, $lockedTeam, 'teams.contributions.record'), 403);
            $contributor = User::query()->where('status', 'active')->lockForUpdate()->find($data['contributor_user_id']);
            abort_unless($contributor && $this->isActiveMember($lockedTeam, $contributor), 403);
        };
        $authorizeReplay = function (FinanceOperation $operation) use ($actor, &$lockedTeam, &$grants): void {
            $transaction = $operation->teamInflowLink?->transaction;
            abort_unless($transaction && (int) $transaction->finance_scope_id === (int) $lockedTeam->id, 404);
            app(ImportAuthorizationSnapshotGuard::class)->lockMasters([], [(int) $transaction->sub_category_id], $grants);
            app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($actor, $transaction, FinanceContext::team($lockedTeam));
        };
        $created = false;
        $operation = app(ScopeWriteFence::class)->run([(int) $team->id],
            function () use ($actor, $team, $data, $intent, $authorize, $input, $authorizeReplay, &$lockedTeam, &$created): FinanceOperation {
                $created = false;
                return app(TeamContributionIdempotencyService::class)->execute($actor, FinanceOperationType::TeamContribution,
                    $data['idempotency_key'], $intent, $authorize, function () use ($actor, $team, $input, &$created): FinanceOperation {
                        $created = true;
                        return $this->createTeamContribution($actor, $team, [...$input, 'idempotency_key' => (string) Str::uuid()]);
                    }, function () use (&$lockedTeam, $input): void {
                        app(\App\Services\Scopes\ScopeSettingsVersionGuard::class)
                            ->assertCurrent((int) $lockedTeam->id, $input['scope_settings_version'] ?? null);
                    }, $authorizeReplay);
            }, didWrite: function () use (&$created): bool { return $created; });

        return $this->loadOperation($operation);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function createPersonalContribution(User $member, FinanceScope $team, array $input): FinanceOperation
    {
        $this->assertNewContributionAllowed($team, $member, 'teams.contributions.create');
        $data = $this->validateMemberInput($input);
        $amount = $this->normalizeAmount($data['amount']);
        $contributedAt = CarbonImmutable::parse($data['contributed_at'])->toDateString();

        if (! $this->settings->hasIndependentReviewer($team, $member)) {
            throw ValidationException::withMessages(['team_id' => __('lang.team_contribution_reviewer_required')]);
        }

        $teamSettings = $this->settings->defaultsForContribution($team);
        $personalScope = $this->personalScopes->getOrCreateForUser($member);
        $personalAccount = $this->personalAccount($personalScope, (int) $data['personal_account_id']);
        $personalCurrency = strtoupper(trim((string) $personalAccount->currency));
        $teamCurrency = strtoupper(trim((string) $teamSettings->defaultContributionAccount?->currency));
        if ($personalCurrency === '' || $teamCurrency === '' || $personalCurrency !== $teamCurrency) {
            throw ValidationException::withMessages([
                'personal_account_id' => __('lang.team_settlement_account_currency_error'),
            ]);
        }
        app(MoneyAmountPrecision::class)->assertAllowed($amount, $personalCurrency);
        $personalSubCategory = $this->personalExpenseSubCategory(
            $personalScope,
            (int) $data['personal_sub_category_id'],
        );

        return DB::transaction(function () use (
            $member,
            $team,
            $teamSettings,
            $personalScope,
            $personalAccount,
            $personalSubCategory,
            $data,
            $amount,
            $contributedAt,
        ): FinanceOperation {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $this->assertNewContributionAllowed($team, $member, 'teams.contributions.create');
            abort_unless(app(ScopedPermissionReadLock::class)->allows($member, $team, 'teams.contributions.create'), 403);
            $personalScope = FinanceScope::query()->lockForUpdate()->findOrFail($personalScope->id);
            abort_unless($personalScope->type === FinanceScopeType::Personal && $personalScope->status === 'active'
                && (int) $personalScope->owner_user_id === (int) $member->id, 403);
            $personalAccount = Account::query()->where('finance_scope_id', $personalScope->id)->where('is_active', true)
                ->lockForUpdate()->find($personalAccount->id);
            if (! $personalAccount) {
                throw ValidationException::withMessages(['personal_account_id' => __('lang.team_contribution_personal_account_invalid')]);
            }
            $personalSubCategory = SubCategory::query()->where('finance_scope_id', $personalScope->id)->where('is_active', true)
                ->lockForUpdate()->find($personalSubCategory->id);
            $category = $personalSubCategory ? Category::query()->where('finance_scope_id', $personalScope->id)
                ->where('is_active', true)->where('type', TransactionType::Expense->value)
                ->lockForUpdate()->find($personalSubCategory->category_id) : null;
            $invalidAncestor = $personalSubCategory && $personalSubCategory->ancestors()->withTrashed()->lockForUpdate()->get()
                ->contains(fn (SubCategory $ancestor): bool => ! $ancestor->is_active || $ancestor->trashed());
            if (! $personalSubCategory || ! $category || $personalSubCategory->children()->exists()
                || $invalidAncestor) {
                throw ValidationException::withMessages(['personal_sub_category_id' => __('lang.team_contribution_personal_sub_category_invalid')]);
            }
            if (! $this->settings->hasIndependentReviewer($team, $member)) {
                throw ValidationException::withMessages(['team_id' => __('lang.team_contribution_reviewer_required')]);
            }
            $teamSettings = $this->settings->lockDefaultsForContribution($team);
            $currentTeamCurrency = strtoupper(trim((string) $teamSettings->defaultContributionAccount->currency));
            if ($currentTeamCurrency === '' || $currentTeamCurrency !== strtoupper(trim((string) $personalAccount->currency))) {
                throw ValidationException::withMessages(['personal_account_id' => __('lang.team_settlement_account_currency_error')]);
            }
            app(TeamCurrencyGuard::class)->assertWritable($team, $currentTeamCurrency, 'team_id');
            app(MoneyAmountPrecision::class)->assertAllowed($amount, $currentTeamCurrency);
            try {
                $choice = $data['date_resolutions']['contributed_at'] ?? null;
                $dateAnchor = $choice === null
                    ? \App\Services\Scopes\LocalDateAnchor::fromUserDate($contributedAt, (string) $personalScope->business_timezone)
                    : \App\Services\Scopes\LocalDateAnchor::fromExplicit($contributedAt, (string) $personalScope->business_timezone,
                        $choice['time'], (int) $choice['offset_seconds']);
                $teamDate = $dateAnchor->inZone((string) $team->business_timezone)->format('Y-m-d');
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['contributed_at' => \App\Services\Scopes\ScopeDateError::message($contributedAt, (string) $personalScope->business_timezone)]);
            }
            $operation = FinanceOperation::query()->create([
                'type' => FinanceOperationType::TeamContribution,
                'status' => FinanceOperationStatus::PendingConfirmation,
                'idempotency_key' => $data['idempotency_key'],
                'initiated_by_user_id' => $member->id,
                'occurred_at' => $dateAnchor->utc(),
            ]);
            $reference = "TEAM-CONTRIBUTION-{$operation->id}";
            $operation->update(['reference' => $reference]);

            TeamContribution::createWithDateAnchor('contributed_at', $dateAnchor, [
                'finance_operation_id' => $operation->id,
                'finance_scope_id' => $team->id,
                'contributor_user_id' => $member->id,
                'entry_mode' => TeamContributionEntryMode::MemberPersonal,
                'amount' => $amount,
                'contributed_at' => $teamDate,
            ]);

            $personalTransaction = Transaction::recordForDateAnchor($dateAnchor, [
                'created_by_user_id' => $member->id,
                'finance_scope_id' => $personalAccount->finance_scope_id,
                'project_id' => null,
                'account_id' => $personalAccount->id,
                'sub_category_id' => $personalSubCategory->id,
                'type' => TransactionType::Expense->value,
                'status' => 'settled',
                'name' => __('lang.team_contribution_personal_transaction_name', ['team' => $team->name]),
                'amount' => $amount,
                'transaction_date' => $contributedAt,
                'reference' => $reference,
                'description' => $data['description'] ?? null,
            ]);

            $teamTransaction = Transaction::recordForDateAnchor($dateAnchor, [
                'created_by_user_id' => $member->id,
                'finance_scope_id' => $team->id,
                'project_id' => null,
                'account_id' => $teamSettings->default_contribution_account_id,
                'sub_category_id' => $teamSettings->default_contribution_sub_category_id,
                'type' => TransactionType::Income->value,
                'status' => 'pending_confirmation',
                'name' => __('lang.team_contribution_team_transaction_name', ['member' => $member->name]),
                'amount' => $amount,
                'transaction_date' => $teamDate,
                'reference' => $reference,
                'description' => null,
            ]);

            $legGuard = app(OperationLegGuard::class);
            $legGuard->attach($operation, $personalTransaction, FinanceOperationTransactionRole::PersonalOutflow,
                (int) $personalScope->id, (int) $member->id, $amount, $currentTeamCurrency, 'settled');
            $legGuard->attach($operation, $teamTransaction, FinanceOperationTransactionRole::TeamInflow,
                (int) $team->id, (int) $member->id, $amount, $currentTeamCurrency, 'pending_confirmation');

            $loaded = $this->loadOperation($operation);
            TeamContributionSubmitted::dispatch(
                $loaded->id,
                $team->id,
                $member->id,
                $amount,
                $loaded->status->value,
            );

            return $loaded;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function createTeamContribution(User $actor, FinanceScope $team, array $input): FinanceOperation
    {
        $this->assertNewContributionAllowed($team, $actor, 'teams.contributions.record');
        $data = Validator::make($input, [
            'idempotency_key' => ['required', 'uuid'],
            'contributor_user_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'contributed_at' => ['required', 'date'],
            'team_account_id' => ['nullable', 'integer'],
            'team_sub_category_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:5000'],
            'date_resolutions' => ['sometimes', 'array:contributed_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
        ])->validate();

        $contributor = User::query()
            ->where('status', 'active')
            ->find($data['contributor_user_id']);
        abort_unless($contributor && $this->isActiveMember($team, $contributor), 403);

        $amount = $this->normalizeAmount($data['amount']);
        $contributedAt = CarbonImmutable::parse($data['contributed_at'])->toDateString();
        $teamSettings = $this->settings->defaultsForContribution($team);
        $canOverrideDimensions = $this->permissions->canInScope($actor, $team, 'accounts.view')
            && $this->permissions->canInScope($actor, $team, 'categories.view');
        $accountId = $canOverrideDimensions && ! empty($data['team_account_id'])
            ? (int) $data['team_account_id']
            : (int) $teamSettings->default_contribution_account_id;
        $subCategoryId = $canOverrideDimensions && ! empty($data['team_sub_category_id'])
            ? (int) $data['team_sub_category_id']
            : (int) $teamSettings->default_contribution_sub_category_id;
        $teamAccount = $this->settings->resolveContributionAccount($team, $accountId);
        $currency = strtoupper(trim((string) $teamAccount->currency));
        if ($currency === '') {
            throw ValidationException::withMessages(['team_account_id' => __('lang.team_settlement_account_currency_error')]);
        }
        app(MoneyAmountPrecision::class)->assertAllowed($amount, $currency);
        $teamSubCategory = $this->settings->resolveContributionSubCategory($team, $subCategoryId);

        return DB::transaction(function () use (
            $actor,
            $team,
            $contributor,
            $data,
            $amount,
            $contributedAt,
            $teamAccount,
            $teamSubCategory,
            $canOverrideDimensions,
        ): FinanceOperation {
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $this->assertNewContributionAllowed($team, $actor, 'teams.contributions.record');
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $team->id, 'team_sub_category_id');
            $permissionLock = app(ScopedPermissionReadLock::class);
            abort_unless($permissionLock->allows($actor, $team, 'teams.contributions.record'), 403);
            $contributor = User::query()->where('status', 'active')->lockForUpdate()->find($contributor->id);
            abort_unless($contributor && $this->isActiveMember($team, $contributor), 403);

            $settings = $this->settings->lockDefaultsForContribution($team);
            if ($canOverrideDimensions && (! empty($data['team_account_id']) || ! empty($data['team_sub_category_id']))) {
                abort_unless($permissionLock->allows($actor, $team, 'accounts.view')
                    && $permissionLock->allows($actor, $team, 'categories.view'), 403);
            }
            $accountId = $canOverrideDimensions && ! empty($data['team_account_id'])
                ? (int) $data['team_account_id'] : (int) $settings->default_contribution_account_id;
            $subCategoryId = $canOverrideDimensions && ! empty($data['team_sub_category_id'])
                ? (int) $data['team_sub_category_id'] : (int) $settings->default_contribution_sub_category_id;
            [$teamAccount, $teamSubCategory] = $this->settings->lockContributionDestinations($team, $accountId, $subCategoryId);
            $guard->lockMasters([$accountId], [$subCategoryId], $grants);
            app(CategoryScopeService::class)->assertAllowsSubCategory($actor, $subCategoryId, FinanceContext::team($team), 'team_sub_category_id');
            $currency = strtoupper(trim((string) $teamAccount->currency));
            if ($currency === '') {
                throw ValidationException::withMessages(['team_account_id' => __('lang.team_settlement_account_currency_error')]);
            }
            app(TeamCurrencyGuard::class)->assertWritable($team, $currency, 'team_id');
            app(MoneyAmountPrecision::class)->assertAllowed($amount, $currency);

            try {
                $choice = $data['date_resolutions']['contributed_at'] ?? null;
                $dateAnchor = $choice === null
                    ? \App\Services\Scopes\LocalDateAnchor::fromUserDate($contributedAt, (string) $team->business_timezone)
                    : \App\Services\Scopes\LocalDateAnchor::fromExplicit($contributedAt, (string) $team->business_timezone,
                        $choice['time'], (int) $choice['offset_seconds']);
            } catch (\InvalidArgumentException) {
                throw ValidationException::withMessages(['contributed_at' => \App\Services\Scopes\ScopeDateError::message($contributedAt, (string) $team->business_timezone)]);
            }

            $operation = FinanceOperation::query()->create([
                'type' => FinanceOperationType::TeamContribution,
                'status' => FinanceOperationStatus::Confirmed,
                'idempotency_key' => $data['idempotency_key'],
                'initiated_by_user_id' => $actor->id,
                'confirmed_by_user_id' => $actor->id,
                'occurred_at' => $dateAnchor->utc(),
                'confirmed_at' => now(),
            ]);
            $reference = "TEAM-CONTRIBUTION-{$operation->id}";
            $operation->update(['reference' => $reference]);

            TeamContribution::createWithDateAnchor('contributed_at', $dateAnchor, [
                'finance_operation_id' => $operation->id,
                'finance_scope_id' => $team->id,
                'contributor_user_id' => $contributor->id,
                'entry_mode' => TeamContributionEntryMode::TeamRecorded,
                'amount' => $amount,
                'contributed_at' => $contributedAt,
            ]);

            $teamTransaction = Transaction::recordForDateAnchor($dateAnchor, [
                'created_by_user_id' => $actor->id,
                'finance_scope_id' => $team->id,
                'project_id' => null,
                'account_id' => $teamAccount->id,
                'sub_category_id' => $teamSubCategory->id,
                'type' => TransactionType::Income->value,
                'status' => 'settled',
                'name' => __('lang.team_contribution_team_transaction_name', ['member' => $contributor->name]),
                'amount' => $amount,
                'transaction_date' => $contributedAt,
                'reference' => $reference,
                'description' => $data['note'] ?? null,
            ]);

            app(OperationLegGuard::class)->attach($operation, $teamTransaction,
                FinanceOperationTransactionRole::TeamInflow, (int) $team->id, (int) $actor->id, $amount, $currency, 'settled');

            $loaded = $this->loadOperation($operation);
            TeamContributionRecorded::dispatch(
                $loaded->id,
                $team->id,
                $contributor->id,
                $amount,
                $loaded->status->value,
            );

            return $loaded;
        });
    }

    public function confirm(User $actor, FinanceScope $team, FinanceOperation $operation): FinanceOperation
    {
        $this->assertReviewAllowed($team, $actor);

        $personalScopeId = $this->linkedPersonalScopeId($operation);
        $scopeIds = array_values(array_filter([(int) $team->id, $personalScopeId]));
        $changed = false;
        return app(ScopeWriteFence::class)->run($scopeIds, function () use ($actor, $team, $operation, $personalScopeId, &$changed): FinanceOperation {
            $changed = false;
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $team->id, 'operation');
            $this->assertCurrentReviewerAllowed($team, $actor);
            [$lockedOperation, $teamTransaction] = $this->lockPendingOperation($team, $operation);
            $guard->lockMasters([], [(int) $teamTransaction->sub_category_id], $grants);
            app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($actor, $teamTransaction, FinanceContext::team($team));
            $this->assertNotContributor($lockedOperation, $actor);
            $this->assertReviewLegs($team, $lockedOperation, $teamTransaction, $personalScopeId);
            if ($lockedOperation->status === FinanceOperationStatus::Confirmed) {
                return $this->loadOperation($lockedOperation);
            }
            if ($lockedOperation->status !== FinanceOperationStatus::PendingConfirmation) {
                throw new ConflictHttpException(__('lang.contribution_already_processed'));
            }

            $changed = true;
            $lockedOperation->update([
                'status' => FinanceOperationStatus::Confirmed,
                'confirmed_by_user_id' => $actor->id,
                'confirmed_at' => now(),
            ]);
            $teamTransaction->update(['status' => 'settled']);

            $loaded = $this->loadOperation($lockedOperation);
            TeamContributionConfirmed::dispatch(
                $loaded->id,
                $team->id,
                $loaded->teamContribution->contributor_user_id,
                $loaded->teamContribution->amount,
                $loaded->status->value,
            );

            return $loaded;
        }, didWrite: function () use (&$changed): bool { return $changed; });
    }

    public function reject(
        User $actor,
        FinanceScope $team,
        FinanceOperation $operation,
        string $reason,
    ): FinanceOperation {
        $this->assertReviewAllowed($team, $actor);
        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages([
                'reason' => __('lang.team_contribution_rejection_reason_invalid'),
            ]);
        }

        $personalScopeId = $this->linkedPersonalScopeId($operation);
        $scopeIds = array_values(array_filter([(int) $team->id, $personalScopeId]));
        $changed = false;
        return app(ScopeWriteFence::class)->run($scopeIds, function () use ($actor, $team, $operation, $reason, $personalScopeId, &$changed): FinanceOperation {
            $changed = false;
            $team = FinanceScope::query()->lockForUpdate()->findOrFail($team->id);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($actor, (int) $team->id, 'operation');
            $this->assertCurrentReviewerAllowed($team, $actor);
            [$lockedOperation, $teamTransaction] = $this->lockPendingOperation($team, $operation);
            $guard->lockMasters([], [(int) $teamTransaction->sub_category_id], $grants);
            app(CategoryScopeService::class)->includingArchived()->authorizeTransaction($actor, $teamTransaction, FinanceContext::team($team));
            $this->assertNotContributor($lockedOperation, $actor);
            $this->assertReviewLegs($team, $lockedOperation, $teamTransaction, $personalScopeId);
            if ($lockedOperation->status === FinanceOperationStatus::Rejected && $lockedOperation->rejection_reason === $reason) {
                return $this->loadOperation($lockedOperation);
            }
            if ($lockedOperation->status !== FinanceOperationStatus::PendingConfirmation) {
                throw new ConflictHttpException(__('lang.contribution_already_processed'));
            }

            $changed = true;
            $lockedOperation->update([
                'status' => FinanceOperationStatus::Rejected,
                'rejected_by_user_id' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);
            $teamTransaction->update(['status' => 'rejected']);

            $loaded = $this->loadOperation($lockedOperation);
            TeamContributionRejected::dispatch(
                $loaded->id,
                $team->id,
                $loaded->teamContribution->contributor_user_id,
                $loaded->teamContribution->amount,
                $loaded->status->value,
            );

            return $loaded;
        }, didWrite: function () use (&$changed): bool { return $changed; });
    }

    private function assertNewContributionAllowed(FinanceScope $team, User $actor, string $permission): void
    {
        $this->capabilities->assertSupports($team, ScopeCapability::MemberContribution);

        if ((string) $team->status !== 'active') {
            throw ValidationException::withMessages([
                'team' => __('lang.team_contribution_team_inactive'),
            ]);
        }

        abort_unless($this->isActiveMember($team, $actor), 403);
        $activeUser = User::query()->whereKey($actor->id)->where('status', 'active');
        if (DB::transactionLevel() > 0) {
            $activeUser->lockForUpdate();
        }
        abort_unless($activeUser->exists(), 403);
        abort_unless($this->permissions->canInScope($actor, $team, $permission), 403);
    }

    private function assertReviewAllowed(FinanceScope $team, User $actor): void
    {
        $this->capabilities->assertSupports($team, ScopeCapability::MemberContribution);
        abort_unless($this->permissions->canInScope($actor, $team, 'teams.contributions.confirm'), 403);
    }

    private function assertCurrentReviewerAllowed(FinanceScope $team, User $actor): void
    {
        $this->assertReviewAllowed($team, $actor);
        abort_unless($this->isActiveMember($team, $actor), 403);
        $active = User::query()->whereKey($actor->id)->where('status', 'active')->lockForUpdate()->first(['id']);
        abort_unless($active && app(ScopedPermissionReadLock::class)->allows($actor, $team, 'teams.contributions.confirm'), 403);
    }

    private function assertNotContributor(FinanceOperation $operation, User $actor): void
    {
        $contributorId = TeamContribution::query()->where('finance_operation_id', $operation->id)
            ->value('contributor_user_id');
        abort_if((int) $contributorId === (int) $actor->id, 403);
    }

    private function isActiveMember(FinanceScope $team, User $user): bool
    {
        $query = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $user->id)
            ->where('status', 'active');
        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->first() !== null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validateMemberInput(array $input): array
    {
        return Validator::make($input, [
            'idempotency_key' => ['required', 'uuid'],
            'personal_account_id' => ['required', 'integer'],
            'personal_sub_category_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'contributed_at' => ['required', 'date'],
            'date_resolutions' => ['sometimes', 'array:contributed_at'],
            'date_resolutions.*' => ['required', 'array:time,offset_seconds', 'required_array_keys:time,offset_seconds'],
            'date_resolutions.*.time' => ['required', 'date_format:H:i:s'],
            'date_resolutions.*.offset_seconds' => ['required', 'integer', 'between:-86399,86399'],
            'description' => ['nullable', 'string', 'max:5000'],
        ])->validate();
    }

    private function personalAccount(FinanceScope $personalScope, int $accountId): Account
    {
        $account = Account::query()
            ->where('finance_scope_id', $personalScope->id)
            ->where('is_active', true)
            ->find($accountId);

        if (! $account) {
            throw ValidationException::withMessages([
                'personal_account_id' => __('lang.team_contribution_personal_account_invalid'),
            ]);
        }

        return $account;
    }

    private function personalExpenseSubCategory(FinanceScope $personalScope, int $subCategoryId): SubCategory
    {
        $subCategory = SubCategory::query()
            ->where('finance_scope_id', $personalScope->id)
            ->where('is_active', true)
            ->whereHas('category', function ($query): void {
                $query->where('type', TransactionType::Expense->value)
                    ->where('is_active', true);
            })
            ->find($subCategoryId);

        if (! $subCategory) {
            throw ValidationException::withMessages([
                'personal_sub_category_id' => __('lang.team_contribution_personal_sub_category_invalid'),
            ]);
        }

        return $subCategory;
    }

    /**
     * @return array{FinanceOperation, Transaction}
     */
    private function lockPendingOperation(FinanceScope $team, FinanceOperation $operation): array
    {
        $lockedOperation = FinanceOperation::query()
            ->lockForUpdate()
            ->findOrFail($operation->id);
        $contribution = TeamContribution::query()
            ->lockForUpdate()
            ->where('finance_operation_id', $lockedOperation->id)
            ->where('finance_scope_id', $team->id)
            ->first();

        abort_unless(
            $lockedOperation->type === FinanceOperationType::TeamContribution && $contribution !== null,
            404,
        );

        $teamLink = FinanceOperationTransaction::query()
            ->lockForUpdate()
            ->where('finance_operation_id', $lockedOperation->id)
            ->where('role', FinanceOperationTransactionRole::TeamInflow->value)
            ->firstOrFail();
        $teamTransaction = Transaction::query()
            ->lockForUpdate()
            ->findOrFail($teamLink->transaction_id);

        abort_unless((int) $teamTransaction->finance_scope_id === (int) $team->id, 404);

        return [$lockedOperation, $teamTransaction];
    }

    private function linkedPersonalScopeId(FinanceOperation $operation): ?int
    {
        $scopeId = DB::table('finance_operation_transactions as link')
            ->join('transactions as personal', 'personal.id', '=', 'link.transaction_id')
            ->where('link.finance_operation_id', $operation->id)
            ->where('link.role', FinanceOperationTransactionRole::PersonalOutflow->value)
            ->value('personal.finance_scope_id');

        return $scopeId === null ? null : (int) $scopeId;
    }

    private function assertReviewLegs(FinanceScope $team, FinanceOperation $operation, Transaction $teamTransaction, ?int $expectedPersonalScopeId): void
    {
        $contribution = TeamContribution::query()->where('finance_operation_id', $operation->id)->firstOrFail();
        if ($contribution->entry_mode !== TeamContributionEntryMode::MemberPersonal) {
            throw new ConflictHttpException(__('lang.external_contribution_already_recorded'));
        }
        $links = FinanceOperationTransaction::query()->where('finance_operation_id', $operation->id)->orderBy('id')->lockForUpdate()->get();
        $personalId = $links->firstWhere('role', FinanceOperationTransactionRole::PersonalOutflow)?->transaction_id;
        $teamId = $links->firstWhere('role', FinanceOperationTransactionRole::TeamInflow)?->transaction_id;
        $personal = $personalId ? Transaction::query()->lockForUpdate()->find($personalId) : null;
        $scope = $personal ? FinanceScope::withTrashed()->find($personal->finance_scope_id) : null;
        $expectedTeamStatus = match ($operation->status) {
            FinanceOperationStatus::PendingConfirmation => 'pending_confirmation',
            FinanceOperationStatus::Confirmed => 'settled',
            FinanceOperationStatus::Rejected => 'rejected',
            default => null,
        };
        $reader = app(TransactionCurrencyReader::class);
        $currency = $reader->historical($teamTransaction);
        if ($links->count() !== 2 || (int) $teamId !== (int) $teamTransaction->id
            || ! $personal || ! $scope || (int) $scope->id !== $expectedPersonalScopeId || $scope->type !== FinanceScopeType::Personal
            || (int) $scope->owner_user_id !== (int) $contribution->contributor_user_id
            || (int) $operation->initiated_by_user_id !== (int) $contribution->contributor_user_id
            || (int) $personal->created_by_user_id !== (int) $contribution->contributor_user_id
            || (int) $teamTransaction->created_by_user_id !== (int) $contribution->contributor_user_id
            || $personal->type !== 'expense' || $personal->status !== 'settled'
            || $teamTransaction->type !== 'income' || $teamTransaction->status !== $expectedTeamStatus
            || ! BigDecimal::of($teamTransaction->amount)->isEqualTo($contribution->amount)
            || ! $currency || $currency === 'UNKNOWN'
            || $reader->historical($personal) !== $scope->currency_code
            || ! app(\App\Services\Scopes\ContributionCurrencyProof::class)->matches($teamTransaction, $personal)) {
            throw ValidationException::withMessages(['operation' => __('lang.team_settlement_account_currency_error')]);
        }
        app(TeamCurrencyGuard::class)->inspect($team, $currency, 'operation');
        app(MoneyAmountPrecision::class)->assertAllowed($contribution->amount, $currency, 'operation');
        app(MoneyAmountPrecision::class)->assertAllowed($personal->amount, $scope->currency_code, 'operation');
    }

    private function loadOperation(FinanceOperation $operation): FinanceOperation
    {
        return $operation->fresh([
            'teamContribution.contributor',
            'transactionLinks.transaction',
        ]);
    }

    private function normalizeAmount(mixed $amount): string
    {
        return (string) BigDecimal::of((string) $amount)->toScale(3);
    }
}
