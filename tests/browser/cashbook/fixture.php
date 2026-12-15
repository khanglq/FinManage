<?php

use App\Models\Account;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = realpath(getcwd());
require $root.'/vendor/autoload.php';
(require $root.'/bootstrap/app.php')->make(Kernel::class)->bootstrap();
$expected = realpath((string) getenv('DB_DATABASE'));
if (! $expected || dirname($expected) !== dirname($root)
    || ! str_ends_with(str_replace('\\', '/', dirname($root)), '/.local-work/w02/acceptance-full')
    || DB::connection()->getDriverName() !== 'sqlite' || realpath(DB::connection()->getDatabaseName()) !== $expected) {
    throw new RuntimeException('Expected the isolated SQLite browser clone.');
}
if (in_array($argv[1], ['ledger-seed', 'ledger-state'], true)) {
    require __DIR__.'/ledger-fixture.php';
    return;
}
$fixtures = json_decode(file_get_contents(storage_path('app/project-finance-e2e-fixture.json')), true, flags: JSON_THROW_ON_ERROR);
$project = Project::findOrFail($fixtures['projects']['factoryA']['id']);
$actor = User::whereEmail('project.manager@example.test')->firstOrFail();
$leaf = $fixtures['categories']['projectMaterials']['id'];
$common = ['created_by_user_id' => $actor->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id];
$mode = $argv[1];
if ($mode === 'seed') {
    $tag = 'W03-close-'.bin2hex(random_bytes(4));
    $new = fn ($label, $opening, $currency) => Account::create([...$common, 'name' => "$tag $label", 'opening_balance' => $opening, 'currency' => $currency, 'is_active' => true]);
    $cash = $new('cash', '1000000', 'VND');
    $usd = $new('USD', '0', 'USD');
    $payment = $new('payment', '1000000', 'VND');
    $bill = Transaction::create([...$common, 'account_id' => $payment->id, 'sub_category_id' => $leaf, 'project_sub_category_id' => $leaf,
        'type' => 'upcoming_expense', 'status' => 'upcoming', 'name' => "$tag internet", 'amount' => '300000', 'transaction_date' => today(), 'due_date' => today()]);
    $extra = [];
    if (($argv[2] ?? null) === 'receipt') {
        $parent = \App\Models\SubCategory::findOrFail($leaf);
        DB::transaction(function () use ($parent, $tag, &$extra) {
            for ($i = 1; $i <= 24; $i++) {
                $label = $tag.' line '.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
                $node = \App\Models\SubCategory::create(['project_id' => $parent->project_id, 'finance_scope_id' => $parent->finance_scope_id,
                    'category_id' => $parent->category_id, 'parent_id' => $parent->id, 'name' => $label, 'depth' => $parent->depth + 1, 'path' => '/pending/']);
                $node->update(['path' => rtrim($parent->path, '/').'/'.$node->id.'/']);
            }
            $extra = ['lastLeaf' => $node->id, 'lastLabel' => $label];
        });
        $other = Transaction::findOrFail($fixtures['transactions']['factoryB']['id'])->replicate(['schedule_paid_account_id', 'receipt_path']);
        $other->name = $tag.' expense';
        $other->amount = '731';
        $other->save();
        $extra['otherProject'] = $fixtures['projects']['factoryB']['code'];
        $extra['otherId'] = $other->id;
    }
    echo json_encode([...$extra, 'tag' => $tag, 'project' => $project->code, 'leaf' => $leaf, 'cash' => $cash->id, 'usd' => $usd->id, 'payment' => $payment->id, 'bill' => $bill->id]);
    return;
}
if ($mode === 'other') {
    $entry = Transaction::where('project_id', $fixtures['projects']['factoryB']['id'])->where('name', 'like', 'W03-close-% expense')->findOrFail((int) $argv[2]);
    echo json_encode([$entry->amount, $entry->receipt_path, $entry->deleted_at]);
    return;
}
$account = Account::forProject($project)->where('name', 'like', 'W03-close-%')->findOrFail((int) $argv[2]);
if ($mode === 'state') {
    $rows = $account->transactions()->withTrashed()->orderBy('id')->get(['id', 'amount', 'project_sub_category_id', 'currency_snapshot', 'status', 'deleted_at', 'receipt_original_name', 'schedule_paid_account_id']);
    echo json_encode(['balance' => $account->balanceInOwnScope(), 'currency' => $account->currency, 'rows' => $rows]);
    return;
}
// A second PHP process is synchronized on pipes by the browser test. The holder keeps its SQL transaction open.
$record = function () use ($common, $account, $leaf) {
    Transaction::recordForCurrency('USD', [...$common, 'account_id' => $account->id, 'sub_category_id' => $leaf,
        'project_sub_category_id' => $leaf, 'type' => 'expense', 'status' => 'settled', 'amount' => '0.25', 'name' => $account->name.' first', 'transaction_date' => today()]);
};
if ($mode === 'pay-worker') {
    echo "ready\n"; fflush(STDOUT); if (trim((string) fgets(STDIN)) !== 'go') exit(2);
    $bill = Transaction::where('account_id', $account->id)->where('name', 'like', 'W03-close-% internet')->firstOrFail();
    $row = app(\App\Actions\Transactions\SettleScheduledTransaction::class)->handle($bill, Account::forProject($project), $account->id);
    echo $row->schedule_paid_account_id;
    return;
}
if (! in_array($mode, ['holder', 'contender'], true) || ! in_array($argv[3], ['currency', 'post'], true)) exit(2);
$action = $argv[3] === 'currency' ? fn () => $account->update(['currency' => 'VND']) : $record;
if ($mode === 'holder') {
    DB::transaction(function () use ($action) {
        $action();
        echo "locked\n"; fflush(STDOUT);
        if (trim((string) fgets(STDIN)) !== 'commit') throw new RuntimeException('Expected barrier release.');
    });
    echo 'committed';
} else {
    echo "starting\n"; fflush(STDOUT);
    try {
        $action(); echo 'committed';
    } catch (\Illuminate\Validation\ValidationException $error) {
        echo json_encode(array_keys($error->errors()));
    }
}
