<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\User;
use App\Services\Invitations\InvitationPermissionPreview;
use App\Services\Organizations\OrganizationInvitationService;
use App\Services\Organizations\OrganizationMemberAccessGuard;
use App\Services\Scopes\IdentityTransactionPolicy;
use App\Services\Scopes\PersonalFinanceScopeService;
use App\Services\Scopes\WorkspaceEntryResolver;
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

class OrganizationInvitationController extends Controller
{
    public function __construct(private readonly OrganizationInvitationService $invitations) {}

    public function show(Request $request, string $token): Response|\Symfony\Component\HttpFoundation\Response
    {
        try {
            $invitation = $this->invitations->resolve($token);
        } catch (AuthorizationException) {
            return Inertia::render('Auth/InvitationUnavailable')->toResponse($request)->setStatusCode(403);
        }
        $account = User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->first();
        $unavailable = $account && ($account->trashed() || $account->status !== 'active');
        if ($account && ! $unavailable && (! $request->user() || (Str::lower(trim($request->user()->email)) === Str::lower(trim($invitation->email)) && ! $request->user()->email_verified_at))) {
            $request->session()->put('url.intended', route('organization-invitations.show', $token, false));
        }

        return Inertia::render('Organizations/Invitations/Accept', ['token' => $token, 'invitation' => [
            'email' => $invitation->email, 'organization' => ['id' => $invitation->financeScope->id, 'name' => $invitation->financeScope->name],
            'expires_at' => $invitation->expires_at?->toISOString(), 'role' => $invitation->role?->display_name ?: $invitation->role_key,
            'role_key' => $invitation->role?->name ?: $invitation->role_key, 'permission_preview' => app(InvitationPermissionPreview::class)->forInvitation($invitation),
            'scope_available' => $invitation->financeScope->status === 'active',
            'account_unavailable' => (bool) $unavailable,
            'account_mismatch' => $request->user() && Str::lower(trim($request->user()->email)) !== Str::lower(trim($invitation->email)),
            'requires_email_verification' => $request->user() && ! $request->user()->email_verified_at,
            'requires_registration' => ! $account,
            'can_respond' => (bool) ($request->user() && Str::lower($request->user()->email) === Str::lower($invitation->email)),
        ]]);
    }

    public function register(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitations->resolve($token);
        if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->exists()) {
            throw ValidationException::withMessages(['email' => __('lang.organization_invitation_account_exists')]);
        }
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:50'],
            'password' => ['required', 'string', 'min:8', 'confirmed']]);
        try {
            $member = DB::transaction(function () use ($data, $invitation, $token): User {
                $scope = FinanceScope::query()->lockForUpdate()->findOrFail($invitation->finance_scope_id);
                app(OrganizationMemberAccessGuard::class)->assertInvitationAvailable($scope);
                $locked = FinanceScopeInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
                if ($locked->status !== 'pending' || ! Hash::check($token, $locked->token_hash) || $locked->expires_at->lessThanOrEqualTo(now())) {
                    throw new AuthorizationException(__('lang.invitation_invalid'));
                }
                $user = User::query()->create(['name' => $data['name'], 'email' => Str::lower(trim($locked->email)),
                    'phone' => $data['phone'] ?? null, 'status' => 'active', 'password' => $data['password']]);
                app(PersonalFinanceScopeService::class)->getOrCreateForUser($user);
                $user->forceFill(['email_verified_at' => now()])->save();

                return $user;
            }, attempts: app(IdentityTransactionPolicy::class)->attempts());
        } catch (UniqueConstraintViolationException $exception) {
            if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [Str::lower(trim($invitation->email))])->exists()) {
                throw ValidationException::withMessages(['email' => __('lang.organization_invitation_account_exists')]);
            }
            throw $exception;
        }
        Auth::login($member);
        $request->session()->regenerate();

        return redirect()->route('organization-invitations.show', $token);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $invitation = $this->invitations->accept($token, $request->user());

        $entry = app(WorkspaceEntryResolver::class)->organization($request->user(), $invitation->financeScope);

        return redirect($entry ?? '/personal/finance')->with('success', __('lang.organization_invitation_accepted'));
    }

    public function decline(Request $request, string $token): RedirectResponse
    {
        $this->invitations->decline($token, $request->user());

        return redirect('/personal/finance')->with('success', __('lang.organization_invitation_declined'));
    }
}
