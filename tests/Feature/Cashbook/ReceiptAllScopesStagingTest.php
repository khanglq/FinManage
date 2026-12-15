<?php

namespace Tests\Feature\Cashbook;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Receipts\ReceiptStagingFeature;
use App\Services\Receipts\ReceiptStagingStore;
use App\Services\TransactionReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReceiptAllScopesStagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_and_team_always_use_staged_receipts(): void
    {
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $root = base_path('.local-work/w02/acceptance-full/b06-all-scope-receipt-'.$tag);
        mkdir($root, 0777, true);
        $input = $root.'/source.png';
        file_put_contents($input, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII='));
        config(['filesystems.disks.local.root' => $root.'/private', 'finmanage.receipt_stage_scope_ids' => [],
            'finmanage.import_csv.preview_ttl_hours' => 24, 'finmanage.import_csv.staging_retention_hours' => 48]);
        app('filesystem')->forgetDisk('local');
        Carbon::setTestNow('2026-12-01 00:00:00');
        try {
            foreach (['personal', 'team'] as $type) {
                $scope = FinanceScope::create(['type' => $type, 'owner_user_id' => $actor->id, 'created_by_user_id' => $actor->id,
                    'name' => 'B06 receipt '.$type.' '.$tag, 'code' => 'b06-r-'.$type.'-'.$tag, 'status' => 'active']);
                $this->assertTrue(app(ReceiptStagingFeature::class)->enabled($scope->id), $type.' must always enable receipt staging');
                $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id,
                    'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
                $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $tag, 'type' => 'expense', 'is_active' => true]);
                $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $tag,
                    'depth' => 1, 'path' => '/'.$tag.'/', 'is_active' => true]);
                $entry = Transaction::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id,
                    'account_id' => $account->id, 'sub_category_id' => $leaf->id, 'global_sub_category_id' => $leaf->id,
                    'type' => 'expense', 'status' => 'settled', 'name' => $tag, 'amount' => '1000', 'transaction_date' => '2026-11-20']);
                $receipt = new UploadedFile($input, $type.'.png', 'image/png', null, true);
                $entry = app(TransactionReceiptService::class)->store($entry, $receipt);
                $this->assertStringStartsWith('receipt-staging/objects/', $entry->receipt_path);
                $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $entry->id, 'finance_scope_id' => $scope->id,
                    'storage_path' => $entry->receipt_path, 'file_digest' => hash_file('sha256', $input)]);
                $this->assertFileExists(Storage::disk('local')->path($entry->receipt_path));
                $this->assertSame(hash_file('sha256', $input), hash_file('sha256', app(TransactionReceiptService::class)->resolvePath($entry->receipt_path, $entry)));
                $foreign = clone $entry;
                $foreign->id = $entry->id + 100000000;
                $this->assertNull(app(TransactionReceiptService::class)->resolvePath($entry->receipt_path, $foreign));
                $this->assertNull(app(TransactionReceiptService::class)->resolvePath('receipts/expense/legacy.png', $entry));
                $object = DB::table('receipt_objects')->where('transaction_id', $entry->id)->first();
                $this->assertSame('2026-12-03 00:00:00', $object->expires_at);
                Carbon::setTestNow('2026-12-03 00:00:00');
                $this->assertSame('linked', app(ReceiptStagingStore::class)->describe($object->id, true)['state']);
                $this->assertFileExists(Storage::disk('local')->path($entry->receipt_path));
                Carbon::setTestNow('2026-12-01 00:00:00');
                if ($type === 'team') {
                    foreach (['teams.view', 'transactions.create', 'transactions.view'] as $permission) {
                        Permission::findOrCreate($permission, 'web');
                    }
                    FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
                    $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'b06-r-'.$tag,
                        'slug' => 'b06-r-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
                    $role->givePermissionTo(['teams.view', 'transactions.create', 'transactions.view']);
                    app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
                    RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
                }
                $url = $type === 'personal' ? '/personal/finance/transactions' : '/teams/'.$scope->code.'/transactions';
                $name = 'B06 HTTP receipt '.$type.' '.$tag;
                $this->actingAs($actor)->post($url, ['account_id' => $account->id, 'sub_category_id' => $leaf->id,
                    'type' => 'expense', 'name' => $name, 'amount' => '1000', 'transaction_date' => '2026-11-20',
                    'receipt' => new UploadedFile($input, 'via-http.png', 'image/png', null, true)])
                    ->assertRedirect()->assertSessionHasNoErrors();
                $viaHttp = Transaction::query()->where('finance_scope_id', $scope->id)->where('name', $name)->firstOrFail();
                $this->assertStringStartsWith('receipt-staging/objects/', $viaHttp->receipt_path);
                $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $viaHttp->id, 'storage_path' => $viaHttp->receipt_path]);
                $this->get($url.'/'.$viaHttp->id.'/receipt')->assertOk();
                $this->assertSame(hash_file('sha256', $input), hash_file('sha256', app(TransactionReceiptService::class)->resolvePath($viaHttp->receipt_path, $viaHttp)));
                $outsider = User::factory()->create(['status' => 'active', 'email' => Str::uuid().'@b06.test']);
                $response = $this->actingAs($outsider)->get($url.'/'.$viaHttp->id.'/receipt');
                $this->assertContains($response->status(), [403, 404]);
            }
            $this->assertFileExists($input);
        } finally {
            Carbon::setTestNow();
        }
    }
}
