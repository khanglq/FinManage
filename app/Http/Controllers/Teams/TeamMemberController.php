<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScopeMember;
use App\Models\User;
use App\Services\Teams\TeamScopeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeamMemberController extends Controller
{
    public function __construct(private readonly TeamScopeService $teamScopeService) {}

    public function index(Request $request, FinanceScope $team): Response
    {
        return Inertia::render('Teams/Members', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'code' => $team->code,
                'owner_user_id' => $team->owner_user_id,
            ],
            'members' => FinanceScopeMember::query()
                ->where('finance_scope_id', $team->id)
                ->with('user:id,name,email,status')
                ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
                ->orderBy('joined_at')
                ->get()
                ->map(fn (FinanceScopeMember $membership): array => [
                    'id' => $membership->id,
                    'user_id' => $membership->user_id,
                    'name' => $membership->user?->name,
                    'email' => $membership->user?->email,
                    'user_status' => $membership->user?->status,
                    'status' => $membership->status,
                    'joined_at' => $membership->joined_at?->toISOString(),
                    'removed_at' => $membership->removed_at?->toISOString(),
                    'is_owner' => (int) $team->owner_user_id === (int) $membership->user_id,
                ])->values(),
            'invitations' => FinanceScopeInvitation::query()
                ->where('finance_scope_id', $team->id)
                ->latest()
                ->get()
                ->map(fn (FinanceScopeInvitation $invitation): array => [
                    'id' => $invitation->id,
                    'email' => $invitation->email,
                    'role_key' => $invitation->role_key,
                    'status' => $invitation->status,
                    'management_version' => $invitation->managementVersion(),
                    'expires_at' => $invitation->expires_at?->toISOString(),
                    'created_at' => $invitation->created_at?->toISOString(),
                ])->values(),
            'can_manage_invitations' => $request->user()->can('teams.invitations.manage'),
        ]);
    }

    public function destroy(Request $request, FinanceScope $team, User $member): RedirectResponse
    {
        abort_if((int) $team->owner_user_id === (int) $member->id, 422, __('lang.team_owner_cannot_remove'));

        $membershipExists = FinanceScopeMember::query()
            ->where('finance_scope_id', $team->id)
            ->where('user_id', $member->id)
            ->where('status', 'active')
            ->exists();

        abort_unless($membershipExists, 404);

        $this->teamScopeService->removeMember($team, $member, $request->user());

        return back()->with('success', __('lang.team_member_removed'));
    }
}
