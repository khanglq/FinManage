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
        return Inertia::render('Organizations/Create');
    }

    public function store(Request $request, OrganizationScopeService $service): RedirectResponse
    {
        if (is_string($request->input('code'))) $request->merge(['code' => Str::upper(trim($request->input('code')))]);
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'alpha_dash:ascii', 'max:64', 'not_regex:/^[0-9]+$/', 'not_in:CREATE']]);
        if (DB::table('finance_scopes')->where('type', 'organization')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower($data['code'])])->exists()) {
            throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
        }
        try {
            $organization = $service->create($request->user(), $data);
        } catch (UniqueConstraintViolationException $exception) {
            if (DB::table('finance_scopes')->where('type', 'organization')->whereRaw('LOWER(TRIM(code)) = ?', [Str::lower($data['code'])])->exists()) {
                throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => 'code'])]);
            }
            throw $exception;
        }
        return redirect()->route('organizations.show', $organization->code)->with('success', __('lang.organization_created'));
    }
}
