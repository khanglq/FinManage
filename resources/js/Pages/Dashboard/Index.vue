<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import {
    ArrowDownCircle,
    ArrowUpCircle,
    CalendarClock,
    FolderKanban,
    Landmark,
    Scale,
    WalletCards,
} from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import FinanceCalendar from '../../Components/Calendar/FinanceCalendar.vue';
import AccountBalanceChart from '../../Components/Charts/AccountBalanceChart.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import CategoryBreakdownChart from '../../Components/Charts/CategoryBreakdownChart.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    period: Object,
    summary: Object,
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    accounts: Array,
    monthly_trend: Array,
    income_vs_expense_year: { type: Array, default: () => [] },
    income_vs_expense_year_by_currency: { type: Object, default: () => ({}) },
    trend_unknown_currency_count: { type: Number, default: 0 },
    income_by_category: Array,
    expense_by_category: Array,
    budgets: Array,
    goals: Array,
    latest_income: { type: Array, default: () => [] },
    latest_expense: { type: Array, default: () => [] },
    calendar_preview: { type: Array, default: () => [] },
    project_overview: { type: Object, default: () => ({}) },
    recent_transactions: Array,
});

const { t } = useI18nText();
const { can, canAll } = usePermissions();
const periodLabel = computed(() => `${props.period.start} - ${props.period.end}`);
const categoryGroups = (rows) => (rows || []).reduce((groups, row) => {
    (groups[row.currency] ||= []).push(row);
    return groups;
}, {});
const incomeCategories = computed(() => categoryGroups(props.income_by_category));
const expenseCategories = computed(() => categoryGroups(props.expense_by_category));
const topProjectRows = computed(() => props.project_overview?.top_projects || []);
const recentProjectRows = computed(() => props.project_overview?.recent_transactions || []);
const transactionTypeLabels = computed(() => ({
    income: t('income', 'Thu'),
    expense: t('expense', 'Chi'),
    upcoming_income: t('upcoming_income', 'Thu dự kiến'),
    upcoming_expense: t('upcoming_expense', 'Chi dự kiến'),
}));
const accountTypeLabels = computed(() => ({
    cash: t('cash', 'Tiền mặt'),
    bank: t('bank', 'Ngân hàng'),
    credit: t('credit', 'Tín dụng'),
    other: t('other', 'Khác'),
}));
const projectStatusLabels = computed(() => ({
    active: t('project_status_active', 'Đang chạy'),
    paused: t('project_status_paused', 'Tạm dừng'),
    completed: t('project_status_completed', 'Hoàn tất'),
    archived: t('project_status_archived', 'Đã lưu trữ'),
}));
const projectStatusTones = {
    active: 'success',
    paused: 'warning',
    completed: 'info',
    archived: 'neutral',
};
const dateValue = (value) => value ? String(value).slice(0, 10) : '';
const transactionTypeLabel = (type) => transactionTypeLabels.value[type] || type;
const accountTypeLabel = (type) => accountTypeLabels.value[type] || type || t('account', 'Tài khoản');
const projectStatusLabel = (status) => projectStatusLabels.value[status] || status || '—';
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
</script>

<template>
    <AuthenticatedLayout :title="t('dashboard', 'Bảng điều khiển')" :subtitle="t('dashboard_period', 'Kỳ dữ liệu :period').replace(':period', periodLabel)">
        <template #actions>
            <Link v-if="canAll(['transactions.view', 'transactions.create'])" href="/transactions?create=expense" class="btn btn-primary btn-sm">{{ t('add_transaction', 'Thêm giao dịch') }}</Link>
            <Link v-if="can('reports.transactions.view')" href="/reports/transactions" class="btn btn-outline-primary btn-sm">{{ t('view_report', 'Xem báo cáo') }}</Link>
        </template>

        <div v-if="unknown_currency_count || trend_unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>
        <section v-for="(totals, currency) in summary_by_currency" v-show="can('transactions.view')" :key="currency" class="row g-3 mb-3" data-testid="dashboard-kpi-grid" :data-currency="currency">
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" :icon="ArrowDownCircle" :helper="periodLabel" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ArrowUpCircle" :helper="periodLabel" />
            </div>
            <div class="col-sm-6 col-xl-3" data-testid="dashboard-kpi-income-today">
                <MetricCard :label="t('income_today', 'Thu hôm nay')" :value="totals.income_today_total" :currency="currency" tone="success" :icon="ArrowDownCircle" :helper="t('today', 'Trong ngày')" />
            </div>
            <div class="col-sm-6 col-xl-3" data-testid="dashboard-kpi-expense-today">
                <MetricCard :label="t('expense_today', 'Chi hôm nay')" :value="totals.expense_today_total" :currency="currency" tone="danger" :icon="ArrowUpCircle" :helper="t('today', 'Trong ngày')" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('balance_delta', 'Chênh lệch')" :value="totals.balance" :currency="currency" tone="info" :icon="Scale" signed :helper="periodLabel" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('upcoming_income', 'Thu dự kiến')" :value="totals.upcoming_income_total" :currency="currency" tone="neutral" :icon="CalendarClock" :helper="t('not_recorded', 'Chưa ghi nhận')" />
            </div>
            <div class="col-sm-6 col-xl-3">
                <MetricCard :label="t('upcoming_expense', 'Chi dự kiến')" :value="totals.upcoming_expense_total" :currency="currency" tone="warning" :icon="CalendarClock" :helper="t('needs_follow_up', 'Cần theo dõi')" />
            </div>
        </section>
        <section v-if="can('accounts.view')" class="row g-3 mb-3"><div class="col-sm-6 col-xl-3"><MetricCard :label="t('account_total', 'Tổng tài khoản')" :value="summary.account_balance_total ?? '—'" :money="summary.account_balance_total != null" :currency="summary.account_balance_currency" tone="neutral" :icon="WalletCards" :helper="t('current_balance', 'Số dư hiện tại')" /></div></section>

        <section v-if="project_overview.total_projects" class="project-summary-band mb-3" data-testid="project-summary-section">
            <div v-if="project_overview.unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>
            <div class="row g-3 mb-3">
            <div class="col-sm-6 col-xl-4 col-xxl-2">
                <MetricCard :label="t('project_total', 'Tổng project')" :value="project_overview.total_projects" tone="info" :icon="FolderKanban" :money="false" />
            </div>
            <div class="col-sm-6 col-xl-4 col-xxl-2">
                <MetricCard :label="t('project_active_total', 'Project đang chạy')" :value="project_overview.active_projects" tone="success" :icon="FolderKanban" :money="false" />
            </div>
            <div class="col-sm-6 col-xl-4 col-xxl-2">
                <MetricCard :label="t('project_transaction_projects', 'Project có giao dịch')" :value="project_overview.transaction_projects" tone="neutral" :icon="FolderKanban" :money="false" />
            </div>
            </div>
            <div v-for="(totals, currency) in project_overview.summary_by_currency" :key="currency" class="row g-3 mb-3">
                <div class="col-sm-6 col-xl-4"><MetricCard :label="t('project_income_total', 'Thu theo project')" :value="totals.income_total" :currency="currency" tone="success" :icon="ArrowDownCircle" /></div>
                <div class="col-sm-6 col-xl-4"><MetricCard :label="t('project_expense_total', 'Chi theo project')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ArrowUpCircle" /></div>
                <div class="col-sm-6 col-xl-4"><MetricCard :label="t('project_net_total', 'Chênh lệch project')" :value="totals.net_total" :currency="currency" tone="info" :icon="Scale" signed /></div>
            </div>

            <div class="row g-3">
                <div class="col-xl-5">
                    <ContentCard :title="t('top_active_projects', 'Top project đang hoạt động')" :subtitle="t('project_top_by_currency', 'Xếp theo tổng thu chi trong từng loại tiền')" data-testid="project-summary-top-projects">
                        <div class="compact-list">
                            <div v-for="project in topProjectRows" :key="`${project.id}-${project.currency}`" class="compact-list-item">
                                <div class="d-flex justify-content-between gap-3">
                                    <div class="min-w-0">
                                        <Link :href="`/projects/${encodeURIComponent(project.code)}`" class="fw-semibold">{{ project.name }}</Link>
                                        <div class="small text-muted">{{ project.code || t('no_code', 'Chưa có mã') }}</div>
                                    </div>
                                    <StatusBadge :tone="projectStatusTones[project.status] || 'neutral'">{{ projectStatusLabel(project.status) }}</StatusBadge>
                                </div>
                                <div class="d-flex flex-wrap gap-3 small text-muted mt-2">
                                    <span>{{ t('income', 'Thu') }} <MoneyText :amount="project.income_total" :currency="project.currency" /></span>
                                    <span>{{ t('expense', 'Chi') }} <MoneyText :amount="project.expense_total" :currency="project.currency" /></span>
                                    <span>{{ t('balance_delta', 'Chênh lệch') }} <MoneyText :amount="project.net_total" :currency="project.currency" signed /></span>
                                </div>
                            </div>
                            <EmptyState v-if="topProjectRows.length === 0" :title="t('empty_top_projects', 'Chưa có project có giao dịch')" />
                        </div>
                    </ContentCard>
                </div>
                <div class="col-xl-7">
                    <ContentCard :title="t('recent_project_transactions', 'Giao dịch project gần đây')" :subtitle="t('recent_project_transactions_subtitle', 'Chỉ hiển thị project transaction trong các project được phép')" flush data-testid="project-summary-recent-transactions">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>{{ t('date', 'Ngày') }}</th>
                                        <th>{{ t('project', 'Project') }}</th>
                                        <th>{{ t('name', 'Tên') }}</th>
                                        <th>{{ t('type', 'Loại') }}</th>
                                        <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="transaction in recentProjectRows" :key="transaction.id">
                                        <td>{{ dateValue(transaction.display_date) }}</td>
                                        <td>
                                            <Link :href="`/projects/${encodeURIComponent(transaction.project_code)}`" class="fw-semibold">{{ transaction.project_code || transaction.project_name }}</Link>
                                            <div class="small text-muted">{{ transaction.account || '—' }}</div>
                                        </td>
                                        <td>
                                            <div class="fw-semibold">{{ transaction.name }}</div>
                                            <div class="small text-muted">{{ transaction.project_category || '—' }}</div>
                                        </td>
                                        <td><StatusBadge :tone="transaction.type.includes('income') ? 'success' : 'danger'">{{ transactionTypeLabel(transaction.type) }}</StatusBadge></td>
                                        <td class="text-end"><MoneyText :amount="transaction.amount" :currency="transaction.currency" /></td>
                                    </tr>
                                    <tr v-if="recentProjectRows.length === 0">
                                        <td colspan="5"><EmptyState :title="t('empty_recent_project_transactions', 'Chưa có giao dịch project gần đây')" /></td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </ContentCard>
                </div>
            </div>
        </section>

        <div class="row g-3 mb-3">
            <div :class="can('accounts.view') ? 'col-xl-8' : 'col-12'">
                <ContentCard :title="t('year_income_expense', 'Thu và chi trong năm')" :subtitle="t('year_income_expense_subtitle', 'So sánh dòng tiền theo từng tháng')">
                    <template #actions>
                        <Link v-if="can('reports.income-vs-expense.view')" href="/reports/income-vs-expense" class="btn btn-sm btn-outline-primary">{{ t('view_details', 'Xem chi tiết') }}</Link>
                    </template>
                    <template v-for="(rows, currency) in income_vs_expense_year_by_currency" :key="currency"><div class="fw-semibold">{{ currency }}</div><CashflowTrendChart :rows="rows" :currency="currency" /></template>
                    <EmptyState v-if="Object.keys(income_vs_expense_year_by_currency).length === 0" :title="t('empty_trend', 'Chưa có dữ liệu xu hướng')" />
                </ContentCard>
            </div>
            <div v-if="can('accounts.view')" class="col-xl-4">
                <ContentCard :title="t('account_balance', 'Số dư tài khoản')" :subtitle="t('account_balance_subtitle', 'Phân bổ số dư hiện tại')" data-testid="account-balances">
                    <AccountBalanceChart :accounts="accounts" />
                </ContentCard>
            </div>
        </div>

        <div v-if="can('transactions.view') || can('accounts.view')" class="row g-3 mb-3">
            <div v-if="can('transactions.view')" :class="can('accounts.view') ? 'col-xl-7' : 'col-12'">
                <ContentCard :title="t('recent_transactions', 'Giao dịch gần đây')" :subtitle="t('recent_transactions_subtitle', 'Những biến động mới nhất')" flush data-testid="recent-transactions">
                    <template #actions>
                        <Link href="/transactions" class="btn btn-sm btn-outline-primary">{{ t('view_all', 'Xem tất cả') }}</Link>
                    </template>
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>{{ t('date', 'Ngày') }}</th>
                                    <th>{{ t('name', 'Tên') }}</th>
                                    <th>{{ t('account', 'Tài khoản') }}</th>
                                    <th>{{ t('type', 'Loại') }}</th>
                                    <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in recent_transactions" :key="item.id">
                                    <td>{{ dateValue(item.type?.startsWith('upcoming_') ? item.due_date : item.transaction_date) }}</td>
                                    <td>
                                        <div class="fw-semibold">{{ item.name }}</div>
                                        <div class="small text-muted">{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</div>
                                    </td>
                                    <td>{{ item.account?.name }}</td>
                                    <td><StatusBadge :tone="item.type.includes('income') ? 'success' : 'danger'">{{ transactionTypeLabel(item.type) }}</StatusBadge></td>
                                    <td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency_snapshot || 'UNKNOWN'" /></td>
                                </tr>
                                <tr v-if="recent_transactions.length === 0">
                                    <td colspan="5"><EmptyState :title="t('empty_recent_transactions', 'Chưa có giao dịch gần đây')" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </ContentCard>
            </div>
            <div v-if="can('accounts.view')" :class="can('transactions.view') ? 'col-xl-5' : 'col-12'">
                <ContentCard :title="t('accounts', 'Tài khoản')" :subtitle="t('accounts_quick_subtitle', 'Điểm vào nhanh tới từng tài khoản')">
                    <div class="compact-list">
                        <div v-for="account in accounts" :key="account.id" class="compact-list-item d-flex justify-content-between gap-3">
                            <div class="d-flex gap-2 min-w-0">
                                <span class="brand-mark text-white"><Landmark :size="17" /></span>
                                <div class="min-w-0">
                                    <Link :href="`/accounts/${account.id}`" class="fw-semibold">{{ account.name }}</Link>
                                    <div class="small text-muted">{{ account.account_number || accountTypeLabel(account.type) }}</div>
                                </div>
                            </div>
                            <MoneyText v-if="account.current_balance != null" :amount="account.current_balance" :currency="account.currency" /><span v-else>—</span>
                        </div>
                        <EmptyState v-if="accounts.length === 0" :title="t('empty_accounts', 'Chưa có tài khoản')" />
                    </div>
                </ContentCard>
            </div>
        </div>

        <div v-if="can('transactions.view')" class="row g-3 mb-3">
            <div class="col-xl-6">
                <ContentCard :title="t('latest_income', 'Thu mới nhất')" :subtitle="t('latest_income_subtitle', 'Các khoản tiền vào gần đây')" flush data-testid="dashboard-latest-income">
                    <div class="compact-list p-3">
                        <div v-for="item in latest_income" :key="item.id" class="compact-list-item d-flex justify-content-between gap-3">
                            <div>
                                <div class="fw-semibold">{{ item.name }}</div>
                                <div class="small text-muted">{{ dateValue(item.transaction_date) }} · {{ item.category }} / {{ item.sub_category }}</div>
                            </div>
                            <MoneyText :amount="item.amount" :currency="item.currency" />
                        </div>
                        <EmptyState v-if="latest_income.length === 0" :title="t('empty_income', 'Chưa có khoản thu')" />
                    </div>
                </ContentCard>
            </div>
            <div class="col-xl-6">
                <ContentCard :title="t('latest_expense', 'Chi mới nhất')" :subtitle="t('latest_expense_subtitle', 'Các khoản tiền ra gần đây')" flush data-testid="dashboard-latest-expense">
                    <div class="compact-list p-3">
                        <div v-for="item in latest_expense" :key="item.id" class="compact-list-item d-flex justify-content-between gap-3">
                            <div>
                                <div class="fw-semibold">{{ item.name }}</div>
                                <div class="small text-muted">{{ dateValue(item.transaction_date) }} · {{ item.category }} / {{ item.sub_category }}</div>
                            </div>
                            <MoneyText :amount="item.amount" :currency="item.currency" />
                        </div>
                        <EmptyState v-if="latest_expense.length === 0" :title="t('empty_expense', 'Chưa có khoản chi')" />
                    </div>
                </ContentCard>
            </div>
        </div>

        <div v-if="can('calendar.view')" class="row g-3 mb-3">
            <div class="col-12">
                <ContentCard :title="t('month_calendar', 'Lịch trong tháng')" :subtitle="t('month_calendar_subtitle', 'Giao dịch và khoản dự kiến')" data-testid="dashboard-calendar-preview">
                    <FinanceCalendar :events="calendar_preview" compact />
                    <EmptyState v-if="calendar_preview.length === 0" :title="t('empty_month_events', 'Chưa có sự kiện tháng này')" />
                </ContentCard>
            </div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-lg-6">
                <ContentCard :title="t('income_by_category', 'Thu theo hạng mục')" :subtitle="t('income_by_category_subtitle', 'Cơ cấu nguồn thu trong kỳ')">
                    <template v-for="(rows, currency) in incomeCategories" :key="currency"><div class="fw-semibold">{{ currency }}</div><CategoryBreakdownChart :title="t('income', 'Thu')" :rows="rows" :currency="currency" :colors="['#0ab39c', '#299cdb', '#405189', '#f7b84b']" /></template>
                    <EmptyState v-if="Object.keys(incomeCategories).length === 0" :title="t('empty_category_data', 'Chưa có dữ liệu hạng mục')" />
                </ContentCard>
            </div>
            <div class="col-lg-6">
                <ContentCard :title="t('expense_by_category', 'Chi theo hạng mục')" :subtitle="t('expense_by_category_subtitle', 'Cơ cấu chi tiêu trong kỳ')">
                    <template v-for="(rows, currency) in expenseCategories" :key="currency"><div class="fw-semibold">{{ currency }}</div><CategoryBreakdownChart :title="t('expense', 'Chi')" :rows="rows" :currency="currency" :colors="['#f06548', '#f7b84b', '#405189', '#299cdb']" /></template>
                    <EmptyState v-if="Object.keys(expenseCategories).length === 0" :title="t('empty_category_data', 'Chưa có dữ liệu hạng mục')" />
                </ContentCard>
            </div>
        </div>

        <div v-if="can('budgets.view') || can('goals.view')" class="row g-3">
            <div v-if="can('budgets.view')" :class="can('goals.view') ? 'col-xl-6' : 'col-12'">
                <ContentCard :title="t('budgets', 'Ngân sách')" :subtitle="t('budget_progress_subtitle', 'Theo dõi mức dùng trong tháng')" data-testid="budget-progress">
                    <div class="compact-list">
                        <div v-for="budget in budgets" :key="budget.id" class="compact-list-item">
                            <div class="d-flex justify-content-between gap-2">
                                <span class="fw-semibold">{{ budget.category }} / {{ budget.name }}</span>
                                <MoneyText v-if="budget.progress_available" :amount="budget.used" :currency="budget.currency" /><span v-else>—</span>
                            </div>
                            <div v-if="budget.progress_available" class="progress my-2" style="height: 8px;">
                                <div class="progress-bar" :class="`bg-${budgetTone(budget)}`" :style="{ width: `${budgetPercent(budget)}%` }" />
                            </div>
                            <p v-else class="small text-warning mb-1">{{ t('budget_progress_unavailable', 'Chưa thể tính tiến độ do thiếu hoặc không đồng nhất tiền tệ.') }}</p>
                            <div class="d-flex justify-content-between small text-muted">
                                <span>{{ t('budget', 'Ngân sách') }} <MoneyText v-if="budget.currency" :amount="budget.amount" :currency="budget.currency" /><span v-else>—</span></span>
                                <span>{{ t('remaining', 'Còn lại') }} <MoneyText v-if="budget.progress_available" :amount="budget.remaining" :currency="budget.currency" /><span v-else>—</span></span>
                            </div>
                        </div>
                        <EmptyState v-if="budgets.length === 0" :title="t('empty_budgets', 'Chưa có ngân sách')" />
                    </div>
                </ContentCard>
            </div>
            <div v-if="can('goals.view')" :class="can('budgets.view') ? 'col-xl-6' : 'col-12'">
                <ContentCard :title="t('goals', 'Mục tiêu')" :subtitle="t('goal_progress_subtitle', 'Tiến độ các kế hoạch tài chính')" data-testid="goal-progress">
                    <div class="compact-list">
                        <div v-for="goal in goals" :key="goal.id" class="compact-list-item">
                            <div class="d-flex justify-content-between">
                                <span class="fw-semibold">{{ goal.name }}</span>
                                <span class="fw-semibold">{{ goal.progress_percent }}%</span>
                            </div>
                            <div class="progress my-2" style="height: 8px;">
                                <div class="progress-bar bg-success" :style="{ width: `${goal.progress_percent}%` }" />
                            </div>
                            <div class="d-flex justify-content-between small text-muted">
                                <span><MoneyText :amount="goal.progress_amount" /> {{ t('saved_amount', 'đã có') }}</span>
                                <span><MoneyText :amount="goal.remaining_amount" /> {{ t('remaining_lower', 'còn lại') }}</span>
                            </div>
                        </div>
                        <EmptyState v-if="goals.length === 0" :title="t('empty_goals', 'Chưa có mục tiêu')" />
                    </div>
                </ContentCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
