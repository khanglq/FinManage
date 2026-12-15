<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Projects\ProjectDashboardSummaryQuery;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProjectDashboardController extends Controller
{
    public function __invoke(Request $request, Project $project, ProjectDashboardSummaryQuery $query): Response
    {
        return Inertia::render('Projects/Show', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'code' => $project->code,
                'description' => $project->description,
                'status' => $project->status,
                'color' => $project->color,
                'starts_at' => $project->starts_at?->toDateString(),
                'ends_at' => $project->ends_at?->toDateString(),
            ],
            'shortcuts' => [
                'overview' => route('projects.show', $project, false),
                'transactions' => route('projects.transactions.index', $project, false),
                'accounts' => route('projects.accounts.index', $project, false),
                'budgets' => route('projects.budgets.index', $project, false),
                'goals' => route('projects.goals.index', $project, false),
                'categories' => route('projects.categories.index', $project, false),
                'members' => route('projects.members.index', $project, false),
                'roles' => route('projects.roles.index', $project, false),
                'reports' => route('projects.reports.index', $project, false),
            ],
            ...$query->handle($request->user(), $project),
        ]);
    }
}
