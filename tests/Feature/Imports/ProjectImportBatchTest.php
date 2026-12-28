<?php

namespace Tests\Feature\Imports;

use App\Contracts\Auth\PermissionProvider;
use App\Models\Account;
use App\Models\Category;
use App\Models\FinanceScopeMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\RoleCategoryPermission;
use App\Models\SubCategory;
use App\Models\User;
use App\Modules\Cashbook\Application\RecordTransaction;
use App\Services\Import\CommitImport;
use App\Services\Import\PreviewImport;
use App\Services\Receipts\ReceiptStagingInventory;
use App\Services\Receipts\ReceiptStagingStore;
use App\Services\TransactionReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProjectImportBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_import_accepts_a_planned_transaction_with_only_due_date(): void
    {
        $f = $this->fixture();
        $csv = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n"
            .$f['account']->id.','.$f['leaf']->id.',upcoming_expense,'.$f['tag']." planned,10000,,2026-11-20,,\n";
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $csv, 'planned.csv');
        $this->assertSame('ready', $batch->status, json_encode($batch->errors));
        app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
        $transaction = \App\Models\Transaction::where('name', $f['tag'].' planned')->firstOrFail();
        $this->assertNull($transaction->transaction_date);
        $this->assertSame('2026-11-20', $transaction->due_date->toDateString());
    }

    public function test_import_automatically_anchors_dates_at_dst_transitions(): void
    {
        $f = $this->fixture();
        $f['project']->financeScope->forceFill(['business_timezone' => 'America/Havana'])->save();
        $csv = str_replace('2026-11-20', '2020-11-01', $this->csv($f, true));
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $csv, 'dst.csv');
        $this->assertSame('ready', $batch->status, json_encode($batch->errors));
        app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
        $transaction = \App\Models\Transaction::where('name', $f['tag'].' first')->firstOrFail();
        $this->assertDatabaseHas('scope_time_anchors', ['entity_type' => 'transaction', 'entity_id' => $transaction->id,
            'field_key' => 'transaction_date', 'source_kind' => 'auto_local', 'instant_utc' => '2020-11-01 04:00:00.000000']);

        $f['project']->financeScope->forceFill(['business_timezone' => 'America/Sao_Paulo'])->save();
        $csv = str_replace('2026-11-20,,,', '2026-11-20,2018-11-04,,', $this->csv($f, true));
        $dueBatch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $csv, 'due-dst.csv');
        $this->assertSame('ready', $dueBatch->status, json_encode($dueBatch->errors));
        app(CommitImport::class)->handle($f['actor'], $f['project'], $dueBatch->id, $dueBatch->file_digest);
        $this->assertDatabaseHas('scope_time_anchors', ['field_key' => 'due_date', 'source_kind' => 'auto_local',
            'instant_utc' => '2018-11-04 03:00:00.000000']);
    }

    public function test_expired_project_import_lookup_defers_status_write_while_parent_is_changing(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'valid.csv');
        DB::table('transaction_import_batches')->where('id', $batch->id)->update(['expires_at' => now()->subMinute()]);
        $parentId = (int) $f['project']->financeScope->parent_scope_id;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'project-import-expiry-fence', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        $lookup = app(\App\Services\Import\ImportBatchLookup::class);

        try {
            $lookup->handle($f['actor'], $f['project'], $batch->id);
            $this->fail('Expiring a batch must wait for the parent scope change.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('ready', $batch->fresh()->status);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => null]);
        $this->assertSame('expired', $lookup->handle($f['actor'], $f['project'], $batch->id)->status);
        $this->assertSame('expired', $batch->fresh()->status);
    }

    public function test_project_import_preview_becomes_stale_after_timezone_version_changes(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'valid.csv');
        DB::table('finance_scopes')->where('id', $f['project']->finance_scope_id)
            ->update(['business_timezone' => 'America/Los_Angeles', 'settings_version' => DB::raw('settings_version + 1')]);
        try {
            app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            $this->fail('An import preview must be refreshed after its scope timezone changes.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('batch', $exception->errors());
        }
        $this->assertSame('ready', $batch->fresh()->status);
        $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
    }

    public function test_project_import_preview_becomes_stale_after_parent_timezone_version_changes(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'valid.csv');
        DB::table('finance_scopes')->where('id', $f['project']->financeScope->parent_scope_id)
            ->update(['business_timezone' => 'America/Los_Angeles', 'settings_version' => DB::raw('settings_version + 1')]);
        try {
            app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            $this->fail('An import preview must be refreshed after its parent timezone changes.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('batch', $exception->errors());
        }
        $this->assertSame('ready', $batch->fresh()->status);
        $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
    }

    public function test_project_import_preview_commit_and_replay_respect_parent_scope_fence(): void
    {
        $f = $this->fixture();
        $preview = app(PreviewImport::class);
        $commit = app(CommitImport::class);
        $csv = $this->csv($f, true);
        $batch = $preview->handle($f['actor'], $f['project'], $csv, 'valid.csv');
        $parentId = (int) $f['project']->financeScope->parent_scope_id;
        $run = DB::table('migration_runs')->insertGetId(['run_key' => 'project-import-parent-fence', 'run_type' => 'timezone',
            'status' => 'applying', 'rule_version' => '1', 'scope_id' => $parentId, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);

        foreach ([
            fn () => $preview->handle($f['actor'], $f['project'], $csv, 'blocked.csv'),
            fn () => $commit->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest),
        ] as $write) {
            try {
                $write();
                $this->fail('Import must wait for a parent scope change.');
            } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        }
        $this->assertSame('ready', $batch->fresh()->status);
        $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);

        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => null]);
        $commit->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
        DB::table('finance_scopes')->where('id', $parentId)->update(['active_change_id' => $run]);
        try {
            $commit->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            $this->fail('Replaying an import must wait for a parent scope change.');
        } catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame('committed', $batch->fresh()->status);
    }

    public function test_staged_receipt_is_retained_and_bound_to_its_transaction_after_ttl(): void
    {
        $f = $this->fixture();
        config(['finmanage.receipt_stage_scope_ids' => []]);
        $inputDir = base_path('.local-work/b05-stage-tests/'.Str::uuid());
        mkdir($inputDir, 0777, true);
        $input = $inputDir.'/input.png';
        $stream = fopen($input, 'xb');
        fwrite($stream, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aB9sAAAAASUVORK5CYII='));
        fclose($stream);
        $upload = new UploadedFile($input, 'receipt.png', 'image/png', null, true);
        $transaction = app(RecordTransaction::class)->handleProject($f['actor'], $f['project'], [
            'account_id' => $f['account']->id, 'sub_category_id' => $f['leaf']->id,
            'type' => 'expense', 'name' => $f['tag'].' receipt', 'amount' => '10000',
            'transaction_date' => '2026-11-20', 'receipt' => $upload,
        ]);
        $object = DB::table('receipt_objects')->where('transaction_id', $transaction->id)->first();
        self::assertNotNull($object);
        self::assertSame(hash_file('sha256', $input), $object->file_digest);
        $orphan = app(ReceiptStagingStore::class)->stage($upload, $transaction->finance_scope_id, $transaction->id);
        $missingId = (string) Str::uuid();
        DB::table('receipt_objects')->insert([
            'id' => $missingId, 'finance_scope_id' => $transaction->finance_scope_id, 'transaction_id' => $transaction->id,
            'storage_path' => 'receipt-staging/objects/'.$missingId.'.bin', 'file_digest' => hash_file('sha256', $input),
            'file_size' => filesize($input), 'mime' => 'image/png', 'original_name' => 'missing.png',
            'expires_at' => now()->addHours(48), 'linked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Carbon::setTestNow(now()->addHours(49));
        try {
            $inventory = collect(app(ReceiptStagingInventory::class)->items())->keyBy('id');
            self::assertSame('linked', $inventory[$object->id]['state']);
            self::assertSame('expired', $inventory[$orphan['id']]['state']);
            self::assertSame('manifest_missing', $inventory[$missingId]['state']);
            self::assertFileExists(Storage::disk('local')->path($orphan['storage_path']));
            self::assertSame($object->storage_path, app(TransactionReceiptService::class)->store($transaction, $upload)->receipt_path);
            self::assertSame(1, DB::table('receipt_objects')->where('transaction_id', $transaction->id)->where('storage_path', $object->storage_path)->count());
            self::assertNotNull(app(TransactionReceiptService::class)->resolvePath($object->storage_path, $transaction));
            $other = $transaction->replicate();
            $other->id = $transaction->id + 99999;
            self::assertNull(app(TransactionReceiptService::class)->resolvePath($object->storage_path, $other));
        } finally {
            Carbon::setTestNow();
        }
        $stale = clone $transaction;
        $updated = app(TransactionReceiptService::class)->store($transaction, new UploadedFile($input, 'replacement.png', 'image/png', null, true));
        self::assertNotSame($object->storage_path, $updated->receipt_path);
        $inventory = collect(app(ReceiptStagingInventory::class)->items())->keyBy('id');
        self::assertSame('retained', $inventory[$object->id]['state']);
        try {
            app(TransactionReceiptService::class)->delete($stale);
            self::fail('A stale detach must not remove a newer receipt.');
        } catch (HttpException $exception) {
            self::assertSame(409, $exception->getStatusCode());
            self::assertSame($updated->receipt_path, $transaction->fresh()->receipt_path);
            self::assertNotNull(app(TransactionReceiptService::class)->resolvePath($updated->receipt_path, $updated));
        }
    }

    public function test_import_preview_rejects_currency_conflicting_with_scope(): void
    {
        $f = $this->fixture();
        DB::table('accounts')->where('id', $f['account']->id)->update(['currency' => 'USD']);
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'currency.csv');

        self::assertSame('invalid', $batch->status);
        try {
            app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            self::fail('A currency mismatch must not commit.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' second']);
        }
    }

    public function test_import_ready_preview_cannot_commit_if_currency_changes(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'stale-currency.csv');
        self::assertSame('ready', $batch->status);
        DB::table('finance_scopes')->where('id', $f['project']->finance_scope_id)
            ->update(['currency_code' => 'USD', 'settings_version' => DB::raw('settings_version + 1')]);
        try {
            app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            self::fail('A stale preview must not commit.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' second']);
        }
    }

    public function test_import_preview_rejects_unreconciled_scope(): void
    {
        $f = $this->fixture();
        DB::table('finance_scopes')->where('id', $f['project']->finance_scope_id)->update(['currency_code' => null]);
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'unknown-currency.csv');
        self::assertSame('invalid', $batch->status);
        $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
    }

    public function test_invalid_second_row_cannot_commit_or_partially_import(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, false), 'invalid.csv');

        self::assertSame('invalid', $batch->status);
        self::assertSame(3, $batch->errors[0]['line']);
        $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
        try {
            app(CommitImport::class)->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
            self::fail('An invalid batch must not commit.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
        }
    }

    public function test_two_rows_commit_once_and_can_be_replayed(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'valid.csv');
        self::assertSame('ready', $batch->status);
        $service = app(CommitImport::class);
        $first = $service->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);
        $replay = $service->handle($f['actor'], $f['project'], $batch->id, $batch->file_digest);

        self::assertSame('committed', $first->status);
        self::assertCount(2, $first->transaction_ids);
        self::assertSame($first->transaction_ids, $replay->transaction_ids);
        $rows = DB::table('transactions')->whereIn('id', $first->transaction_ids)->get();
        self::assertSame(2, $rows->count());
        self::assertEquals(30000, $rows->sum('amount'));
    }

    public function test_preview_rejects_direct_organization_classification(): void
    {
        $f = $this->fixture();
        $csv = "account_id,global_sub_category_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n"
            .$f['account']->id.',123,'.$f['leaf']->id.',expense,Invalid classification,10000,2026-11-20,,,';
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $csv, 'invalid-category.csv');

        self::assertSame('invalid', $batch->status);
        self::assertSame('global_sub_category_id', $batch->errors[0]['field']);
        $this->assertDatabaseMissing('transactions', ['name' => 'Invalid classification']);
    }

    public function test_category_grant_removed_after_preview_blocks_the_entire_batch(): void
    {
        $f = $this->fixture();
        $batch = app(PreviewImport::class)->handle($f['actor'], $f['project'], $this->csv($f, true), 'grant.csv');
        self::assertSame('ready', $batch->status);
        $f['grant']->update(['sub_category_id' => $f['otherLeaf']->id]);

        try {
            app(CommitImport::class)->handle($f['actor']->fresh(), $f['project'], $batch->id, $batch->file_digest);
            self::fail('A revoked category grant must block commit.');
        } catch (ValidationException) {
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' first']);
            $this->assertDatabaseMissing('transactions', ['name' => $f['tag'].' second']);
        }
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        config(['filesystems.disks.local.root' => base_path('.local-work/runs/phpunit/p02c-import/'
            .now()->setTimezone('Asia/Ho_Chi_Minh')->format('Ymd-His').'-test-'.Str::uuid().'/private')]);
        Storage::forgetDisk('local');
        foreach (['transactions.import', 'transactions.create'] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $tag = 'b05-'.Str::lower(Str::random(12));
        $actor = User::factory()->create(['status' => 'active']);
        $project = \Tests\Support\ProjectFixture::create(['created_by_user_id' => $actor->id, 'name' => $tag, 'code' => $tag]);
        $scope = $project->financeScope;
        $role = Role::create(['finance_scope_id' => $scope->id, 'project_id' => $project->id,
            'name' => $tag, 'slug' => $tag, 'guard_name' => 'web', 'is_system' => false]);
        $role->givePermissionTo(['transactions.import', 'transactions.create']);
        app(PermissionProvider::class)->assignRole($actor, $scope, $role->id);
        FinanceScopeMember::create(['finance_scope_id' => $scope->id, 'user_id' => $actor->id, 'status' => 'active']);
        $account = Account::create(['created_by_user_id' => $actor->id, 'project_id' => $project->id,
            'finance_scope_id' => $scope->id,
            'name' => $tag, 'currency' => 'VND', 'opening_balance' => '0', 'is_active' => true]);
        $category = Category::create(['project_id' => $project->id, 'finance_scope_id' => $scope->id, 'name' => $tag, 'type' => 'expense', 'is_active' => true]);
        $leaf = SubCategory::create(['project_id' => $project->id, 'category_id' => $category->id,
            'finance_scope_id' => $scope->id,
            'name' => $tag, 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $leaf->update(['path' => '/'.$leaf->id.'/']);
        $otherLeaf = SubCategory::create(['project_id' => $project->id, 'category_id' => $category->id,
            'finance_scope_id' => $scope->id,
            'name' => $tag.' other', 'depth' => 1, 'path' => '/pending/', 'is_active' => true]);
        $otherLeaf->update(['path' => '/'.$otherLeaf->id.'/']);
        $grant = RoleCategoryPermission::create(['role_id' => $role->id, 'sub_category_id' => $leaf->id]);
        config(['finmanage.project_writer_scope_ids' => [(string) $scope->id], 'finmanage.import_csv.max_data_rows' => 2]);

        return compact('tag', 'actor', 'project', 'account', 'leaf', 'otherLeaf', 'grant');
    }

    /** @param array<string, mixed> $f */
    private function csv(array $f, bool $valid): string
    {
        $header = "account_id,sub_category_id,type,name,amount,transaction_date,due_date,reference,description\n";
        $prefix = $f['account']->id.','.$f['leaf']->id.',expense,';
        $secondLeaf = $valid ? $f['leaf']->id : $f['otherLeaf']->id;

        return $header.$prefix.$f['tag']." first,10000,2026-11-20,,,\n".
            $f['account']->id.','.$secondLeaf.',expense,'.$f['tag']." second,20000,2026-11-20,,,\n";
    }
}
