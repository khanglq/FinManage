<?php

namespace App\Http\Controllers;

use App\Models\FinanceScope;
use App\Services\Scopes\ScopeCurrencySettings;
use App\Services\Scopes\TimezoneChangePreview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ScopeCurrencyController extends Controller
{
    public function update(Request $request, int $scopeId, ScopeCurrencySettings $settings): RedirectResponse
    {
        $scope = FinanceScope::findOrFail($scopeId);
        app(TimezoneChangePreview::class)->assertAuthorized($scope, $request->user());
        $data = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'scope_settings_version' => ['required', 'integer', 'min:0'],
        ]);
        $settings->changeEmptyScope($scope, $request->user(), (int) $data['scope_settings_version'], $data['currency']);

        return back()->with('success', __('lang.scope_currency_updated'));
    }
}
