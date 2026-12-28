<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordRecoveryController;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Organizations\CategoryMappingController as OrganizationCategoryMappingController;
use App\Http\Controllers\Organizations\OrganizationController;
use App\Http\Controllers\Organizations\OrganizationDashboardController;
use App\Http\Controllers\Organizations\OrganizationFinanceSetupController;
use App\Http\Controllers\Organizations\OrganizationInvitationController;
use App\Http\Controllers\Organizations\OrganizationRoleController;
use App\Http\Controllers\Organizations\OrganizationMemberController;
use App\Http\Controllers\Organizations\OrganizationTransactionController;
use App\Http\Controllers\Organizations\RollUpReportController as OrganizationRollUpReportController;
use App\Http\Controllers\Organizations\TransactionCategoryOverrideController;
use App\Http\Controllers\Personal\PersonalAccountController;
use App\Http\Controllers\Personal\PersonalBudgetController;
use App\Http\Controllers\Personal\PersonalCategoryController;
use App\Http\Controllers\Personal\PersonalContributionController;
use App\Http\Controllers\Personal\PersonalDashboardController;
use App\Http\Controllers\Personal\PersonalGoalController;
use App\Http\Controllers\Personal\PersonalReportController;
use App\Http\Controllers\Personal\PersonalTransactionController;
use App\Http\Controllers\Personal\PersonalTeamPaymentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Projects\ProjectAccountController;
use App\Http\Controllers\Projects\ProjectBudgetController;
use App\Http\Controllers\Projects\ProjectCategoryController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectDashboardController;
use App\Http\Controllers\Projects\ProjectGoalController;
use App\Http\Controllers\Projects\ProjectInvitationController;
use App\Http\Controllers\Projects\ProjectMemberController;
use App\Http\Controllers\Projects\ProjectReportController;
use App\Http\Controllers\Projects\ProjectRoleController;
use App\Http\Controllers\Projects\ProjectTransactionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\Teams\TeamAccountController;
use App\Http\Controllers\Teams\TeamCategoryController;
use App\Http\Controllers\Teams\TeamCategoryPermissionController;
use App\Http\Controllers\Teams\TeamContributionController;
use App\Http\Controllers\Teams\TeamContributionSettingController;
use App\Http\Controllers\Teams\TeamController;
use App\Http\Controllers\Teams\TeamInvitationController;
use App\Http\Controllers\Teams\TeamMemberController;
use App\Http\Controllers\Teams\TeamReportController;
use App\Http\Controllers\Teams\TeamSettlementController;
use App\Http\Controllers\Teams\TeamTransactionController;
use App\Http\Controllers\TransactionImportBatchController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkspaceModuleController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/personal/finance');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
    Route::get('/forgot-password', [PasswordRecoveryController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordRecoveryController::class, 'send'])->middleware('throttle:password-recovery')->name('password.email');
    Route::get('/password/reset/{token}', [PasswordRecoveryController::class, 'show'])->middleware('throttle:password-recovery')->name('password.reset');
    Route::post('/password/reset/{token}', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:password-recovery')->name('password.update');
    Route::get('/register', [RegistrationController::class, 'create'])->name('register');
    Route::post('/register', [RegistrationController::class, 'store'])->middleware('throttle:'.config('finmanage.identity.registration_rate_per_minute').',1')->name('register.store');
    Route::post('/team-invitations/{token}/register', [TeamInvitationController::class, 'register'])
        ->middleware('throttle:invitation-action')
        ->name('team-invitations.register');
    Route::post('/project-invitations/{token}/register', [ProjectInvitationController::class, 'register'])
        ->middleware('throttle:invitation-action')
        ->name('project-invitations.register');
    Route::post('/organization-invitations/{token}/register', [OrganizationInvitationController::class, 'register'])
        ->middleware('throttle:invitation-action')->name('organization-invitations.register');
});

Route::get('/team-invitations/{token}', [TeamInvitationController::class, 'show'])
    ->middleware('throttle:invitation-view')
    ->name('team-invitations.show');
Route::get('/project-invitations/{token}', [ProjectInvitationController::class, 'show'])
    ->middleware('throttle:invitation-view')
    ->name('project-invitations.show');
Route::get('/organization-invitations/{token}', [OrganizationInvitationController::class, 'show'])
    ->middleware('throttle:invitation-view')->name('organization-invitations.show');

Route::middleware('auth')->group(function (): void {
    Route::patch('/scope-settings/{scopeId}/currency', [\App\Http\Controllers\ScopeCurrencyController::class, 'update'])
        ->whereNumber('scopeId')->name('scope-currency.update');
    Route::get('/scope-settings/{scopeId}/currency', [\App\Http\Controllers\ScopeCurrencyChangeController::class, 'show'])
        ->whereNumber('scopeId')->name('scope-currency.show');
    Route::post('/scope-settings/{scopeId}/currency/preview', [\App\Http\Controllers\ScopeCurrencyChangeController::class, 'preview'])
        ->whereNumber('scopeId')->name('scope-currency.preview');
    Route::post('/scope-settings/{scopeId}/currency/confirm', [\App\Http\Controllers\ScopeCurrencyChangeController::class, 'confirm'])
        ->whereNumber('scopeId')->name('scope-currency.confirm');
    Route::get('/scope-settings/{scopeId}/timezone', [\App\Http\Controllers\ScopeTimezoneChangeController::class, 'show'])
        ->whereNumber('scopeId')->name('scope-timezone.show');
    Route::post('/scope-settings/{scopeId}/timezone/preview', [\App\Http\Controllers\ScopeTimezoneChangeController::class, 'preview'])
        ->whereNumber('scopeId')->name('scope-timezone.preview');
    Route::post('/scope-settings/{scopeId}/timezone/confirm', [\App\Http\Controllers\ScopeTimezoneChangeController::class, 'confirm'])
        ->whereNumber('scopeId')->name('scope-timezone.confirm');
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])->middleware('throttle:'.config('finmanage.identity.verification_send_rate_per_minute').',1')->name('verification.send');
    Route::get('/email/verify/{token}', [EmailVerificationController::class, 'show'])->middleware('throttle:'.config('finmanage.identity.verification_view_rate_per_minute').',1')->name('verification.show');
    Route::post('/email/verify/{token}', [EmailVerificationController::class, 'confirm'])->middleware('throttle:'.config('finmanage.identity.verification_confirm_rate_per_minute').',1')->name('verification.confirm');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

    Route::redirect('/dashboard', '/personal/finance')->name('dashboard');

    Route::middleware('personal-finance.context')->prefix('/personal/finance')->name('personal.finance.')->group(function (): void {
        Route::get('/', PersonalDashboardController::class)->name('dashboard');
        Route::get('/settings', fn () => \Inertia\Inertia::render('Personal/Settings'))->name('settings');
        Route::get('/accounts', [PersonalAccountController::class, 'index'])->name('accounts.index');
        Route::post('/accounts', [PersonalAccountController::class, 'store'])->name('accounts.store');
        Route::put('/accounts/{account}', [PersonalAccountController::class, 'update'])->name('accounts.update');
        Route::delete('/accounts/{account}', [PersonalAccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/categories', [PersonalCategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [PersonalCategoryController::class, 'store'])->name('categories.store');
        Route::put('/categories/{category}', [PersonalCategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/{category}', [PersonalCategoryController::class, 'destroy'])->name('categories.destroy');
        Route::post('/sub-categories', [PersonalCategoryController::class, 'storeSubCategory'])->name('sub-categories.store');
        Route::put('/sub-categories/{subCategory}', [PersonalCategoryController::class, 'updateSubCategory'])->name('sub-categories.update');
        Route::delete('/sub-categories/{subCategory}', [PersonalCategoryController::class, 'destroySubCategory'])->name('sub-categories.destroy');
        Route::get('/date-resolution', [PersonalTransactionController::class, 'dateResolution'])->name('date-resolution');
        Route::get('/transactions', [PersonalTransactionController::class, 'index'])->name('transactions.index');
        Route::post('/transactions', [PersonalTransactionController::class, 'store'])->name('transactions.store');
        Route::put('/transactions/{transaction}', [PersonalTransactionController::class, 'update'])->name('transactions.update');
        Route::delete('/transactions/{transaction}', [PersonalTransactionController::class, 'destroy'])->name('transactions.destroy');
        Route::post('/transactions/{transaction}/pay', [PersonalTransactionController::class, 'pay'])->name('transactions.pay');
        Route::get('/transactions/{transaction}/receipt', [PersonalTransactionController::class, 'receipt'])->withTrashed()->name('transactions.receipt');
        Route::delete('/transactions/{transaction}/receipt', [PersonalTransactionController::class, 'destroyReceipt'])->name('transactions.receipt.destroy');
        Route::get('/contributions', [PersonalContributionController::class, 'index'])->name('contributions.index');
        Route::post('/contributions', [PersonalContributionController::class, 'store'])->name('contributions.store');
        Route::get('/budgets', [PersonalBudgetController::class, 'index'])->name('budgets.index');
        Route::post('/budgets', [PersonalBudgetController::class, 'store'])->name('budgets.store');
        Route::put('/budgets/{budget}', [PersonalBudgetController::class, 'update'])->name('budgets.update');
        Route::delete('/budgets/{budget}', [PersonalBudgetController::class, 'destroy'])->name('budgets.destroy');
        Route::get('/goals', [PersonalGoalController::class, 'index'])->name('goals.index');
        Route::post('/goals', [PersonalGoalController::class, 'store'])->name('goals.store');
        Route::put('/goals/{goal}', [PersonalGoalController::class, 'update'])->name('goals.update');
        Route::delete('/goals/{goal}', [PersonalGoalController::class, 'destroy'])->name('goals.destroy');
        Route::post('/goals/{goal}/deposit', [PersonalGoalController::class, 'deposit'])->name('goals.deposit');
        Route::get('/calendar', PersonalDashboardController::class)->name('calendar.index');
        Route::get('/team-payments', [PersonalTeamPaymentController::class, 'index'])->name('team-payments.index');
        Route::post('/team-payments/{settlement}/payments', [PersonalTeamPaymentController::class, 'store'])->name('team-payments.store');
        Route::get('/reports', [PersonalReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [PersonalReportController::class, 'export'])->name('reports.export');
        Route::get('/reports/hub', [PersonalReportController::class, 'hub'])->name('reports.hub');
        Route::get('/reports/accounts/export', [PersonalReportController::class, 'accountExport'])->name('reports.accounts.export');
        Route::get('/reports/accounts', [PersonalReportController::class, 'accounts'])->name('reports.accounts');
        Route::get('/reports/budgets/export', [PersonalBudgetController::class, 'reportExport'])->name('reports.budgets.export');
        Route::get('/reports/budgets', [PersonalBudgetController::class, 'report'])->name('reports.budgets');
        Route::get('/reports/analysis/{view}', [PersonalReportController::class, 'analysis'])->name('reports.analysis');
        Route::get('/reports/transactions/{kind}/export', [PersonalReportController::class, 'transactionExport'])->name('reports.transactions.export');
        Route::get('/reports/transactions/{kind}', [PersonalReportController::class, 'transactionReport'])->name('reports.transactions');
    });

    Route::get('/teams', [TeamController::class, 'index'])->name('teams.index');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');
    Route::post('/team-invitations/{token}/accept', [TeamInvitationController::class, 'accept'])
        ->middleware('throttle:invitation-action')
        ->name('team-invitations.accept');
    Route::post('/team-invitations/{token}/decline', [TeamInvitationController::class, 'decline'])
        ->middleware('throttle:invitation-action')
        ->name('team-invitations.decline');
    Route::post('/project-invitations/{token}/accept', [ProjectInvitationController::class, 'accept'])
        ->middleware('throttle:invitation-action')
        ->name('project-invitations.accept');
    Route::post('/project-invitations/{token}/decline', [ProjectInvitationController::class, 'decline'])
        ->middleware('throttle:invitation-action')
        ->name('project-invitations.decline');
    Route::post('/organization-invitations/{token}/accept', [OrganizationInvitationController::class, 'accept'])
        ->middleware('throttle:invitation-action')->name('organization-invitations.accept');
    Route::post('/organization-invitations/{token}/decline', [OrganizationInvitationController::class, 'decline'])
        ->middleware('throttle:invitation-action')->name('organization-invitations.decline');
    Route::middleware(['team.context', 'team.member'])->prefix('/teams/{team}')->name('teams.')->group(function (): void {
        Route::get('/', [TeamController::class, 'show'])->middleware('permission:teams.view')->name('show');
        Route::get('/accounts', [TeamAccountController::class, 'index'])->middleware('permission:accounts.view')->name('accounts.index');
        Route::post('/accounts', [TeamAccountController::class, 'store'])->middleware('permission:accounts.create')->name('accounts.store');
        Route::put('/accounts/{account}', [TeamAccountController::class, 'update'])->middleware('permission:accounts.update')->name('accounts.update');
        Route::delete('/accounts/{account}', [TeamAccountController::class, 'destroy'])->middleware('permission:accounts.delete')->name('accounts.destroy');
        Route::get('/categories', [TeamCategoryController::class, 'index'])->middleware('permission:categories.view')->name('categories.index');
        Route::get('/category-permissions', [TeamCategoryPermissionController::class, 'index'])->middleware('permission:teams.members.manage')->name('category-permissions.index');
        Route::patch('/category-permissions/{role}', [TeamCategoryPermissionController::class, 'update'])->middleware('permission:teams.members.manage')->name('category-permissions.update');
        Route::post('/categories', [TeamCategoryController::class, 'store'])->middleware('permission:categories.create')->name('categories.store');
        Route::put('/categories/{category}', [TeamCategoryController::class, 'update'])->middleware('permission:categories.update')->name('categories.update');
        Route::delete('/categories/{category}', [TeamCategoryController::class, 'destroy'])->middleware('permission:categories.delete')->name('categories.destroy');
        Route::post('/sub-categories', [TeamCategoryController::class, 'storeSubCategory'])->middleware('permission:categories.create')->name('sub-categories.store');
        Route::put('/sub-categories/{subCategory}', [TeamCategoryController::class, 'updateSubCategory'])->middleware('permission:categories.update')->name('sub-categories.update');
        Route::delete('/sub-categories/{subCategory}', [TeamCategoryController::class, 'destroySubCategory'])->middleware('permission:categories.delete')->name('sub-categories.destroy');
        Route::get('/date-resolution', [TeamTransactionController::class, 'dateResolution'])->middleware('permission:transactions.view')->name('date-resolution');
        Route::get('/transactions', [TeamTransactionController::class, 'index'])->middleware('permission:transactions.view')->name('transactions.index');
        Route::get('/transactions/{transaction}/receipt', [TeamTransactionController::class, 'receipt'])->withTrashed()->middleware('permission:transactions.view')->name('transactions.receipt');
        Route::post('/transactions', [TeamTransactionController::class, 'store'])->middleware('permission:transactions.create')->name('transactions.store');
        Route::post('/transactions/{transaction}/pay', [TeamTransactionController::class, 'pay'])->middleware('permission:transactions.update')->name('transactions.pay');
        Route::put('/transactions/{transaction}', [TeamTransactionController::class, 'update'])->middleware('permission:transactions.update')->name('transactions.update');
        Route::delete('/transactions/{transaction}', [TeamTransactionController::class, 'destroy'])->middleware('permission:transactions.delete')->name('transactions.destroy');
        Route::get('/reports', [TeamReportController::class, 'index'])->middleware('permission:reports.view')->name('reports.index');
        Route::get('/reports/hub', [TeamReportController::class, 'hub'])->middleware('permission:reports.view')->name('reports.hub');
        Route::get('/reports/accounts/export', [TeamReportController::class, 'accountExport'])->middleware(['permission:reports.view', 'permission:accounts.view', 'permission:reports.export'])->name('reports.accounts.export');
        Route::get('/reports/accounts', [TeamReportController::class, 'accounts'])->middleware(['permission:reports.view', 'permission:accounts.view'])->name('reports.accounts');
        Route::get('/reports/analysis/{view}', [TeamReportController::class, 'analysis'])->middleware('permission:reports.view')->name('reports.analysis');
        Route::get('/reports/transactions/{kind}/export', [TeamReportController::class, 'transactionExport'])->middleware(['permission:reports.view', 'permission:transactions.view', 'permission:reports.export'])->name('reports.transactions.export');
        Route::get('/reports/transactions/{kind}', [TeamReportController::class, 'transactionReport'])->middleware(['permission:reports.view', 'permission:transactions.view'])->name('reports.transactions');
        Route::get('/reports/cashflow/export', [TeamReportController::class, 'exportCashflow'])->middleware(['permission:reports.view', 'permission:reports.export'])->name('reports.cashflow.export');
        Route::get('/reports/contributions/export', [TeamReportController::class, 'exportContributions'])->middleware(['permission:reports.view', 'permission:reports.export', 'permission:teams.contributions.view'])->name('reports.contributions.export');
        Route::get('/reports/contributions/detail/export', [TeamReportController::class, 'contributionReportExport'])->middleware(['permission:reports.view', 'permission:reports.export', 'permission:teams.contributions.view'])->name('reports.contributions.detail.export');
        Route::get('/reports/contributions', [TeamReportController::class, 'contributionReport'])->middleware(['permission:reports.view', 'permission:teams.contributions.view'])->name('reports.contributions');
        Route::get('/reports/debt/export', [TeamReportController::class, 'exportDebt'])->middleware(['permission:reports.view', 'permission:reports.export', 'permission:teams.settlements.view'])->name('reports.debt.export');
        Route::get('/reports/settlements/export', [TeamReportController::class, 'settlementReportExport'])->middleware(['permission:reports.view', 'permission:reports.export', 'permission:teams.settlements.view'])->name('reports.settlements.export');
        Route::get('/reports/settlements', [TeamReportController::class, 'settlementReport'])->middleware(['permission:reports.view', 'permission:teams.settlements.view'])->name('reports.settlements');
        Route::get('/contributions', [TeamContributionController::class, 'index'])
            ->middleware('permission:teams.contributions.view')
            ->name('contributions.index');
        Route::post('/contributions/record', [TeamContributionController::class, 'record'])
            ->middleware('permission:teams.contributions.record')
            ->name('contributions.record');
        Route::post('/contributions/{operation}/confirm', [TeamContributionController::class, 'confirm'])
            ->middleware('permission:teams.contributions.confirm')
            ->name('contributions.confirm');
        Route::post('/contributions/{operation}/reject', [TeamContributionController::class, 'reject'])
            ->middleware('permission:teams.contributions.confirm')
            ->name('contributions.reject');
        Route::put('/contribution-settings', [TeamContributionSettingController::class, 'update'])
            ->middleware('permission:teams.contributions.settings.manage')
            ->name('contribution-settings.update');
        Route::get('/contributions/date-resolution', [TeamContributionController::class, 'dateResolution'])->middleware('permission:teams.contributions.record')->name('contributions.date-resolution');
        Route::get('/settlements', [TeamSettlementController::class, 'index'])->middleware('permission:teams.settlements.view')->name('settlements.index');
        Route::get('/settlements/date-resolution', [TeamSettlementController::class, 'dateResolution'])->middleware('permission:teams.settlements.manage')->name('settlements.date-resolution');
        Route::get('/settlements/{settlement}/payments/date-resolution', [TeamSettlementController::class, 'paymentDateResolution'])->middleware('permission:teams.settlements.view')->name('settlements.payments.date-resolution');
        Route::get('/settlements/preview', [TeamSettlementController::class, 'preview'])->middleware('permission:teams.settlements.manage')->name('settlements.preview');
        Route::post('/settlements/close', [TeamSettlementController::class, 'close'])->middleware('permission:teams.settlements.manage')->name('settlements.close');
        Route::post('/settlements/{settlement}/payments', [TeamSettlementController::class, 'submitPayment'])->middleware('permission:teams.settlements.view')->name('settlements.payments.store');
        Route::post('/settlements/{settlement}/adjustments', [TeamSettlementController::class, 'adjust'])->middleware('permission:teams.settlements.manage')->name('settlements.adjustments.store');
        Route::post('/settlement-payments/{payment}/confirm', [TeamSettlementController::class, 'confirm'])->middleware('permission:teams.settlements.confirm')->name('settlement-payments.confirm');
        Route::post('/settlement-payments/{payment}/reject', [TeamSettlementController::class, 'reject'])->middleware('permission:teams.settlements.confirm')->name('settlement-payments.reject');
        Route::get('/splits', [WorkspaceModuleController::class, 'team'])
            ->middleware('permission:transactions.view')
            ->defaults('module', 'splits')
            ->name('splits.index');
        Route::middleware('permission:teams.members.manage')->group(function (): void {
            Route::get('/members', [TeamMemberController::class, 'index'])->name('members.index');
            Route::patch('/members/{member}/role', [TeamMemberController::class, 'updateRole'])->name('members.role.update');
            Route::delete('/members/{member}', [TeamMemberController::class, 'destroy'])->name('members.destroy');
        });
        Route::get('/roles', [\App\Http\Controllers\Teams\TeamRoleController::class, 'index'])
            ->middleware('permission:teams.members.manage')
            ->name('roles.index');
        Route::patch('/roles/{role}', [\App\Http\Controllers\Teams\TeamRoleController::class, 'update'])
            ->middleware('permission:teams.members.manage')->name('roles.update');
        Route::get('/settings', [TeamContributionSettingController::class, 'index'])
            ->name('settings.index');
        Route::patch('/lifecycle', [\App\Http\Controllers\Teams\TeamLifecycleController::class, 'update'])
            ->name('lifecycle.update');
        Route::middleware('permission:teams.invitations.manage')->group(function (): void {
            Route::post('/invitations', [TeamInvitationController::class, 'store'])->name('invitations.store');
            Route::post('/invitations/{invitation}/resend', [TeamInvitationController::class, 'resend'])->name('invitations.resend');
            Route::delete('/invitations/{invitation}', [TeamInvitationController::class, 'revoke'])->name('invitations.revoke');
        });
    });

    Route::get('/projects', [ProjectController::class, 'index'])->middleware('projects.access')->name('projects.index');
    Route::get('/projects/date-resolution', [ProjectController::class, 'creationDateResolution'])->name('projects.creation-date-resolution');
    Route::get('/projects/{project}/project-date-resolution', [ProjectController::class, 'editDateResolution'])->name('projects.edit-date-resolution');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->name('projects.destroy');
    Route::middleware(['project.context', 'project.member'])->prefix('/projects/{project}')->name('projects.')->group(function (): void {
        Route::get('/', ProjectDashboardController::class)->middleware(['permission:dashboard.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('show');
        Route::middleware('permission:projects.members.manage')->group(function (): void {
            Route::get('/members', [ProjectMemberController::class, 'index'])->name('members.index');
            Route::post('/members', [ProjectMemberController::class, 'store'])->name('members.store');
            Route::patch('/members/{member}', [ProjectMemberController::class, 'update'])->name('members.update');
            Route::delete('/members/{member}', [ProjectMemberController::class, 'destroy'])->name('members.destroy');
            Route::post('/invitations/{invitation}/resend', [ProjectInvitationController::class, 'resend'])->name('invitations.resend');
            Route::post('/invitations/{invitation}/revoke', [ProjectInvitationController::class, 'revoke'])->name('invitations.revoke');
        });
        Route::middleware('permission:projects.roles.manage')->group(function (): void {
            Route::get('/roles', [ProjectRoleController::class, 'index'])->name('roles.index');
            Route::post('/roles', [ProjectRoleController::class, 'store'])->name('roles.store');
            Route::patch('/roles/{role}', [ProjectRoleController::class, 'update'])->name('roles.update');
            Route::delete('/roles/{role}', [ProjectRoleController::class, 'destroy'])->name('roles.destroy');
        });
        Route::get('/accounts', [ProjectAccountController::class, 'index'])->middleware(['permission:accounts.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('accounts.index');
        Route::post('/accounts', [ProjectAccountController::class, 'store'])->middleware(['permission:accounts.create', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('accounts.store');
        Route::put('/accounts/{account}', [ProjectAccountController::class, 'update'])->middleware(['permission:accounts.update', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('accounts.update');
        Route::delete('/accounts/{account}', [ProjectAccountController::class, 'destroy'])->middleware(['permission:accounts.delete', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('accounts.destroy');
        Route::get('/budgets', [ProjectBudgetController::class, 'index'])->middleware(['permission:budgets.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('budgets.index');
        Route::get('/budgets/date-resolution', [ProjectBudgetController::class, 'dateResolution'])->middleware('permission:budgets.view')->name('budgets.date-resolution');
        Route::post('/budgets', [ProjectBudgetController::class, 'store'])->middleware(['permission:budgets.create', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('budgets.store');
        Route::put('/budgets/{budget}', [ProjectBudgetController::class, 'update'])->middleware(['permission:budgets.update', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('budgets.update');
        Route::delete('/budgets/{budget}', [ProjectBudgetController::class, 'destroy'])->middleware(['permission:budgets.delete', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('budgets.destroy');
        Route::get('/goals', [ProjectGoalController::class, 'index'])->middleware(['permission:goals.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('goals.index');
        Route::get('/goals/date-resolution', [ProjectGoalController::class, 'dateResolution'])->middleware('permission:goals.view')->name('goals.date-resolution');
        Route::post('/goals', [ProjectGoalController::class, 'store'])->middleware(['permission:goals.create', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('goals.store');
        Route::put('/goals/{goal}', [ProjectGoalController::class, 'update'])->middleware(['permission:goals.update', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('goals.update');
        Route::delete('/goals/{goal}', [ProjectGoalController::class, 'destroy'])->middleware(['permission:goals.delete', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('goals.destroy');
        Route::post('/goals/{goal}/deposit', [ProjectGoalController::class, 'deposit'])->middleware(['permission:goals.deposit', \App\Http\Middleware\EnsureProjectFinanceWritable::class])->name('goals.deposit');
        Route::get('/reports', [ProjectReportController::class, 'index'])->middleware(['permission:reports.categories.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.index');
        Route::get('/reports/export', [ProjectReportController::class, 'export'])->middleware(['permission:reports.categories.view', 'permission:reports.export', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.export');
        Route::get('/reports/hub', [ProjectReportController::class, 'hub'])->middleware(['permission:reports.categories.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.hub');
        Route::get('/reports/accounts/export', [ProjectReportController::class, 'accountExport'])->middleware(['permission:reports.categories.view', 'permission:accounts.view', 'permission:reports.export', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.accounts.export');
        Route::get('/reports/accounts', [ProjectReportController::class, 'accounts'])->middleware(['permission:reports.categories.view', 'permission:accounts.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.accounts');
        Route::get('/reports/budgets/export', [ProjectBudgetController::class, 'reportExport'])->middleware(['permission:reports.categories.view', 'permission:budgets.view', 'permission:reports.export', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.budgets.export');
        Route::get('/reports/budgets', [ProjectBudgetController::class, 'report'])->middleware(['permission:reports.categories.view', 'permission:budgets.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.budgets');
        Route::get('/reports/analysis/{view}', [ProjectReportController::class, 'analysis'])->middleware(['permission:reports.categories.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.analysis');
        Route::get('/reports/transactions/{kind}/export', [ProjectReportController::class, 'transactionExport'])->middleware(['permission:reports.categories.view', 'permission:transactions.view', 'permission:reports.export', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.transactions.export');
        Route::get('/reports/transactions/{kind}', [ProjectReportController::class, 'transactionReport'])->middleware(['permission:reports.categories.view', 'permission:transactions.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('reports.transactions');
        Route::get('/mapping-status', \App\Http\Controllers\Projects\ProjectMappingStatusController::class)
            ->middleware(['permission:reports.categories.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])
            ->name('mapping-status.index');
        Route::get('/settings', [ProjectController::class, 'settings'])->middleware('permission:projects.update')->name('settings.index');
        Route::patch('/settings', [ProjectController::class, 'updateSettings'])->middleware('permission:projects.update')->name('settings.update');
        Route::get('/date-resolution', [ProjectTransactionController::class, 'dateResolution'])->middleware('permission:transactions.view')->name('date-resolution');
        Route::get('/transactions', [ProjectTransactionController::class, 'index'])->middleware(['permission:transactions.view', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('transactions.index');
        Route::post('/transactions', [ProjectTransactionController::class, 'store'])->middleware('permission:transactions.create')->name('transactions.store');
        Route::post('/transactions/import/preview', [TransactionImportBatchController::class, 'previewProject'])->middleware('permission:transactions.import')->name('transactions.import.preview');
        Route::get('/transactions/import/{batch}', [TransactionImportBatchController::class, 'showProject'])->middleware('permission:transactions.import')->name('transactions.import.show');
        Route::post('/transactions/import/{batch}/commit', [TransactionImportBatchController::class, 'commitProject'])->middleware('permission:transactions.import')->name('transactions.import.commit');
        Route::get('/transactions/import-template', [ProjectTransactionController::class, 'importTemplate'])->middleware(['permission:transactions.import', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('transactions.import-template');
        Route::get('/transactions/export', [ProjectTransactionController::class, 'export'])->middleware(['permission:transactions.export', \App\Http\Middleware\ReadProjectFinanceSnapshot::class])->name('transactions.export');
        Route::put('/transactions/{transaction}', [ProjectTransactionController::class, 'update'])->middleware('permission:transactions.update')->name('transactions.update');
        Route::delete('/transactions/{transaction}', [ProjectTransactionController::class, 'destroy'])->middleware('permission:transactions.delete')->name('transactions.destroy');
        Route::post('/transactions/{transaction}/pay', [ProjectTransactionController::class, 'pay'])->middleware('permission:transactions.pay')->name('transactions.pay');
        Route::get('/transactions/{transaction}/receipt', [ProjectTransactionController::class, 'receipt'])->withTrashed()->middleware('permission:transactions.view')->name('transactions.receipt');
        Route::delete('/transactions/{transaction}/receipt', [ProjectTransactionController::class, 'destroyReceipt'])->middleware('permission:transactions.update')->name('transactions.receipt.destroy');
        Route::get('/categories', [ProjectCategoryController::class, 'index'])->middleware('permission:categories.view')->name('categories.index');
        Route::post('/categories', [ProjectCategoryController::class, 'store'])->middleware('permission:categories.create')->name('categories.store');
        Route::put('/categories/{category}', [ProjectCategoryController::class, 'update'])->middleware('permission:categories.update')->name('categories.update');
        Route::delete('/categories/{category}', [ProjectCategoryController::class, 'destroy'])->middleware('permission:categories.delete')->name('categories.destroy');
        Route::post('/sub-categories', [ProjectCategoryController::class, 'storeSubCategory'])->middleware('permission:categories.create')->name('sub-categories.store');
        Route::put('/sub-categories/{subCategory}', [ProjectCategoryController::class, 'updateSubCategory'])->middleware('permission:categories.update')->name('sub-categories.update');
        Route::delete('/sub-categories/{subCategory}', [ProjectCategoryController::class, 'destroySubCategory'])->middleware('permission:categories.delete')->name('sub-categories.destroy');
    });

    Route::get('/organizations/create', [OrganizationController::class, 'create'])->name('organizations.create');
    Route::post('/organizations', [OrganizationController::class, 'store'])->name('organizations.store');
    $organizationWorkspaceRoutes = function (): void {
        Route::get('/', OrganizationDashboardController::class)->name('show');
        Route::get('/projects', \App\Http\Controllers\Organizations\OrganizationProjectPortfolioController::class)
            ->name('projects.index');
        Route::get('/category-mappings', [OrganizationCategoryMappingController::class, 'index'])
            ->middleware('permission:categories.update')
            ->name('category-mappings.index');
        Route::get('/category-mappings/date-resolution', [OrganizationCategoryMappingController::class, 'dateResolution'])
            ->middleware('permission:categories.update')
            ->name('category-mappings.date-resolution');
        Route::post('/category-mappings', [OrganizationCategoryMappingController::class, 'store'])
            ->middleware('permission:categories.update')
            ->name('category-mappings.store');
        Route::put('/category-mappings/{mapping}', [OrganizationCategoryMappingController::class, 'update'])
            ->middleware('permission:categories.update')
            ->name('category-mappings.update');
        Route::delete('/category-mappings/{mapping}', [OrganizationCategoryMappingController::class, 'destroy'])
            ->middleware('permission:categories.update')
            ->name('category-mappings.destroy');
        Route::post('/transaction-category-overrides', [TransactionCategoryOverrideController::class, 'store'])
            ->middleware('permission:categories.update')
            ->name('transaction-category-overrides.store');
        Route::delete('/transaction-category-overrides/{transaction}', [TransactionCategoryOverrideController::class, 'destroy'])
            ->middleware('permission:categories.update')
            ->name('transaction-category-overrides.destroy');
    };

    Route::middleware(['organization.context', 'permission:projects.view'])
        ->prefix('/organizations/{organization}')
        ->name('organizations.')
        ->group($organizationWorkspaceRoutes);
    // The roll-up permission grants aggregate access without granting project access.
    Route::get('/organizations/{organization}/roll-up-report', [OrganizationRollUpReportController::class, 'index'])
        ->middleware('organization.context')->name('organizations.roll-up-report.index');
    Route::get('/organizations/{organization}/roll-up-report/export', \App\Http\Controllers\Organizations\RollUpReportExportController::class)
        ->middleware('organization.context')->name('organizations.roll-up-report.export');
    Route::middleware('organization.context')->prefix('/organizations/{organization}')->name('organizations.')->group(function (): void {
        Route::get('/profile', [\App\Http\Controllers\Organizations\OrganizationProfileController::class, 'show'])->name('profile.show');
        Route::patch('/profile', [\App\Http\Controllers\Organizations\OrganizationProfileController::class, 'update'])->name('profile.update');
        Route::get('/settings', [\App\Http\Controllers\Organizations\OrganizationSettingsController::class, 'index'])->name('settings.index');
        Route::patch('/settings', [\App\Http\Controllers\Organizations\OrganizationSettingsController::class, 'update'])->name('settings.update');
        Route::get('/members', [OrganizationMemberController::class, 'index'])->name('members.index');
        Route::patch('/members/{member}', [OrganizationMemberController::class, 'update'])->middleware('permission:organizations.members.manage')->name('members.update');
        Route::delete('/members/{member}', [OrganizationMemberController::class, 'destroy'])->middleware('permission:organizations.members.manage')->name('members.destroy');
        Route::post('/invitations', [OrganizationMemberController::class, 'invite'])->middleware('permission:organizations.invitations.manage')->name('invitations.store');
        Route::post('/invitations/{invitation}/resend', [OrganizationMemberController::class, 'resend'])->middleware('permission:organizations.invitations.manage')->name('invitations.resend');
        Route::delete('/invitations/{invitation}', [OrganizationMemberController::class, 'revoke'])->middleware('permission:organizations.invitations.manage')->name('invitations.destroy');
        Route::get('/roles', [OrganizationRoleController::class, 'index'])->middleware('permission:organizations.roles.manage')->name('roles.index');
        Route::post('/roles', [OrganizationRoleController::class, 'store'])->middleware('permission:organizations.roles.manage')->name('roles.store');
        Route::patch('/roles/{role}', [OrganizationRoleController::class, 'update'])->middleware('permission:organizations.roles.manage')->name('roles.update');
        Route::delete('/roles/{role}', [OrganizationRoleController::class, 'destroy'])->middleware('permission:organizations.roles.manage')->name('roles.destroy');
        Route::get('/accounts', [\App\Http\Controllers\Organizations\OrganizationAccountController::class, 'index'])->middleware(['permission:accounts.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('accounts.index');
        Route::post('/accounts', [\App\Http\Controllers\Organizations\OrganizationAccountController::class, 'store'])->middleware('permission:accounts.create')->name('accounts.store');
        Route::get('/accounts/{account}', [\App\Http\Controllers\Organizations\OrganizationAccountController::class, 'show'])->withTrashed()->middleware(['permission:accounts.view', 'permission:transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('accounts.show');
        Route::get('/reports/accounts', [\App\Http\Controllers\Organizations\OrganizationAccountReportController::class, 'index'])->middleware(['permission:reports.accounts.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.accounts');
        Route::get('/reports', [ReportController::class, 'index'])->middleware(['permission:reports.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.index');
        Route::get('/reports/export/accounts', [\App\Http\Controllers\Organizations\OrganizationAccountReportController::class, 'export'])->middleware(['permission:reports.accounts.view', 'permission:reports.export', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.accounts.export');
        Route::get('/reports/monthly', [ReportController::class, 'monthly'])->middleware(['permission:reports.monthly.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.monthly');
        Route::get('/reports/income-vs-expense', [ReportController::class, 'incomeVsExpense'])->middleware(['permission:reports.income-vs-expense.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.income-vs-expense');
        Route::get('/reports/categories', [ReportController::class, 'categories'])->middleware(['permission:reports.categories.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.categories');
        Route::get('/reports/transactions', [ReportController::class, 'transactions'])->middleware(['permission:reports.transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.transactions');
        Route::get('/reports/income', [ReportController::class, 'income'])->middleware(['permission:reports.transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.income');
        Route::get('/reports/expense', [ReportController::class, 'expense'])->middleware(['permission:reports.transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.expense');
        Route::get('/reports/upcoming-income', [ReportController::class, 'upcomingIncome'])->middleware(['permission:reports.transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.upcoming-income');
        Route::get('/reports/upcoming-expense', [ReportController::class, 'upcomingExpense'])->middleware(['permission:reports.transactions.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.upcoming-expense');
        Route::get('/reports/export/{report}', \App\Http\Controllers\Organizations\OrganizationAggregateReportExportController::class)->whereIn('report', ['monthly', 'income-vs-expense', 'categories', 'transactions', 'income', 'expense', 'upcoming-income', 'upcoming-expense'])->middleware(['permission:reports.export', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('reports.export');
        Route::get('/calendar', [\App\Http\Controllers\Organizations\OrganizationCalendarController::class, 'index'])->middleware(['permission:calendar.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('calendar.index');
        Route::get('/calendar/events', [\App\Http\Controllers\Organizations\OrganizationCalendarController::class, 'events'])->middleware(['permission:calendar.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('calendar.events');
        Route::put('/accounts/{account}', [\App\Http\Controllers\Organizations\OrganizationAccountController::class, 'update'])->middleware('permission:accounts.update')->name('accounts.update');
        Route::delete('/accounts/{account}', [\App\Http\Controllers\Organizations\OrganizationAccountController::class, 'destroy'])->middleware('permission:accounts.delete')->name('accounts.destroy');
        Route::get('/categories', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'index'])->middleware('permission:categories.view')->name('categories.index');
        Route::post('/categories', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'store'])->middleware('permission:categories.create')->name('categories.store');
        Route::put('/categories/{category}', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'update'])->middleware('permission:categories.update')->name('categories.update');
        Route::delete('/categories/{category}', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'destroy'])->middleware('permission:categories.delete')->name('categories.destroy');
        Route::post('/sub-categories', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'storeSubCategory'])->middleware('permission:categories.create')->name('sub-categories.store');
        Route::put('/sub-categories/{subCategory}', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'updateSubCategory'])->middleware('permission:categories.update')->name('sub-categories.update');
        Route::delete('/sub-categories/{subCategory}', [\App\Http\Controllers\Organizations\OrganizationCategoryController::class, 'destroySubCategory'])->middleware('permission:categories.delete')->name('sub-categories.destroy');
        Route::get('/budgets', [\App\Http\Controllers\Organizations\OrganizationBudgetController::class, 'index'])->middleware(['permission:budgets.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('budgets.index');
        Route::get('/budgets/date-resolution', [\App\Http\Controllers\Organizations\OrganizationBudgetController::class, 'dateResolution'])->middleware('permission:budgets.view')->name('budgets.date-resolution');
        Route::post('/budgets', [\App\Http\Controllers\Organizations\OrganizationBudgetController::class, 'store'])->middleware('permission:budgets.create')->name('budgets.store');
        Route::put('/budgets/{budget}', [\App\Http\Controllers\Organizations\OrganizationBudgetController::class, 'update'])->middleware('permission:budgets.update')->name('budgets.update');
        Route::delete('/budgets/{budget}', [\App\Http\Controllers\Organizations\OrganizationBudgetController::class, 'destroy'])->middleware('permission:budgets.delete')->name('budgets.destroy');
        Route::get('/goals', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'index'])->middleware(['permission:goals.view', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('goals.index');
        Route::get('/goals/date-resolution', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'dateResolution'])->middleware('permission:goals.view')->name('goals.date-resolution');
        Route::post('/goals', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'store'])->middleware('permission:goals.create')->name('goals.store');
        Route::put('/goals/{goal}', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'update'])->middleware('permission:goals.update')->name('goals.update');
        Route::delete('/goals/{goal}', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'destroy'])->middleware('permission:goals.delete')->name('goals.destroy');
        Route::post('/goals/{goal}/deposit', [\App\Http\Controllers\Organizations\OrganizationGoalController::class, 'deposit'])->middleware('permission:goals.deposit')->name('goals.deposit');
    });
    Route::get('/organizations/{organization}/date-resolution', [OrganizationTransactionController::class, 'dateResolution'])
        ->middleware('organization.context')->name('organizations.date-resolution');
    Route::get('/organizations/{organization}/transactions', [OrganizationTransactionController::class, 'index'])
        ->middleware(['organization.context', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])
        ->defaults('module', 'transactions')
        ->name('organizations.transactions.index');
    Route::get('/organizations/{organization}/transactions/export', [OrganizationTransactionController::class, 'export'])
        ->middleware(['organization.context', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('organizations.transactions.export');
    Route::post('/organizations/{organization}/transactions', [OrganizationTransactionController::class, 'store'])
        ->middleware('organization.context')
        ->name('organizations.transactions.store');
    Route::put('/organizations/{organization}/transactions/{transaction}', [OrganizationTransactionController::class, 'update'])
        ->middleware('organization.context')->name('organizations.transactions.update');
    Route::delete('/organizations/{organization}/transactions/{transaction}', [OrganizationTransactionController::class, 'destroy'])
        ->middleware('organization.context')->name('organizations.transactions.destroy');
    Route::post('/organizations/{organization}/transactions/{transaction}/pay', [OrganizationTransactionController::class, 'pay'])
        ->middleware('organization.context')->name('organizations.transactions.pay');
    Route::post('/organizations/{organization}/transactions/import/preview', [TransactionImportBatchController::class, 'previewOrganization'])
        ->middleware('organization.context')->name('organizations.transactions.import.preview');
    Route::get('/organizations/{organization}/transactions/import-template', [TransactionImportBatchController::class, 'templateOrganization'])
        ->middleware(['organization.context', \App\Http\Middleware\ReadOrganizationFinanceSnapshot::class])->name('organizations.transactions.import-template');
    Route::get('/organizations/{organization}/transactions/import/{batch}', [TransactionImportBatchController::class, 'showOrganization'])
        ->middleware('organization.context')->name('organizations.transactions.import.show');
    Route::post('/organizations/{organization}/transactions/import/{batch}/commit', [TransactionImportBatchController::class, 'commitOrganization'])
        ->middleware('organization.context')->name('organizations.transactions.import.commit');
    Route::get('/organizations/{organization}/transactions/{transaction}/receipt', [OrganizationTransactionController::class, 'receipt'])
        ->withTrashed()->middleware('organization.context')
        ->name('organizations.transactions.receipt');
    Route::delete('/organizations/{organization}/transactions/{transaction}/receipt', [OrganizationTransactionController::class, 'destroyReceipt'])
        ->middleware('organization.context')->name('organizations.transactions.receipt.destroy');
    Route::post('/organizations/{organization}/finance-setup/accounts', [OrganizationFinanceSetupController::class, 'account'])
        ->middleware('organization.context')->name('organizations.finance-setup.accounts');
    Route::post('/organizations/{organization}/finance-setup/categories', [OrganizationFinanceSetupController::class, 'category'])
        ->middleware('organization.context')->name('organizations.finance-setup.categories');

    Route::middleware(\App\Http\Middleware\ResolveDefaultOrganizationFinanceContext::class)->group(function (): void {
    });

    Route::middleware(\App\Http\Middleware\ResolveDefaultOrganizationReportContext::class)->group(function (): void {
    });

    Route::prefix('/admin')->name('admin.')->group(function (): void {
        Route::get('/', [SettingController::class, 'index'])
            ->middleware('permission:settings.view')
            ->name('index');
        Route::get('/users', [UserController::class, 'index'])
            ->middleware('permission:settings.users.manage')
            ->name('users.index');
        Route::get('/scopes', [\App\Http\Controllers\Admin\ScopeInventoryController::class, 'index'])
            ->middleware('permission:settings.users.manage')
            ->name('scopes.index');
        Route::get('/invitations', [\App\Http\Controllers\Admin\InvitationInventoryController::class, 'index'])
            ->middleware('permission:settings.users.manage')
            ->name('invitations.index');
        Route::get('/data-quality', [\App\Http\Controllers\Admin\DataQualityController::class, 'index'])
            ->middleware('permission:settings.users.manage')
            ->name('data-quality.index');
        Route::get('/audit-log', [\App\Http\Controllers\Admin\AuditInventoryController::class, 'index'])
            ->middleware('permission:settings.users.manage')
            ->name('audit-log.index');
        Route::get('/settings', [SettingController::class, 'index'])
            ->middleware('permission:settings.view')
            ->name('settings.index');
    });

    Route::get('/settings', [SettingController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
    Route::get('/settings/profile', [ProfileController::class, 'show'])->name('settings.profile');
    Route::patch('/settings/application', [SettingController::class, 'updateApplication'])->middleware('permission:settings.application.update')->name('settings.application.update');
    Route::patch('/settings/language', [SettingController::class, 'updateLanguage'])->name('settings.language.update');
    Route::patch('/settings/profile', [ProfileController::class, 'update'])->name('settings.profile.update');
    Route::middleware('permission:settings.users.manage')->group(function (): void {
        Route::get('/settings/users', [UserController::class, 'index'])->name('settings.users.index');
        Route::post('/settings/users', [UserController::class, 'store'])->name('settings.users.store');
        Route::patch('/settings/users/{user}', [UserController::class, 'update'])->name('settings.users.update');
        Route::delete('/settings/users/{user}', [UserController::class, 'destroy'])->name('settings.users.destroy');
    });
    Route::middleware('permission:settings.roles.manage')->group(function (): void {
        Route::get('/settings/roles', [RoleController::class, 'index'])->name('settings.roles.index');
        Route::post('/settings/roles', [RoleController::class, 'store'])->name('settings.roles.store');
        Route::patch('/settings/roles/{role}', [RoleController::class, 'update'])->name('settings.roles.update');
        Route::delete('/settings/roles/{role}', [RoleController::class, 'destroy'])->name('settings.roles.destroy');
    });

    Route::redirect('/account', '/accounts');
    Route::redirect('/account/index', '/accounts');
    Route::redirect('/budget', '/budgets');
});

Route::fallback(fn () => abort(404));
