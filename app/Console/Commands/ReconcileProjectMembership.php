<?php

namespace App\Console\Commands;

use App\Models\FinanceScope;
use App\Services\Projects\ProjectMembershipReconciliation;
use Illuminate\Console\Command;

class ReconcileProjectMembership extends Command
{
    protected $signature = 'finmanage:project-membership-reconcile {scope : Project scope ID} {--apply : No longer supported}';

    protected $description = 'Inspect Project membership and role assignment inconsistencies';

    public function handle(ProjectMembershipReconciliation $service): int
    {
        $scope = FinanceScope::query()->findOrFail($this->argument('scope'));
        $before = $service->inspect($scope);
        $this->line('Missing membership user IDs: '.implode(',', $before['missing']));
        $this->line('Inactive membership user IDs: '.implode(',', $before['inactive']));
        if ($this->option('apply')) {
            $this->error('Cannot create Project membership from a role assignment.');
            return self::FAILURE;
        }

        $remaining = $service->inspect($scope);

        return $remaining['missing'] === [] && $remaining['inactive'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
