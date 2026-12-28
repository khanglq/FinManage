<?php

namespace Tests\Feature\Projects;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\SubCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Auth\RolePermissionService;
use App\Services\TransactionReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ProjectTransactionReceiptTest extends TestCase
{
    use RefreshDatabase;

    private ?string $receiptRunDirectory = null;

    public function test_project_receipt_download_uses_project_context_and_category_scope(): void
    {
        $fixture = $this->fixture();
        $receiptPath = $this->putReceiptFile();
        $transaction = $this->transaction($fixture, 'Allowed receipt transaction', $fixture['projectSub'], $receiptPath);

        $response = $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions/{$transaction->id}/receipt")
            ->assertOk();

        $this->assertSame(hash_file('sha256', $receiptPath), hash_file('sha256', $response->baseResponse->getFile()->getPathname()));
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $transaction->receipt_path]);
    }

    public function test_project_receipt_detach_retains_staged_object(): void
    {
        $fixture = $this->fixture();
        $receiptPath = $this->putReceiptFile();
        $transaction = $this->transaction($fixture, 'Receipt to detach', $fixture['projectSub'], $receiptPath);
        $oldPath = $transaction->receipt_path;

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/transactions/{$transaction->id}/receipt")
            ->assertRedirect();

        $transaction->refresh();
        $this->assertNull($transaction->receipt_path);
        $this->assertTrue(Storage::disk('local')->exists($oldPath));
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $oldPath]);
    }

    public function test_project_receipt_is_not_available_when_any_dimension_is_out_of_scope(): void
    {
        $fixture = $this->fixture();
        $receiptPath = $this->putReceiptFile();
        $transaction = $this->transaction($fixture, 'Blocked receipt transaction', $fixture['blockedProjectSub'], $receiptPath);

        $this->actingAs($fixture['user'])
            ->get("/projects/{$fixture['project']->code}/transactions/{$transaction->id}/receipt")
            ->assertNotFound();

        $this->actingAs($fixture['user'])
            ->delete("/projects/{$fixture['project']->code}/transactions/{$transaction->id}/receipt")
            ->assertNotFound();

    }

    public function test_voided_project_receipt_still_respects_category_scope(): void
    {
        $fixture = $this->fixture();
        $receiptPath = $this->putReceiptFile();
        $allowed = $this->transaction($fixture, 'Allowed voided receipt', $fixture['projectSub'], $receiptPath);
        $blocked = $this->transaction($fixture, 'Blocked voided receipt', $fixture['blockedProjectSub'], $receiptPath);
        $allowed->delete();
        $blocked->delete();

        $this->actingAs($fixture['user'])->get("/projects/{$fixture['project']->code}/transactions/{$allowed->id}/receipt")->assertOk();
        $this->get("/projects/{$fixture['project']->code}/transactions/{$blocked->id}/receipt")->assertNotFound();
    }

    public function test_project_receipt_upload_and_replace_retain_the_previous_file(): void
    {
        $fixture = $this->fixture();
        $fixture['role']->givePermissionTo('transactions.create');
        $firstInput = $this->putReceiptFile('first-receipt.png');
        $replacementInput = $this->putReceiptFile('replacement-receipt.png');

        $this->actingAs($fixture['user'])
            ->post("/projects/{$fixture['project']->code}/transactions", $this->payload($fixture, [
                'name' => 'Receipt upload transaction',
                'receipt' => new UploadedFile($firstInput, 'first-receipt.png', 'image/png', null, true),
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $transaction = Transaction::where('name', 'Receipt upload transaction')->firstOrFail();
        $firstPath = $transaction->receipt_path;
        $this->assertNotNull($firstPath);
        $this->assertTrue(Storage::disk('local')->exists($firstPath));
        $this->assertFileDoesNotExist(public_path($firstPath));

        $this->actingAs($fixture['user'])
            ->put("/projects/{$fixture['project']->code}/transactions/{$transaction->id}", $this->payload($fixture, [
                'name' => 'Receipt replaced transaction',
                'receipt' => new UploadedFile($replacementInput, 'replacement-receipt.png', 'image/png', null, true),
            ]))
            ->assertRedirect()->assertSessionHasNoErrors();

        $transaction->refresh();
        $this->assertNotSame($firstPath, $transaction->receipt_path);
        $this->assertTrue(Storage::disk('local')->exists($firstPath));
        $this->assertTrue(Storage::disk('local')->exists($transaction->receipt_path));
        $this->assertFileExists($firstInput);
        $this->assertFileExists($replacementInput);
        $this->assertDatabaseHas('receipt_objects', ['transaction_id' => $transaction->id, 'storage_path' => $firstPath]);
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        foreach (['transactions.view', 'transactions.create', 'transactions.update'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        config(['filesystems.disks.local.root' => $this->receiptRunDirectory().'/private']);
        app('filesystem')->forgetDisk('local');
        $tag = (string) Str::uuid();
        $owner = User::factory()->create();
        $user = User::factory()->create();
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $owner->id, 'name' => 'Project '.$tag, 'code' => 'b06-receipt-'.$tag]);
        $role = Role::create([
            'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id,
            'name' => 'project-receipt-viewer-'.$tag,
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo(['transactions.update', 'transactions.view']);
        $user->roles()->attach($role->id, [
            'project_id' => $project->id,
            'finance_scope_id' => $project->finance_scope_id,
        ]);
        FinanceScopeMember::create([
            'finance_scope_id' => $project->finance_scope_id,
            'user_id' => $user->id,
            'status' => 'active',
        ]);

        [, $commonSub] = $this->categoryTree('Common '.$tag);
        [, $projectSub] = $this->categoryTree('Project '.$tag, $project);
        [, $blockedProjectSub] = $this->categoryTree('Blocked Project '.$tag, $project);
        app(RolePermissionService::class)->syncCategoryScope($role, [
            ['type' => 'sub_category', 'id' => $commonSub->id],
            ['type' => 'sub_category', 'id' => $projectSub->id],
        ]);

        $projectAccount = Account::create(['created_by_user_id' => $user->id, 'project_id' => $project->id, 'finance_scope_id' => $project->finance_scope_id, 'name' => 'Project Wallet '.$tag]);

        return [
            'user' => $user,
            'role' => $role,
            'project' => $project,
            'projectAccount' => $projectAccount,
            'commonSub' => $commonSub,
            'projectSub' => $projectSub,
            'blockedProjectSub' => $blockedProjectSub,
        ];
    }

    private function payload(array $fixture, array $overrides = []): array
    {
        return [
            'account_id' => $fixture['projectAccount']->id,
            'sub_category_id' => $fixture['projectSub']->id,
            'type' => 'expense',
            'name' => 'Project receipt transaction',
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
            ...$overrides,
        ];
    }

    private function putReceiptFile(string $name = 'receipt.png'): string
    {
        $root = $this->receiptRunDirectory().'/input';
        if (! is_dir($root)) {
            mkdir($root, 0777, true);
        }
        $path = $root.'/'.$name;
        if (file_exists($path)) {
            throw new \RuntimeException('Receipt test input already exists.');
        }
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII='));

        return $path;
    }

    private function receiptRunDirectory(): string
    {
        return $this->receiptRunDirectory ??= base_path('.local-work/runs/phpunit/p01-quyen-project/'
            .now()->setTimezone('Asia/Ho_Chi_Minh')->format('Ymd-His').'-test-'.Str::uuid());
    }

    /**
     * @return array{Category, SubCategory}
     */
    private function categoryTree(string $name, ?Project $project = null): array
    {
        $category = Category::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $project?->finance_scope_id ?? app(\App\Services\Scopes\DefaultOrganizationScopeService::class)->id(),
            'name' => "{$name} Category",
            'type' => 'expense',
        ]);
        $subCategory = SubCategory::create([
            'project_id' => $project?->id,
            'finance_scope_id' => $category->finance_scope_id,
            'category_id' => $category->id,
            'name' => "{$name} Sub",
            'depth' => 1,
            'path' => '/pending/',
        ]);
        $subCategory->update(['path' => "/{$subCategory->id}/"]);

        return [$category, $subCategory];
    }

    private function transaction(array $fixture, string $name, SubCategory $projectSub, string $receiptPath): Transaction
    {
        $transaction = Transaction::create([
            'created_by_user_id' => $fixture['user']->id,
            'project_id' => $fixture['project']->id,
            'finance_scope_id' => $fixture['project']->finance_scope_id,
            'account_id' => $fixture['projectAccount']->id,
            'sub_category_id' => $projectSub->id,
            'project_sub_category_id' => $projectSub->id,
            'type' => TransactionType::Expense->value,
            'status' => 'settled',
            'name' => $name,
            'amount' => '100.000',
            'transaction_date' => '2026-07-10',
        ]);

        return app(TransactionReceiptService::class)->store($transaction,
            new UploadedFile($receiptPath, 'receipt.png', 'image/png', null, true));
    }
}
