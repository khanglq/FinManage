<?php

namespace Tests\Feature\Imports;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\Import\CommitImport;
use App\Services\Import\PreviewImport;
use App\Services\Scopes\DefaultOrganizationScopeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DefaultOrganizationImportBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_services_reject_missing_scope_without_creating_an_organization(): void
    {
        $actor = User::factory()->create(['status' => 'active']);
        $before = \App\Models\FinanceScope::query()->count();
        foreach ([
            fn () => app(\App\Services\Import\ImportScopeAccess::class)->authorize($actor, null),
            fn () => app(\App\Services\Import\ImportRowValidator::class)->validate($actor, null, []),
            fn () => app(\App\Services\Import\ImportRowValidator::class)->validate($actor, null, [], new \App\Models\FinanceScope(['type' => \App\Enums\FinanceScopeType::Personal])),
        ] as $call) {
            try {
                $call();
                $this->fail('An import without a scope must be rejected.');
            } catch (HttpException $exception) {
                $this->assertSame(404, $exception->getStatusCode());
                $this->assertSame($before, \App\Models\FinanceScope::query()->count());
            }
        }
    }

    public function test_scoped_member_imports_once_and_can_replay(): void
    {
        foreach (['transactions.import', 'transactions.create', 'dashboard.view'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        config(['filesystems.disks.local.root' => base_path('.local-work/b06-org-import-tests/'.Str::uuid())]);
        $tag = (string) Str::uuid();
        $actor = User::factory()->create(['status' => 'active', 'email' => $tag.'@b06.test']);
        $scope = app(DefaultOrganizationScopeService::class)->getOrCreate();
        $role = Role::create(['finance_scope_id' => $scope->id, 'name' => 'b06-import-'.$tag, 'slug' => 'b06-import-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.import', 'transactions.create']);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active', 'joined_at' => now()]);
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        $account = Account::create(['finance_scope_id' => $scope->id, 'created_by_user_id' => $actor->id, 'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['finance_scope_id' => $scope->id, 'name' => $tag, 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['finance_scope_id' => $scope->id, 'category_id' => $category->id, 'name' => $tag, 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $leaf->update(['path' => '/'.$leaf->id.'/']);
        RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        $csv = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n{$account->id},{$leaf->id},expense,{$tag},1000,2026-11-20,,,\n";
        $inputDir = base_path('.local-work/b06-org-import-input/'.$tag);
        mkdir($inputDir, 0777, true);
        $uploadPath = $inputDir.'/b06.csv';
        file_put_contents($uploadPath, $csv);
        $upload = new UploadedFile($uploadPath, 'b06.csv', 'text/csv', null, true);
        $httpBatch = $this->actingAs($actor)->postJson('/organizations/default-organization/transactions/import/preview', ['csvfile' => $upload])
            ->assertCreated()->assertJsonPath('status', 'ready');
        $httpId = $httpBatch->json('id');
        $httpDigest = $httpBatch->json('digest');
        $this->getJson('/organizations/default-organization/transactions/import/'.$httpId)->assertOk()->assertJsonPath('status', 'ready');
        $this->postJson('/organizations/default-organization/transactions/import/'.$httpId.'/commit', ['digest' => $httpDigest])
            ->assertOk()->assertJsonPath('status', 'committed');
        $this->assertFileExists($uploadPath);
        $outsider = User::factory()->create(['status' => 'active', 'email' => 'system-'.$tag.'@b06.test']);
        $systemRole = Role::create(['finance_scope_id' => 0, 'name' => 'b06-system-'.$tag, 'slug' => 'b06-system-'.$tag, 'guard_name' => 'web', 'is_system' => false]);
        $systemRole->givePermissionTo(['transactions.import', 'transactions.create']);
        app(PermissionProvider::class)->runInSystem(fn () => $outsider->assignRole($systemRole));
        $this->actingAs($outsider)->getJson('/organizations/default-organization/transactions/import/'.$httpId)->assertNotFound();
        $this->postJson('/transactions/import', [])->assertStatus(405);
        try {
            app(PreviewImport::class)->handle($outsider, null, $csv, 'b06.csv', $scope);
            $this->fail('System permissions must not grant Organization import access');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $batch = app(PreviewImport::class)->handle($actor, null, $csv, 'b06.csv', $scope);
        $this->assertSame('ready', $batch->status);
        $first = app(CommitImport::class)->handle($actor, null, $batch->id, $batch->file_digest, $scope);
        $replay = app(CommitImport::class)->handle($actor, null, $batch->id, $batch->file_digest, $scope);
        $this->assertSame('committed', $first->status);
        $this->assertCount(1, $first->transaction_ids);
        $this->assertSame($first->transaction_ids, $replay->transaction_ids);
        $this->assertDatabaseHas('transactions', ['name' => $tag, 'finance_scope_id' => $scope->id]);
        $secondTag = (string) Str::uuid();
        $pending = app(PreviewImport::class)->handle($actor, null, str_replace($tag, $secondTag, $csv), 'b06-revoked.csv', $scope);
        $this->assertSame('ready', $pending->status);
        DB::table('role_has_permissions')->where('role_id', $role->id)
            ->where('permission_id', DB::table('permissions')->where('name', 'transactions.import')->value('id'))
            ->update(['permission_id' => DB::table('permissions')->where('name', 'dashboard.view')->value('id')]);
        try {
            app(CommitImport::class)->handle($actor, null, $pending->id, $pending->file_digest, $scope);
            $this->fail('Revoked import permission must block the batch');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertDatabaseMissing('transactions', ['name' => $secondTag]);
        }
    }
}
