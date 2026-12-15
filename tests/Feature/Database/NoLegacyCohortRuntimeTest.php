<?php

namespace Tests\Feature\Database;

use App\Services\Import\ImportBatchFeature;
use App\Services\Receipts\ReceiptStagingFeature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class NoLegacyCohortRuntimeTest extends TestCase
{
    use RefreshDatabase;

    public function test_outdated_cohort_metadata_does_not_block_current_features_or_requests(): void
    {
        DB::statement('CREATE TABLE w01_cohort_state (id INTEGER PRIMARY KEY, writer TEXT, manifest TEXT)');
        DB::table('w01_cohort_state')->insert(['id' => 1, 'writer' => 'old', 'manifest' => '{}']);
        config(['finmanage.migration.cohort_writer' => null]);

        app(ImportBatchFeature::class)->assertAvailable(null);
        app(ReceiptStagingFeature::class)->assertAvailable();
        $this->postJson('/login', [])->assertUnprocessable();
    }

    public function test_unavailable_import_and_receipt_messages_follow_locale(): void
    {
        Schema::shouldReceive('hasTable')->andReturnFalse();
        foreach (['vi', 'en'] as $locale) {
            app()->setLocale($locale);
            foreach ([
                [app(ImportBatchFeature::class), 'lang.import_service_not_ready'],
                [app(ReceiptStagingFeature::class), 'lang.receipt_service_not_ready'],
            ] as [$service, $key]) {
                try {
                    $service instanceof ImportBatchFeature ? $service->assertAvailable(null) : $service->assertAvailable();
                    $this->fail('Unavailable service must reject the request.');
                } catch (HttpException $exception) {
                    $this->assertSame(503, $exception->getStatusCode());
                    $this->assertSame(__($key), $exception->getMessage());
                }
            }
        }
    }
}
