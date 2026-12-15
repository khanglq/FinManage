<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Identity\EmailVerificationService;
use App\Services\Scopes\IdentityTransactionPolicy;
use App\Services\Scopes\PersonalFinanceScopeService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class RegistrationController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    public function store(Request $request, PersonalFinanceScopeService $personalScopes): RedirectResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'ascii', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);
        if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists()) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => __('lang.email')])]);
        }

        try {
            $user = DB::transaction(function () use ($data, $personalScopes): User {
                $user = User::query()->create([
                    'name' => $data['name'], 'email' => $data['email'],
                    'password' => $data['password'], 'status' => 'active',
                ]);
                $personalScopes->getOrCreateForUser($user);
                app(EmailVerificationService::class)->issue($user);

                return $user;
            }, attempts: app(IdentityTransactionPolicy::class)->attempts());
        } catch (UniqueConstraintViolationException $exception) {
            if (User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists()) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => __('lang.email')])]);
            }
            throw $exception;
        }

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('verification.notice');
    }
}
