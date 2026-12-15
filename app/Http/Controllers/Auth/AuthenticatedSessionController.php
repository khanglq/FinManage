<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = Str::lower(trim($credentials['email']));
        $matchingEmails = User::query()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->limit(2)->pluck('email');
        if ($matchingEmails->count() !== 1 || ! Auth::attempt([
            'email' => $matchingEmails->first(), 'password' => $credentials['password'], 'status' => 'active',
        ], (bool) $request->boolean('remember'))) {
            return back()->withErrors([
                'email' => __('lang.login_credentials_incorrect'),
            ])->onlyInput('email');
        }

        $request->session()->regenerate();

        return redirect()->intended('/personal/finance');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();
        $request->session()->flash('auth_history_invalidate', true);

        return redirect('/login');
    }
}
