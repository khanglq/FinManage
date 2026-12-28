<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowDownCircle, ArrowUpCircle, CalendarClock, ClipboardList, FolderKanban, Goal, ReceiptText, Scale, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { getQuickActionsForScope } from '../../navigation/scopeNavigation';

const props = defineProps({
    project: { type: Object, required: true },
    summary: { type: Object, required: true },
    summary_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    project_category_breakdown: { type: Array, default: () => [] },
    recent_transactions: { type: Array, default: () => [] },
    budgets: { type: Array, default: () => [] },
    goals: { type: Array, default: () => [] },
    shortcuts: { type: Object, required: true },
});

const { t } = useI18nText();
const { can } = usePermissions();
const page = usePage();
const createTransaction = computed(() => getQuickActionsForScope(page).find(item => item.key === 'project-transaction'));
const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectDateRange = computed(() => `${props.project.starts_at || '-'} - ${props.project.ends_at || '-'}`);
const projectStatusLabel = computed(() => ({
    active: t('project_status_active', 'Active'),
    paused: t('project_status_paused', 'Paused'),
    completed: t('project_status_completed', 'Completed'),
    archived: t('project_status_archived', 'Archived'),
}[props.project.status] || props.project.status || '-'));
const projectStatusTone = computed(() => ({
    active: 'success',
    paused: 'warning',
    completed: 'info',
    archived: 'neutral',
}[props.project.status] || 'neutral'));
const transactionTypeLabels = computed(() => ({
    income: t('income', 'Income'),
    expense: t('expense', 'Expense'),
    upcoming_income: t('upcoming_income', 'Upcoming income'),
    upcoming_expense: t('upcoming_expense', 'Upcoming expense'),
}));
const transactionTypeLabel = (type) => transactionTypeLabels.value[type] || type;
const transactionTone = (type) => String(type).includes('income') ? 'success' : 'danger';
const categoryLabel = (subCategory) => {
    if (!subCategory) {
        return '-';
    }

    return [subCategory.category, subCategory.name].filter(Boolean).join(' / ');
};
const budgetPercent = (budget) => Math.min((Number(budget.used) / Math.max(Number(budget.amount), 1)) * 100, 100);
const budgetTone = (budget) => {
    const ratio = Number(budget.used) / Math.max(Number(budget.amount), 1);

    if (ratio > 1) {
        return 'danger';
    }

    if (ratio >= 0.8) {
        return 'warning';
    }

    return 'success';
};
const goalTone = (goal) => {
    if (goal.status === 'completed' || Number(goal.progress_percent) >= 100) {
        return 'success';
    }

    if (goal.status === 'archived') {
        return 'neutral';
    }

    return 'info';
};
</script>

<template>
    <AuthenticatedLayout :title="t('project_dashboard', 'Project overview')" :subtitle="project.description || t('project_workspace_summary', 'Operational information for the current project')">
        <template #actions>
            <Link v-if="createTransaction" :href="createTransaction.href" class="btn btn-primary btn-sm">{{ t('add_project_transaction', 'Add project transaction') }}</Link>
            <Link v-else-if="can('transactions.view')" :href="`${basePath}/transactions`" class="btn btn-primary btn-sm">{{ t('project_transactions', 'Project transactions') }}</Link>
            <Link v-if="can('reports.categories.view')" :href="`${basePath}/reports`" class="btn btn-outline-primary btn-sm">{{ t('project_reports', 'Project reports') }}</Link>
        </template>

        <section class="row g-3 mb-3" data-testid="project-dashboard-kpis">
            <template v-for="(totals, currency) in summary_by_currency" :key="currency">
                <div class="col-sm-6 col-xl-3"><MetricCard :label="t('income', 'Income')" :value="totals.income_total" :currency="currency" tone="success" :icon="ArrowDownCircle" /></div>
                <div class="col-sm-6 col-xl-3"><MetricCard :label="t('expense', 'Expense')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ArrowUpCircle" /></div>
                <div class="col-sm-6 col-xl-3"><MetricCard :label="t('balance', 'Balance')" :value="totals.balance" :currency="currency" tone="info" :icon="Scale" signed /></div>
                <div v-if="can('accounts.view') && totals.account_balance_total != null" class="col-sm-6 col-xl-3"><MetricCard :label="t('account_balance_total', 'Account balance')" :value="totals.account_balance_total" :currency="currency" tone="info" :icon="WalletCards" /></div>
            </template>
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('transactions', 'Transactions')" :value="summary.transaction_count" tone="neutral" :icon="FolderKanban" :money="false" />
            </div>
            <div v-if="can('budgets.view')" class="col-sm-6 col-xl-3">
                <MetricCard :label="t('budget_total', 'Budgets')" :value="summary.budget_count" tone="warning" :icon="ClipboardList" :money="false" />
            </div>
            <div v-if="can('goals.view')" class="col-sm-6 col-xl-3">
                <MetricCard :label="t('goal_total', 'Goals')" :value="summary.goal_count" tone="success" :icon="Goal" :money="false" />
            </div>
        </section>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('project_dashboard_unknown_currency', 'Một số giao dịch hoặc tài khoản chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>

        <div class="row g-3 mb-3">
            <div class="col-xl-5">
                <ContentCard :title="t('project_lifecycle', 'Project lifecycle')">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <span class="project-color-swatch" :style="{ backgroundColor: project.color || '#64748b' }" aria-hidden="true" />
                        <strong>{{ project.code || project.name }}</strong>
                        <StatusBadge :tone="projectStatusTone">{{ projectStatusLabel }}</StatusBadge>
                    </div>
                    <div class="scope-shortcut-link project-lifecycle-row">
                        <CalendarClock :size="18" />
                        <span>{{ t('project_schedule', 'Project schedule') }}: {{ projectDateRange }}</span>
                    </div>
                </ContentCard>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-12">
                <ContentCard :title="t('project_category_breakdown', 'Project category breakdown')" :subtitle="t('project_category_breakdown_subtitle', 'Totals by project-owned categories')" data-testid="project-dashboard-project-category-breakdown">
                    <div class="compact-list">
                        <div v-for="row in project_category_breakdown" :key="`${row.label}-${row.currency}`" class="compact-list-item d-flex justify-content-between gap-3">
                            <span class="fw-semibold">{{ row.label }}</span>
                            <MoneyText :amount="row.amount" :currency="row.currency" />
                        </div>
                        <EmptyState v-if="project_category_breakdown.length === 0" :title="t('empty_project_category_breakdown', 'No Project category data yet')" />
                    </div>
                </ContentCard>
            </div>
        </div>

        <div v-if="can('budgets.view') || can('goals.view')" class="row g-3 mb-3">
            <div v-if="can('budgets.view')" :class="can('goals.view') ? 'col-xl-6' : 'col-12'">
                <ContentCard :title="t('project_dashboard_budget_progress', 'Project budget progress')" :subtitle="t('project_dashboard_budget_progress_subtitle', 'Track usage by project category')" data-testid="project-dashboard-budget-progress">
                    <div class="compact-list">
                        <div v-for="budget in budgets" :key="budget.id" class="compact-list-item">
                            <div class="d-flex justify-content-between gap-3">
                                <div class="min-w-0">
                                    <strong>{{ categoryLabel(budget.project_sub_category) }}</strong>
                                    <div class="small text-muted">{{ String(budget.period_start).slice(0, 10) }}</div>
                                </div>
                                <StatusBadge v-if="budget.progress_available" :tone="budgetTone(budget)">{{ Math.round(budgetPercent(budget)) }}%</StatusBadge>
                            </div>
                            <div class="d-flex justify-content-between small mt-2">
                                <span>{{ t('used_amount', 'Used') }} <MoneyText v-if="budget.progress_available" :amount="budget.used" :currency="budget.currency" /><span v-else>—</span></span>
                                <span>{{ t('budget', 'Budget') }} <MoneyText :amount="budget.amount" :currency="budget.currency || 'UNKNOWN'" /></span>
                            </div>
                            <div v-if="budget.progress_available" class="progress my-2" style="height: 8px;">
                                <div class="progress-bar" :class="`bg-${budgetTone(budget)}`" :style="{ width: `${budgetPercent(budget)}%` }" />
                            </div>
                            <div class="small text-muted">{{ t('remaining', 'Remaining') }} <MoneyText v-if="budget.progress_available" :amount="budget.remaining" :currency="budget.currency" signed /><span v-else>—</span></div>
                        </div>
                        <p v-if="budgets.some((budget) => !budget.progress_available)" class="alert alert-warning" role="status">{{ t('budget_progress_unavailable') }}</p>
                        <EmptyState v-if="budgets.length === 0" :title="t('empty_budgets', 'No budgets yet')" />
                    </div>
                </ContentCard>
            </div>
            <div v-if="can('goals.view')" :class="can('budgets.view') ? 'col-xl-6' : 'col-12'">
                <ContentCard :title="t('project_dashboard_goal_progress', 'Project goal progress')" :subtitle="t('project_dashboard_goal_progress_subtitle', 'Track financial goals in the current project')" data-testid="project-dashboard-goal-progress">
                    <div class="compact-list">
                        <div v-for="goal in goals" :key="goal.id" class="compact-list-item">
                            <div class="d-flex justify-content-between gap-3">
                                <div class="min-w-0">
                                    <strong>{{ goal.name }}</strong>
                                    <div class="small text-muted">{{ goal.account?.name || t('no_account_attached', 'No account attached') }}</div>
                                </div>
                                <StatusBadge :tone="goalTone(goal)">{{ goal.progress_percent }}%</StatusBadge>
                            </div>
                            <div class="small text-muted my-2">
                                <MoneyText :amount="goal.progress_amount" :currency="goal.account?.currency || 'UNKNOWN'" /> / <MoneyText :amount="goal.target_amount" :currency="goal.account?.currency || 'UNKNOWN'" />
                            </div>
                            <div class="progress mb-2" style="height: 8px;">
                                <div class="progress-bar bg-success" :style="{ width: `${goal.progress_percent}%` }" />
                            </div>
                            <span class="small">{{ t('remaining', 'Remaining') }} <MoneyText :amount="goal.remaining_amount" :currency="goal.account?.currency || 'UNKNOWN'" /></span>
                        </div>
                        <EmptyState v-if="goals.length === 0" :title="t('empty_goals', 'No goals yet')" />
                    </div>
                </ContentCard>
            </div>
        </div>

        <ContentCard v-if="can('transactions.view')" :title="t('recent_transactions', 'Recent transactions')" :subtitle="t('recent_project_transactions_subtitle', 'Only project transactions from authorized projects are shown')" flush>
            <template #actions>
                <Link v-if="can('transactions.view')" :href="`${basePath}/transactions`" class="btn btn-sm btn-outline-primary">{{ t('view_all', 'View all') }}</Link>
            </template>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ t('date', 'Date') }}</th>
                            <th>{{ t('name', 'Name') }}</th>
                            <th>{{ t('account', 'Account') }}</th>
                            <th>{{ t('project_category', 'Project category') }}</th>
                            <th>{{ t('type', 'Type') }}</th>
                            <th class="text-end">{{ t('amount', 'Amount') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="transaction in recent_transactions" :key="transaction.id">
                            <td>{{ transaction.display_date || '-' }}</td>
                            <td class="fw-semibold">{{ transaction.name }}</td>
                            <td>{{ transaction.account || '-' }}</td>
                            <td>{{ transaction.project_category || '-' }}</td>
                            <td><StatusBadge :tone="transactionTone(transaction.type)">{{ transactionTypeLabel(transaction.type) }}</StatusBadge></td>
                            <td class="text-end"><MoneyText :amount="transaction.amount" :currency="transaction.currency" /></td>
                        </tr>
                        <tr v-if="recent_transactions.length === 0">
                            <td colspan="6"><EmptyState :title="t('empty_recent_transactions', 'No recent transactions')" /></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </ContentCard>
    </AuthenticatedLayout>
</template>

<style scoped>
.project-color-swatch {
    border: 1px solid rgba(15, 23, 42, 0.16);
    border-radius: 999px;
    flex: 0 0 0.75rem;
    height: 0.75rem;
    width: 0.75rem;
}

.project-lifecycle-row {
    cursor: default;
}
</style>
