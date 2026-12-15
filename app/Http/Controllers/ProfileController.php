<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Identity\EmailVerificationService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function show(Request $request): Response
    {
        return Inertia::render('Settings/Profile', [
            'profile' => $request->user()->only(['name', 'email', 'phone']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower(trim($request->input('email')))]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email:rfc', 'ascii', 'max:255'],
            'phone' => ['nullable', 'string', 'max:32'],
            'password' => ['nullable', 'string', 'min:8'],
        ]);
        $emailChanged = Str::lower(trim($user->email)) !== $data['email'];
        if ($emailChanged || $request->filled('password')) {
            $request->validate(['current_password' => ['required', 'current_password']]);
        }

        if (! $request->filled('password')) {
            unset($data['password']);
        }

        $emailInUse = fn (): bool => User::withTrashed()->where('id', '!=', $user->id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists();
        if ($emailInUse()) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => __('lang.email')])]);
        }
        try {
            DB::transaction(function () use ($user, $data, $emailChanged): void {
                $updates = $data;
                if ($emailChanged) {
                    unset($updates['email']);
                }
                $user->update($updates);
                if ($emailChanged) {
                    app(EmailVerificationService::class)->issue($user, $data['email']);
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($emailInUse()) {
                throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => __('lang.email')])]);
            }
            throw $exception;
        }

        return back()->with('success', $emailChanged ? __('lang.email_change_requested') : __('lang.profile_updated'));
    }
}
