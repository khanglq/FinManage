<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\FinanceScopeInvitation;
use App\Models\FinanceScope;
use App\Models\Project;
use App\Models\User;
use App\Services\Invitations\InvitationPermissionPreview;
use App\Services\Invitations\InvitationManagementVersion;
use App\Services\Projects\ProjectInvitationService;
use App\Services\Projects\ProjectAccessService;
use App\Services\Projects\ProjectMemberAccessGuard;
use App\Services\Scopes\IdentityTransactionPolicy;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProjectInvitationController extends Controller
{
    public function __construct(private readonly ProjectInvitationService $projectInvitationService) {}

    public function show(Request $request, string $token): Response|\Symfony\Component\HttpFoundation\Response
    {
        try {
            $invitation = $this->projectInvitationService->resolve($token);
        } catch (AuthorizationException) {
            return Inertia::render('Auth/InvitationUnavailable')->toResponse($request)->setStatusCode(403);
        }
        $project = $this->projectInvitationService->projectForInvitation($invitation);
        $account = User::withTrashed()
            ->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])
            ->first();
        $accountUnavailable = $account && ($account->trashed() || $account->status !== 'active');
        if ($account && ! $accountUnavailable && (! $request->user() || (Str::lower(trim($request->user()->email)) === Str::lower(trim($invitation->email)) && ! $request->user()->email_verified_at))) {
            $request->session()->put('url.intended', route('project-invitations.show', $token, false));
        }

        return Inertia::render('Projects/Invitations/Accept', [
            'token' => $token,
            'invitation' => [
                'email' => $invitation->email,
                'project' => [
                    'id' => $project->id,
                    'name' => $project->name,
                ],
                'expires_at' => $invitation->expires_at?->toISOString(),
                'role' => $invitation->role?->display_name ?: $invitation->role?->name,
                'role_key' => $invitation->role?->name,
                'permission_preview' => app(InvitationPermissionPreview::class)->forInvitation($invitation),
                'scope_available' => app(ProjectMemberAccessGuard::class)->invitationAvailable($project, $invitation->financeScope),
                'account_unavailable' => (bool) $accountUnavailable,
                'account_mismatch' => $request->user() && Str::lower(trim($request->user()->email)) !== Str::lower(trim($invitation->email)),
                'requires_email_verification' => $request->user() && ! $request->user()->email_verified_at,
                'requires_registration' => ! $account,
                'can_respond' => $request->user()
                    && Str::lower($request->user()->email) === Str::lower($invitation->email),
            ],
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->projectInvitationService->accept($token, $request->user());
        $project = $this->projectInvitationService->projectForInvitation($invitation);

        return redirect()
            ->route('projects.show', $project)
            ->with('success', __('lang.project_invitation_accepted'));
    }

    public function register(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->projectInvitationService->resolve($token);

        if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->exists()) {
            throw ValidationException::withMessages([
                'email' => __('lang.project_invitation_account_exists'),
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        try {
            $member = DB::transaction(function () use ($data, $token, $invitation): User {
                $project = Project::query()->where('finance_scope_id', $invitation->finance_scope_id)->lockForUpdate()->firstOrFail();
                $scope = FinanceScope::query()->lockForUpdate()->findOrFail($project->finance_scope_id);
                app(ProjectMemberAccessGuard::class)->assertInvitationAvailable($project, $scope);
                $locked = FinanceScopeInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
                if ($locked->status !== 'pending' || ! Hash::check($token, $locked->token_hash) || $locked->expires_at->lessThanOrEqualTo(now())) {
                    throw new AuthorizationException(__('lang.invitation_invalid'));
                }

                $user = User::query()->create([
                    'name' => $data['name'],
                    'email' => Str::lower(trim($locked->email)),
                    'phone' => $data['phone'] ?? null,
                    'status' => 'active',
                    'password' => $data['password'],
                ]);

                app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
                $user->forceFill(['email_verified_at' => now()])->save();

                return $user;

            }, attempts: app(IdentityTransactionPolicy::class)->attempts());
        } catch (UniqueConstraintViolationException $exception) {
            if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->exists()) {
                throw ValidationException::withMessages(['email' => __('lang.project_invitation_account_exists')]);
            }
            throw $exception;
        }

        Auth::login($member);
        $request->session()->regenerate();

        return redirect()->route('project-invitations.show', $token);
    }

    public function decline(Request $request, string $token, ProjectAccessService $access): RedirectResponse
    {
        $this->projectInvitationService->decline($token, $request->user());

        return redirect()
            ->route($access->canOpenIndex($request->user()) ? 'projects.index' : 'personal.finance.dashboard')
            ->with('success', __('lang.project_invitation_declined'));
    }

    public function resend(Request $request, Project $project, FinanceScopeInvitation $invitation): RedirectResponse
    {
        abort_unless((int) $invitation->finance_scope_id === (int) $project->finance_scope_id, 404);
        abort_unless($invitation->status === 'pending', 422);
        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));
        $this->projectInvitationService->resend($invitation, $request->user());

        return back()->with('success', __('lang.project_invitation_resent'));
    }

    public function revoke(Request $request, Project $project, FinanceScopeInvitation $invitation): RedirectResponse
    {
        abort_unless((int) $invitation->finance_scope_id === (int) $project->finance_scope_id, 404);
        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));
        $this->projectInvitationService->revoke($invitation, $request->user());

        return back()->with('success', __('lang.project_invitation_revoked'));
    }
}
