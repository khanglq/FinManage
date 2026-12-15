<?php

namespace Tests\Feature\Architecture;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\TestCase;

class AuthorizationBoundaryTest extends TestCase
{
    public function test_spatie_authorization_details_stay_inside_permission_provider_adapter(): void
    {
        $allowedFiles = [
            realpath(app_path('Infrastructure/Auth/SpatiePermissionProvider.php')),
            realpath(app_path('Infrastructure/Auth/SpatiePermissionAssignments.php')),
            realpath(app_path('Infrastructure/Auth/ScopedPermissionReadLock.php')),
        ];
        $forbiddenTokens = [
            'PermissionRegistrar',
            'model_has_roles',
            'setPermissionsTeamId',
            'getPermissionsTeamId',
        ];
        $violations = [];

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $path = $file->getRealPath();

            if (in_array($path, $allowedFiles, true)) {
                continue;
            }

            $contents = file_get_contents($path);

            foreach ($forbiddenTokens as $token) {
                if (str_contains($contents, $token)) {
                    $violations[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $path).': '.$token;
                }
            }
        }

        $this->assertSame([], $violations);
    }

    public function test_scope_access_service_does_not_branch_on_concrete_scope_type(): void
    {
        $contents = file_get_contents(app_path('Services/Scopes/ScopeAccessService.php'));

        $this->assertStringNotContainsString('FinanceScopeType::', $contents);
        $this->assertStringNotContainsString('scopeType(', $contents);
    }
}
