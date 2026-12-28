<?php

namespace App\Http\Controllers\Personal;

use App\Actions\Accounts\DeleteAccount;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Personal\Concerns\ResolvesPersonalFinanceScope;
use App\Models\Account;
use App\Models\FinanceScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PersonalAccountController extends Controller
{
    use ResolvesPersonalFinanceScope;

    public function index(Request $request): Response
    {
        return $this->personalReadSnapshot($request, fn (FinanceScope $scope): Response => $this->listing($scope));
    }

    private function listing(FinanceScope $scope): Response
    {
        $accounts = Account::query()
            ->forFinanceScope($scope)
            ->withCount(['transactions' => fn ($query) => $query->where('finance_scope_id', $scope->id)])
            ->orderBy('name')
            ->get()
            ->map(fn (Account $account): array => $this->serializeAccount($account));

        return Inertia::render('Personal/Accounts', [
            'scope' => ['id' => $scope->id, 'type' => $scope->type->value],
            'accounts' => $accounts,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $scope = $this->personalScope($request);

        Account::create([
            ...$this->validatedData($request),
            'created_by_user_id' => $request->user()->id,
            'finance_scope_id' => $scope->id,
            'project_id' => null,
        ]);

        return back()->with('success', __('lang.account_created'));
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $this->personalAccount($request, $account)->update($this->validatedData($request));

        return back()->with('success', __('lang.account_updated'));
    }

    public function destroy(Request $request, Account $account, DeleteAccount $deleteAccount): RedirectResponse
    {
        $deleteAccount->handle($this->personalAccount($request, $account));

        return back()->with('success', __('lang.account_deleted'));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAccount(Account $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'account_number' => $account->account_number,
            'opening_balance' => $account->opening_balance,
            'current_balance' => $account->balanceInOwnScope(),
            'transactions_count' => $account->transactions_count,
            'description' => $account->description,
            'type' => $account->type,
            'currency' => $account->currency,
            'is_active' => $account->is_active,
        ];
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
