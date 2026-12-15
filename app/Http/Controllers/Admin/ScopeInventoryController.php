<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ScopeInventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in(['personal', 'team', 'project', 'organization'])],
            'status' => ['nullable', Rule::in(['active', 'paused', 'completed', 'archived'])],
            'owner_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $scopes = FinanceScope::query()
            ->select(['id', 'type', 'name', 'code', 'status', 'owner_user_id', 'parent_scope_id', 'created_at'])
            ->when($filters['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['owner_id'] ?? null, fn ($query, $owner) => $query->where('owner_user_id', $owner))
            ->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (FinanceScope $scope): array => [
                'id' => $scope->id, 'type' => $scope->type->value,
                'name' => $scope->type === FinanceScopeType::Personal ? null : $scope->name,
                'code' => $scope->type === FinanceScopeType::Personal ? null : $scope->code,
                'status' => $scope->status, 'owner_id' => $scope->owner_user_id,
                'parent_id' => $scope->parent_scope_id, 'created_at' => $scope->created_at?->toISOString(),
            ]);

        return Inertia::render('Admin/Scopes', ['scopes' => $scopes, 'filters' => $filters]);
    }
}
