<?php

namespace Tests\Unit\Scopes;

use App\Contracts\Scopes\ScopeCapabilityResolver;
use App\Enums\ScopeCapability;
use App\Models\FinanceScope;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScopeCapabilityResolverTest extends TestCase
{
    #[DataProvider('capabilityMatrix')]
    public function test_capability_matrix(string $type, ScopeCapability $capability, bool $expected): void
    {
        $scope = new FinanceScope(['type' => $type]);

        $this->assertSame($expected, app(ScopeCapabilityResolver::class)->supports($scope, $capability));
    }

    public function test_unknown_scope_type_fails_closed(): void
    {
        $scope = new FinanceScope;
        $scope->setRawAttributes(['type' => 'branch'], true);

        $this->assertFalse(app(ScopeCapabilityResolver::class)->supports($scope, ScopeCapability::HasMembers));

        $this->expectException(ValidationException::class);

        app(ScopeCapabilityResolver::class)->assertSupports($scope, ScopeCapability::HasMembers);
    }

    /**
     * @return iterable<string, array{string, ScopeCapability, bool}>
     */
    public static function capabilityMatrix(): iterable
    {
        yield 'personal has no rbac' => ['personal', ScopeCapability::UsesRbac, false];
        yield 'personal has no member contribution' => ['personal', ScopeCapability::MemberContribution, false];
        yield 'team uses rbac' => ['team', ScopeCapability::UsesRbac, true];
        yield 'team has members' => ['team', ScopeCapability::HasMembers, true];
        yield 'team supports contribution' => ['team', ScopeCapability::MemberContribution, true];
        yield 'team supports settlement' => ['team', ScopeCapability::TeamSettlement, true];
        yield 'team does not own child projects' => ['team', ScopeCapability::ChildProjects, false];
        yield 'organization supports child projects' => ['organization', ScopeCapability::ChildProjects, true];
        yield 'organization supports child rollup' => ['organization', ScopeCapability::ChildRollUp, true];
        yield 'organization supports category mapping' => ['organization', ScopeCapability::CategoryMapping, true];
        yield 'organization has no member contribution' => ['organization', ScopeCapability::MemberContribution, false];
        yield 'project uses rbac' => ['project', ScopeCapability::UsesRbac, true];
        yield 'project has members' => ['project', ScopeCapability::HasMembers, true];
        yield 'project has no rollup' => ['project', ScopeCapability::ChildRollUp, false];
    }
}
