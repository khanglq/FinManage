<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FinanceScopeType;
use App\Http\Controllers\Controller;
use App\Models\FinanceScopeInvitation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class InvitationInventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'accepted', 'declined', 'revoked', 'expired'])],
            'scope_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $now = now();
        $invitations = FinanceScopeInvitation::query()
            ->select(['id', 'finance_scope_id', 'email', 'status', 'expires_at', 'created_at'])
            ->with('financeScope:id,type,name,code')
            ->when($filters['scope_id'] ?? null, fn ($query, $scopeId) => $query->where('finance_scope_id', $scopeId))
            ->when($filters['status'] ?? null, function ($query, $status) use ($now): void {
                if ($status === 'expired') {
                    $query->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'pending')->where('expires_at', '<=', $now)));
                } elseif ($status === 'pending') {
                    $query->where('status', 'pending')->where('expires_at', '>', $now);
                } else {
                    $query->where('status', $status);
                }
            })
            ->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn (FinanceScopeInvitation $invitation): array => [
                'id' => $invitation->id, 'scope_id' => $invitation->finance_scope_id,
                'scope_type' => $invitation->financeScope?->type?->value,
                'scope_name' => $invitation->financeScope?->type === FinanceScopeType::Personal ? null : $invitation->financeScope?->name,
                'email' => $invitation->email,
                'status' => $invitation->status === 'pending' && $invitation->expires_at?->lessThanOrEqualTo($now) ? 'expired' : $invitation->status,
                'expires_at' => $invitation->expires_at?->toISOString(), 'created_at' => $invitation->created_at?->toISOString(),
            ]);

        return Inertia::render('Admin/Invitations', ['invitations' => $invitations, 'filters' => $filters]);
    }
}
