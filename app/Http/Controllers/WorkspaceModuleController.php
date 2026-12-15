<?php

namespace App\Http\Controllers;

use App\Enums\FinanceScopeType;
use App\Models\FinanceScope;
use Illuminate\Http\RedirectResponse;

class WorkspaceModuleController extends Controller
{
    public function team(FinanceScope $team): RedirectResponse
    {
        abort_unless($team->type === FinanceScopeType::Team, 404);

        return redirect()->route('teams.transactions.index', $team->code);
    }
}
