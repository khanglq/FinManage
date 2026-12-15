<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Accounts\DeleteAccount;
use App\Finance\FinanceContext;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Teams\Concerns\ResolvesTeamFinanceScope;
use App\Infrastructure\Auth\ScopedPermissionReadLock;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Finance\MoneyAmountPrecision;
use App\Services\Import\ImportAuthorizationSnapshotGuard;
use App\Services\Teams\TeamCurrencyGuard;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class TeamAccountController extends Controller
{
    use ResolvesTeamFinanceScope;

    public function index(Request $request, FinanceScope $team): Response
    {
        $team = $this->teamScope($request);
        $canSeeBalance = $request->user()->can('accounts.balance.view');
        $canViewTransactions = $request->user()->can('transactions.view');
        $visible = app(CategoryScopeService::class)->includingArchived()
            ->applyToTransactions(Transaction::query(), $request->user(), FinanceContext::team($team))->select('id');
        $accounts = Account::query()
            ->forFinanceScope($team)
            ->withCount([
                'transactions' => fn ($query) => $query->where('finance_scope_id', $team->id)->whereIn('id', clone $visible),
                'transactions as hidden_transactions_count' => fn ($query) => $query->where('finance_scope_id', $team->id)->whereNotIn('id', clone $visible),
            ])
            ->orderBy('name')
            ->get()
            ->map(function (Account $account) use ($canSeeBalance, $canViewTransactions): array {
                $showBalance = $canSeeBalance && ! $account->hidden_transactions_count;

                return [
                    'id' => $account->id,
                    'name' => $account->name,
                    'account_number' => $account->account_number,
                    'opening_balance' => $showBalance ? $account->opening_balance : null,
                    'current_balance' => $showBalance ? $account->balanceInOwnScope() : null,
                    'transactions_count' => $canViewTransactions ? $account->transactions_count : null,
                    'description' => $account->description,
                    'type' => $account->type,
                    'currency' => $account->currency,
                    'is_active' => $account->is_active,
                ];
            });

        return Inertia::render('Teams/Accounts', [
            'team' => ['id' => $team->id, 'name' => $team->name, 'code' => $team->code],
            'accounts' => $accounts,
            'can_manage' => $request->user()->can('accounts.create'),
            'can_create' => $request->user()->can('accounts.create'),
            'can_update' => $request->user()->can('accounts.update') && $canSeeBalance
                && ! $accounts->contains(fn (array $account): bool => $account['opening_balance'] === null),
            'can_delete' => $request->user()->can('accounts.delete'),
        ]);
    }

    public function store(Request $request, FinanceScope $team): RedirectResponse
    {
        $team = $this->teamScope($request);

        $data = $this->validatedData($request);
        app(MoneyAmountPrecision::class)->assertAllowed($data['opening_balance'], $data['currency'] ?? null, 'opening_balance');
        DB::transaction(function () use ($request, $team, $data): void {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $guard->lockAndVerify($request->user(), (int) $team->id, 'account');
            $member = $team->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            abort_unless($member && $active && app(ScopedPermissionReadLock::class)->allows($request->user(), $team, 'accounts.create'), 403);
            $data['currency'] = app(TeamCurrencyGuard::class)->assertWritable($team, $data['currency'] ?? null);
            Account::query()->create([
                ...$data,
                'created_by_user_id' => $request->user()->id,
                'finance_scope_id' => $team->id,
                'project_id' => null,
            ]);
        });

        return back()->with('success', __('lang.account_created'));
    }

    public function update(Request $request, FinanceScope $team, Account $account): RedirectResponse
    {
        $account = $this->teamAccount($request, $account);
        $data = $this->validatedData($request);
        DB::transaction(function () use ($request, $team, $account, $data): void {
            $team = app(TeamCurrencyGuard::class)->lockTeam((int) $team->id);
            $guard = app(ImportAuthorizationSnapshotGuard::class);
            $grants = $guard->lockAndVerify($request->user(), (int) $team->id, 'account');
            $member = $team->members()->where('user_id', $request->user()->id)->where('status', 'active')->exists();
            $active = User::query()->whereKey($request->user()->id)->where('status', 'active')->exists();
            $permissions = app(ScopedPermissionReadLock::class);
            abort_unless($member && $active && $permissions->allows($request->user(), $team, 'accounts.update'), 403);
            $guard->lockMasters([(int) $account->id], [], $grants);
            $account = Account::query()->where('finance_scope_id', $team->id)->lockForUpdate()->findOrFail($account->id);
            if (! BigDecimal::of((string) $account->opening_balance)->isEqualTo((string) $data['opening_balance'])) {
                $allowed = app(CategoryScopeService::class)->includingArchived()
                    ->applyToTransactions(Transaction::query(), $request->user(), FinanceContext::team($team))->select('id');
                $hidden = Transaction::query()->where('finance_scope_id', $team->id)->where('account_id', $account->id)
                    ->whereNotIn('id', $allowed)->exists();
                abort_if($hidden || ! $permissions->allows($request->user(), $team, 'accounts.balance.view'), 403);
            }
            $data['currency'] = app(TeamCurrencyGuard::class)->assertWritable($team, $data['currency'] ?? $account->currency);
            $account->update($data);
        });

        return back()->with('success', __('lang.account_updated'));
    }

    public function destroy(
        Request $request,
        FinanceScope $team,
        Account $account,
        DeleteAccount $deleteAccount,
    ): RedirectResponse {
        $deleteAccount->handle($this->teamAccount($request, $account));

        return back()->with('success', __('lang.account_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedData(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_number' => ['nullable', 'string', 'max:255'],
            'opening_balance' => ['required', 'numeric', 'decimal:0,3'],
            'description' => ['nullable', 'string'],
            'type' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
