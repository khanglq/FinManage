<?php

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Project;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\CategoryScopeService;
use Illuminate\Contracts\Console\Kernel;

$root = realpath(getcwd());
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$expected = realpath((string) getenv('DB_DATABASE'));
$workspace = realpath(dirname($root));
if (! $expected || ! $workspace || dirname($expected) !== $workspace
    || ! str_ends_with(str_replace(DIRECTORY_SEPARATOR, '/', $workspace), '/.local-work/w02/acceptance-full')
    || DB::connection()->getDriverName() !== 'sqlite' || realpath(DB::connection()->getDatabaseName()) !== $expected) {
    throw new RuntimeException('Expected the isolated browser clone.');
}
$tag = 'K02-'.bin2hex(random_bytes(4));
$result = DB::transaction(function () use ($tag) {
    $account = Account::create(['name' => $tag, 'created_by_user_id' => User::whereEmail('admin@example.test')->firstOrFail()->id,
        'opening_balance' => '1000000', 'currency' => 'VND']);
    $leaves = [];
    foreach (['X' => 100000, 'Y' => 400000] as $key => $amount) {
        $category = Category::create(['name' => $tag.$key, 'type' => 'expense']);
        $leaf = SubCategory::create(['category_id' => $category->id, 'name' => $tag.$key]);
        $leaves[] = ['type' => 'sub_category', 'id' => $leaf->id];
        Transaction::create(['created_by_user_id' => $account->created_by_user_id, 'account_id' => $account->id,
            'sub_category_id' => $leaf->id, 'name' => $tag.$key, 'status' => 'settled', 'type' => 'expense',
            'amount' => $amount, 'transaction_date' => $key === 'X' ? '2026-07-01' : '2026-07-31']);
    }
    $emails = [];
    foreach (['full', 'partial', 'no-balance'] as $profile) {
        $emails[$profile] = strtolower($tag).'-'.$profile.'@example.test';
        $user = User::factory()->create(['email' => $emails[$profile]]);
        $role = App\Models\Role::create(['name' => $tag.$profile, 'guard_name' => 'web']);
        $role->givePermissionTo(['accounts.view', 'reports.accounts.view', 'reports.export']);
        if ($profile !== 'no-balance') {
            $role->givePermissionTo('accounts.balance.view');
        }
        $user->assignRole($role);
        app(App\Services\Auth\RolePermissionService::class)->syncCategoryScope($role, $profile === 'partial' ? [$leaves[0]] : $leaves);
    }
    return ['name' => $tag, 'emails' => $emails];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
