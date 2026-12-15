<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

final class AuditInventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'scope_id' => ['nullable', 'integer', 'min:1'], 'actor_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $events = DB::table('finance_scope_access_audits')
            ->select(['id', 'finance_scope_id', 'actor_user_id', 'target_user_id', 'role_id', 'invitation_id', 'action', 'created_at'])
            ->when($filters['scope_id'] ?? null, fn ($query, $id) => $query->where('finance_scope_id', $id))
            ->when($filters['actor_id'] ?? null, fn ($query, $id) => $query->where('actor_user_id', $id))
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->where('created_at', '>=', $date.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->where('created_at', '<', CarbonImmutable::parse($date)->addDay()->toDateString().' 00:00:00'))
            ->orderByDesc('id')->paginate(25)->withQueryString()
            ->through(fn ($event): array => [
                'id' => $event->id, 'scope_id' => $event->finance_scope_id, 'actor_id' => $event->actor_user_id,
                'target_user_id' => $event->target_user_id, 'role_id' => $event->role_id, 'invitation_id' => $event->invitation_id,
                'action' => $event->action, 'created_at' => CarbonImmutable::parse($event->created_at, config('app.timezone'))->toISOString(),
            ]);

        return Inertia::render('Admin/AuditLog', ['events' => $events, 'filters' => $filters]);
    }
}
