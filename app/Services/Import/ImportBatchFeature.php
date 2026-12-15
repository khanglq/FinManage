<?php

namespace App\Services\Import;

use App\Models\Project;
use Illuminate\Support\Facades\Schema;

final class ImportBatchFeature
{
    public function enabled(?Project $project): bool
    {
        return true;
    }

    public function assertAvailable(?Project $project): void
    {
        abort_unless($this->enabled($project), 404);
        abort_unless(Schema::hasTable('transaction_import_batches'), 503, __('lang.import_service_not_ready'));
    }
}
