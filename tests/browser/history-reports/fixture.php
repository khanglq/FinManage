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
$isProject = $argv[1] === 'project';
$email = $isProject ? 'project.manager@example.test' : 'admin@example.test';
$user = User::whereEmail($email)->firstOrFail();
$fixture = json_decode(file_get_contents(storage_path('app/project-finance-e2e-fixture.json')), true, flags: JSON_THROW_ON_ERROR);
$project = $isProject ? Project::findOrFail($fixture['projects']['factoryA']['id']) : null;
$parentId = $isProject ? $fixture['categories']['projectMaterials']['id'] : app(CategoryScopeService::class)->allowedSubCategories($user, 'expense')->first()['id'];
$parent = SubCategory::findOrFail($parentId);
$name = 'W03 history '.bin2hex(random_bytes(4));
$result = DB::transaction(function () use ($parent, $project, $name, $user, $email) {
    $leaf = SubCategory::create(['project_id' => $project?->id, 'finance_scope_id' => $parent->finance_scope_id, 'category_id' => $parent->category_id,
        'name' => $name, 'parent_id' => $parent->id, 'depth' => $parent->depth + 1, 'path' => '/pending/']);
    $leaf->update(['path' => rtrim($parent->path, '/').'/'.$leaf->id.'/']);
    $common = ['sub_category_id' => $leaf->id, 'created_by_user_id' => $user->id, 'project_id' => $project?->id,
        'finance_scope_id' => $parent->finance_scope_id, 'global_sub_category_id' => $project ? null : $leaf->id, 'project_sub_category_id' => $project ? $leaf->id : null];
    $budget = Budget::create([...$common, 'currency_snapshot' => 'USD', 'amount' => '100', 'period_start' => '2026-07-01']);
    $account = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project?->id, 'finance_scope_id' => $parent->finance_scope_id, 'name' => $name.' wallet', 'currency' => 'USD', 'opening_balance' => '20']);
    foreach ([['visible', '2026-07-01'], ['outside', '2026-08-01']] as [$suffix,$date]) {
        Transaction::create([...$common, 'account_id' => $account->id, 'type' => 'expense', 'status' => 'settled', 'name' => $name.' '.$suffix, 'amount' => '4.25', 'transaction_date' => $date]);
    }
    $legacyAccount = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $parent->finance_scope_id,
        'project_id' => $project?->id, 'name' => $name.' legacy account', 'currency' => 'USD', 'opening_balance' => '0']);
    $legacy = Transaction::create([...$common, 'account_id' => $legacyAccount->id, 'type' => 'expense', 'status' => 'settled',
        'name' => $name.' unreconciled', 'amount' => '88', 'transaction_date' => '2026-09-01']);
    Transaction::whereKey($legacy->id)->update(['currency_snapshot' => null]);
    if (! $project) {
        $privateCategory = Category::create(['name' => $name.' other category', 'type' => 'expense']);
        $hiddenLeaf = SubCategory::create(['name' => $name.' private', 'category_id' => $privateCategory->id]);
        $partial = Account::create(['created_by_user_id' => $user->id, 'finance_scope_id' => $parent->finance_scope_id,
            'name' => $name.' partial account', 'currency' => 'USD', 'opening_balance' => '55555']);
        foreach ([$leaf, $hiddenLeaf] as $dimension) {
            Transaction::create([...$common, 'account_id' => $partial->id, 'sub_category_id' => $dimension->id,
                'global_sub_category_id' => $dimension->id, 'type' => 'expense', 'status' => 'settled',
                'name' => $name.' partial', 'amount' => '5', 'transaction_date' => '2027-01-01']);
        }
    }
    $leaf->delete();

    return ['leaf' => $leaf->id, 'budget' => $budget->id, 'name' => $name, 'email' => $email, 'project' => $project?->code];
});
echo json_encode($result, JSON_THROW_ON_ERROR);
