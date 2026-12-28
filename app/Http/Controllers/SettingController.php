<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\FinanceScope;
use App\Models\FinanceScopeInvitation;
use App\Models\Setting;
use App\Models\User;
use App\Services\ApplicationSettings;
use App\Services\Finance\CurrencyCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    public function index(Request $request, ApplicationSettings $applicationSettings): Response
    {
        $adminPath = $request->is('admin') || $request->is('admin/*');
        $settings = Setting::query()
            ->where(function ($query) use ($request): void {
                $query->whereNull('user_id')->orWhere('user_id', $request->user()->id);
            })
            ->orderBy('key')
            ->get();

        $global = $settings->whereNull('user_id')->keyBy('key');
        $catalog = $global->get('currency_catalog');

        return Inertia::render('Settings/Index', [
            'settings' => $settings,
            'application' => $applicationSettings->withDefaults($global->get('application')?->value ?? []),
            'currencyCatalog' => $catalog?->value ?? [],
            'catalogVersion' => (int) $catalog?->version,
            'profile' => $request->user()->only(['id', 'name', 'email', 'phone', 'status']),
            'canManageUsers' => $request->user()->can('settings.users.manage'),
            'canManageRoles' => $request->user()->can('settings.roles.manage'),
            'summary' => [
                'user_total' => User::query()->count(),
                'active_user_total' => User::query()->where('status', 'active')->count(),
                'role_total' => Role::query()
                    ->where(fn ($query) => $query->whereNull('project_id')->orWhere('project_id', 0))
                    ->count(),
                'scope_total' => FinanceScope::query()->count(),
                'pending_invitation_total' => FinanceScopeInvitation::query()
                    ->where('status', 'pending')
                    ->count(),
                'setting_total' => $settings->count(),
            ],
            'shortcuts' => [
                'settings' => $adminPath
                    ? route('admin.settings.index', absolute: false)
                    : route('settings.index', absolute: false),
                'users' => $adminPath
                    ? route('admin.users.index', absolute: false)
                    : route('settings.users.index', absolute: false),
                'roles' => route('settings.roles.index', absolute: false),
                'scopes' => route('admin.scopes.index', absolute: false),
                'invitations' => route('admin.invitations.index', absolute: false),
                'data_quality' => route('admin.data-quality.index', absolute: false),
                'audit_log' => route('admin.audit-log.index', absolute: false),
            ],
        ]);
    }

    public function updateApplication(Request $request, CurrencyCatalog $catalog): RedirectResponse
    {
        $data = $request->validate([
            'company' => ['required', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'catalog_version' => ['required', 'integer', 'min:1'],
            'currency_enabled' => ['sometimes', 'array:VND,USD', 'size:2'],
            'currency_enabled.*' => ['required', 'boolean'],
            'amount_decimals' => ['sometimes', 'integer', 'between:0,3'],
            'date_format' => ['required', 'string', 'max:32'],
            'language' => ['required', 'string', 'max:10'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);

        $storeLogo = $request->hasFile('logo') ? function () use ($request): string {
            $logo = $request->file('logo');
            $directory = public_path('upload');
            File::ensureDirectoryExists($directory);
            $fileName = 'logo_'.now()->timestamp.'_'.Str::lower(Str::random(8)).'.'.$logo->getClientOriginalExtension();
            $logo->move($directory, $fileName);

            return $fileName;
        } : null;

        $catalog->save(
            (int) $data['catalog_version'],
            array_diff_key($data, array_flip(['logo', 'catalog_version', 'currency_enabled'])),
            $data['currency_enabled'] ?? null,
            $storeLogo,
        );

        $request->session()->put('language', $data['language']);
        Cookie::queue('language', $data['language'], 60 * 24 * 365);

        return back()->with('success', __('lang.application_updated'));
    }

    public function updateLanguage(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'language' => ['required', 'string', 'in:vi,en'],
        ]);

        $request->session()->put('language', $data['language']);
        Cookie::queue('language', $data['language'], 60 * 24 * 365);

        return back()->with('success', trans('lang.language_updated', [], $data['language']));
    }
}
