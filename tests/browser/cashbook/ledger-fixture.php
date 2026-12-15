<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use App\Services\Scopes\DefaultOrganizationScopeService;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamScopeService;
use Illuminate\Support\Facades\DB;

// Loaded by fixture.php only after it has checked the clone database and directory.
if ($argv[1] === 'ledger-state') {
    $account = Account::where('name', 'like', 'E07-% wallet')->findOrFail((int) $argv[2]);
    $rows = $account->transactions()->withTrashed()->orderBy('id')->get([
        'id', 'account_id', 'finance_scope_id', 'project_id', 'amount', 'status', 'currency_snapshot', 'deleted_at', 'receipt_original_name',
    ]);
    echo json_encode(['balance' => $account->balanceInOwnScope(), 'scope' => $account->finance_scope_id, 'rows' => $rows]);
    return;
}
$kind = $argv[2];
$actor = User::whereEmail('admin@example.test')->firstOrFail();
$tag = 'E07-'.bin2hex(random_bytes(5));
$result = DB::transaction(function () use ($kind, $actor, $tag) {
    $scope = match ($kind) {
        'personal' => app(PersonalFinanceScopeService::class)->getOrCreateForUser($actor),
        'organization' => app(DefaultOrganizationScopeService::class)->getOrCreate(),
        'team' => app(TeamScopeService::class)->createTeam($actor, ['name' => $tag.' team']),
    };
    $expectedType = $scope->type->value;
    if ($expectedType !== $kind) throw new RuntimeException('Unexpected ledger type: '.$expectedType);
    if ($kind === 'organization') {
        $options = app(CategoryScopeService::class)->allowedSubCategories($actor, 'expense');
        $leaf = SubCategory::forFinanceScope($scope)->whereIn('id', $options->pluck('id'))->where('is_active', true)->firstOrFail();
    } else {
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $tag.' expenses', 'type' => 'expense']);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $tag.' supplies']);
    }
    $wallet = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id, 'currency' => 'VND',
        'opening_balance' => '1000000', 'name' => $tag.' wallet', 'is_active' => true]);
    $path = match ($kind) {
        'personal' => '/personal/finance/transactions',
        'organization' => '/transactions',
        'team' => '/teams/'.$scope->code.'/transactions',
    };
    $otherTeamCode = $kind === 'team'
        ? app(TeamScopeService::class)->createTeam($actor, ['name' => $tag.' other team'])->code : null;
    return ['otherTeamCode' => $otherTeamCode, 'scope' => $scope->id, 'type' => $expectedType, 'code' => $scope->code, 'tag' => $tag, 'account' => $wallet->id,
        'accountName' => $wallet->name, 'leafName' => $leaf->name, 'path' => $path, 'email' => $actor->email];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
