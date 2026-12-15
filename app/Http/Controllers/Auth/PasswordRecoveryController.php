<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Identity\PasswordRecoveryService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PasswordRecoveryController extends Controller
{
    public function request(): Response
    {
        return Inertia::render('Auth/ForgotPassword');
    }

    public function send(Request $request, PasswordRecoveryService $service): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'ascii', 'max:255']]);
        $service->issue($data['email']);
        return back()->with('success', __('lang.recovery_requested'));
    }

    public function show(string $token, PasswordRecoveryService $service): Response
    {
        return Inertia::render('Auth/ResetPassword', ['token' => $token, 'valid' => $service->valid($token)]);
    }

    public function reset(Request $request, string $token, PasswordRecoveryService $service): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:8', 'confirmed']]);
        try {
            $service->reset($token, $data['password']);
        } catch (AuthorizationException) {
            return redirect()->route('password.reset', ['token' => $token]);
        }
        return redirect()->route('login')->with('success', __('lang.recovery_complete'));
    }
}
