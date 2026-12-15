<?php

namespace App\Console\Commands;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use App\Models\FinanceScopeMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Scopes\OrganizationScopeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EnableOrganizationOwnerFinance extends Command
{
    protected $signature = 'finmanage:organization-owner-finance {scope : Organization scope ID} {--apply : Grant missing owner permissions}';

    protected $description = 'Inspect or enable transaction and roll-up permissions for the sole active Organization owner';

    public function handle(): int
    {
        return DB::transaction(function (): int {
            $scope = FinanceScope::query()->lockForUpdate()->findOrFail($this->argument('scope'));
            if ($scope->type !== FinanceScopeType::Organization || $scope->status !== 'active' || ! $scope->owner_user_id) {
                $this->error('Expected an active Organization with a recorded owner.');
                return self::FAILURE;
            }
            $owner = User::query()->whereKey($scope->owner_user_id)->where('status', 'active')->first();
            $role = Role::query()->where('finance_scope_id', $scope->id)->where('name', 'organization-owner')
                ->where('slug', "organization-{$scope->id}-owner")->lockForUpdate()->first();
            $member = $owner && FinanceScopeMember::query()->where('finance_scope_id', $scope->id)
                ->where('user_id', $owner->id)->where('status', 'active')->exists();
            if (! $owner || ! $role || ! $member) {
                $this->error('Owner, active membership or canonical owner role is missing.');
                return self::FAILURE;
            }

            $assignees = app(\App\Infrastructure\Auth\SpatiePermissionAssignments::class)->roleAssignees($scope, $role, $owner);
            if ($assignees !== [(int) $owner->id]) {
                $this->error('Owner role is missing its owner or is assigned to additional users.');
                return self::FAILURE;
            }

            $required = OrganizationScopeService::OWNER_PERMISSIONS;
            $missing = array_values(array_diff($required, $role->permissions()->pluck('name')->all()));
            $this->line('Missing permissions: '.implode(',', $missing));
            if ($missing !== [] && $this->option('apply')) {
                $role->givePermissionTo($missing);
                $missing = [];
            }

            return $missing === [] ? self::SUCCESS : self::FAILURE;
        });
    }
}
