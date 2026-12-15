<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Accounts\DeleteAccount;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\FinanceScope;
use App\Queries\TransactionReportQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class OrganizationAccountController extends Controller
{
    public function __construct(private readonly AccountController $accounts) {}

    public function index(Request $request, FinanceScope $organization): Response
    {
        return $this->accounts->index($request);
    }

    public function store(Request $request, FinanceScope $organization): RedirectResponse
    {
        return $this->accounts->store($request);
    }

    public function show(Request $request, FinanceScope $organization, Account $account, TransactionReportQuery $query): Response
    {
        return $this->accounts->show($request, $account, $query);
    }

    public function update(Request $request, FinanceScope $organization, Account $account): RedirectResponse
    {
        return $this->accounts->update($request, $account);
    }

    public function destroy(Request $request, FinanceScope $organization, Account $account, DeleteAccount $deleteAccount): RedirectResponse
    {
        return $this->accounts->destroy($request, $account, $deleteAccount);
    }
}
