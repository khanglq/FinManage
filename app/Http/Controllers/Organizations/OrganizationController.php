<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Services\Scopes\OrganizationScopeService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class OrganizationController extends Controller
{
    public function create(): Response
    {
        $timezones = app(\App\Services\Scopes\BusinessTimezone::class);
        return Inertia::render('Organizations/Create', [
            'timezone_options' => $timezones->options(), 'default_timezone' => $timezones->forNewScope(),
        ]);
    }

    public function store(Request $request, OrganizationScopeService $service): RedirectResponse
    {
        if (is_string($request->input('code'))) $request->merge(['code' => Str::upper(trim($request->input('code')))]);
        $data = $request->validate([
            'currency' => ['nullable', 'string', 'size:3'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'alpha_dash:ascii', 'max:64', 'not_regex:/^[0-9]+$/', 'not_in:CREATE'],
            'description' => ['required', 'string', 'max:2000'],
            'address' => ['nullable', 'string', 'max:500'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'url:http,https', 'max:2048'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'business_timezone' => ['nullable', 'string', 'timezone:all_with_bc'],
            'creation_request_id' => ['nullable', 'uuid'],
        ]);
        $key = $data['creation_request_id'] ?? null;
        unset($data['creation_request_id']);
        try {
            $organization = app(\App\Services\Scopes\ScopeCreationRequest::class)->run(
                $request->user(), 'organization', $key, $data,
                function () use ($request, $service, $data) {
                    if (DB::table('finance_scopes')->where('type', 'organization')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower($data['code'])])->exists()) {
                        throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.organization_code')])]);
                    }
                    return $service->create($request->user(), $data);
                },
            );
        } catch (UniqueConstraintViolationException $exception) {
            if (DB::table('finance_scopes')->where('type', 'organization')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower($data['code'])])->exists()) {
                throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('lang.organization_code')])]);
            }
            throw $exception;
        }
        return redirect()->route('organizations.show', $organization->code)->with('success', __('lang.organization_created'));
    }
}
