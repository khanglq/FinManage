<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Identity\EmailVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class EmailVerificationController extends Controller
{
    public function notice(Request $request): Response|RedirectResponse
    {
        if ($request->user()->email_verified_at) {
            return redirect()->intended('/personal/finance');
        }

        return Inertia::render('Auth/VerifyEmail', ['email' => $request->user()->email, 'token' => null]);
    }

    public function send(Request $request, EmailVerificationService $service): RedirectResponse
    {
        $service->issue($request->user());

        return back()->with('success', __('lang.verification_requested'));
    }

    public function show(Request $request, string $token, EmailVerificationService $service): Response
    {
        $challenge = $service->challenge($request->user(), $token);
        abort_unless($challenge, 403);

        return Inertia::render('Auth/VerifyEmail', ['email' => $challenge->email, 'token' => $token]);
    }

    public function confirm(Request $request, string $token, EmailVerificationService $service): RedirectResponse
    {
        $service->confirm($request->user(), $token);

        return redirect()->intended('/personal/finance')->with('success', __('lang.email_verified'));
    }
}
