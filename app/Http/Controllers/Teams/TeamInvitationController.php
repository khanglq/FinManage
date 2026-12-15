<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\User;
use App\Services\Invitations\InvitationPermissionPreview;
use App\Services\Invitations\InvitationManagementVersion;
use App\Services\Scopes\IdentityTransactionPolicy;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Teams\TeamInvitationService;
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

class TeamInvitationController extends Controller
{
    public function __construct(private readonly TeamInvitationService $teamInvitationService) {}

    public function show(Request $request, string $token): Response|\Symfony\Component\HttpFoundation\Response
    {
        try {
            $invitation = $this->teamInvitationService->resolve($token);
        } catch (AuthorizationException) {
            return Inertia::render('Auth/InvitationUnavailable')->toResponse($request)->setStatusCode(403);
        }
        $account = User::withTrashed()
            ->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])
            ->first();
        $accountUnavailable = $account && ($account->trashed() || $account->status !== 'active');
        if ($account && ! $accountUnavailable && (! $request->user() || (Str::lower(trim($request->user()->email)) === Str::lower(trim($invitation->email)) && ! $request->user()->email_verified_at))) {
            $request->session()->put('url.intended', route('team-invitations.show', $token, false));
        }

        return Inertia::render('Teams/Invitations/Accept', [
            'token' => $token,
            'invitation' => [
                'email' => $invitation->email,
                'team' => [
                    'id' => $invitation->financeScope->id,
                    'name' => $invitation->financeScope->name,
                ],
                'expires_at' => $invitation->expires_at?->toISOString(),
                'role' => $invitation->role?->display_name ?: $invitation->role_key,
                'role_key' => $invitation->role?->name ?: $invitation->role_key,
                'permission_preview' => app(InvitationPermissionPreview::class)->forInvitation($invitation),
                'account_unavailable' => (bool) $accountUnavailable,
                'account_mismatch' => $request->user() && Str::lower(trim($request->user()->email)) !== Str::lower(trim($invitation->email)),
                'requires_email_verification' => $request->user() && ! $request->user()->email_verified_at,
                'requires_registration' => ! $account,
                'can_respond' => $request->user()
                    && Str::lower($request->user()->email) === Str::lower($invitation->email),
            ],
        ]);
    }

    public function store(Request $request, FinanceScope $team): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role_key' => ['nullable', 'in:team-admin,team-treasurer,team-member'],
        ]);

        $this->teamInvitationService->invite(
            $team,
            $data['email'],
            $request->user(),
            $data['role_key'] ?? 'team-member',
        );

        return back()->with('success', __('lang.team_invitation_sent'));
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->teamInvitationService->accept($token, $request->user());

        return redirect()
            ->route('teams.show', $invitation->financeScope->code)
            ->with('success', __('lang.team_invitation_accepted'));
    }

    public function register(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->teamInvitationService->resolve($token);

        if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->exists()) {
            throw ValidationException::withMessages([
                'email' => __('lang.team_invitation_account_exists'),
            ]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        try {
            $member = DB::transaction(function () use ($data, $invitation, $token): User {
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
                throw ValidationException::withMessages(['email' => __('lang.team_invitation_account_exists')]);
            }
            throw $exception;
        }

        Auth::login($member);
        $request->session()->regenerate();

        return redirect()->route('team-invitations.show', $token);
    }

    public function decline(Request $request, string $token): RedirectResponse
    {
        $this->teamInvitationService->decline($token, $request->user());

        return redirect()
            ->route('teams.index')
            ->with('success', __('lang.team_invitation_declined'));
    }

    public function revoke(
        Request $request,
        FinanceScope $team,
        FinanceScopeInvitation $invitation,
    ): RedirectResponse {
        abort_unless((int) $invitation->finance_scope_id === (int) $team->id, 404);

        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));

        $this->teamInvitationService->revoke($invitation, $request->user());

        return back()->with('success', __('lang.team_invitation_revoked'));
    }

    public function resend(
        Request $request,
        FinanceScope $team,
        FinanceScopeInvitation $invitation,
    ): RedirectResponse {
        abort_unless((int) $invitation->finance_scope_id === (int) $team->id, 404);
        abort_unless($invitation->status === 'pending', 422);

        app(InvitationManagementVersion::class)->assertCurrent($invitation, $request->input('version'));

        $this->teamInvitationService->resend($invitation, $request->user());

        return back()->with('success', __('lang.team_invitation_resent'));
    }
}
