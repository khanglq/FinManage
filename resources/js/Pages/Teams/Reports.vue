<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import FormField from '../../Components/Form/FormField.vue';
import { monthlyCashflowTrends } from '../Reports/monthlyCashflowTrend.js';
import { teamReportDrilldown } from '../Reports/reportDrilldown.js';
import { computed } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import { useI18nText } from '../../i18n';

const props = defineProps({
    team: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    can_export_cashflow: { type: Boolean, default: false },
    contribution_filters: { type: Object, default: () => ({}) },
    can_view_contributions: { type: Boolean, default: false },
    can_export_contributions: { type: Boolean, default: false },
    summary: { type: Object, default: null },
    team_currency_status: { type: String, default: null },
    summary_by_currency: { type: [Object, Array], default: () => ({}) },
    contribution_summary_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_contribution_currency_count: { type: Number, default: 0 },
    unknown_currency_count: { type: Number, default: 0 },
    debt_summary: { type: Object, default: null },
    debt_summary_unavailable: { type: Boolean, default: false },
    debt_as_of: { type: String, default: null },
    debt_timezone: { type: String, default: null },
    can_export_debt: { type: Boolean, default: false },
    category_rows: { type: Array, default: () => [] },
    monthly_rows: { type: Array, default: () => [] },
    recent_transactions: { type: Array, default: () => [] },
    can_view_transactions: { type: Boolean, default: false },
    report_view: { type: String, default: 'overview' },
});
const { t } = useI18nText();
const viewTitle = computed(() => ({ monthly: t('reports_hub_monthly'), 'income-vs-expense': t('reports_hub_income_vs_expense'), categories: t('category_report') }[props.report_view] || t('team_reports')));
const trends = computed(() => monthlyCashflowTrends(props.monthly_rows));
const page = usePage();
const form = useForm({ date_from: props.filters.date_from || '', date_to: props.filters.date_to || '' });
const contributionForm = useForm({ contribution_date_from: props.contribution_filters.contribution_date_from || '',
    contribution_date_to: props.contribution_filters.contribution_date_to || '', contribution_status: props.contribution_filters.contribution_status || '' });
const reportPath = `/teams/${encodeURIComponent(props.team.code)}/reports`;
const exportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    if (['monthly', 'income-vs-expense'].includes(props.report_view)) query.set('report_section', props.report_view);
    return `${reportPath}/cashflow/export${query.size ? `?${query}` : ''}`;
});
const monthlyUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    return `${reportPath}/analysis/monthly${query.size ? `?${query}` : ''}`;
});
const contributionExportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.contribution_filters).filter(([, value]) => value !== null && value !== ''));
    return `${reportPath}/contributions/export${query.size ? `?${query}` : ''}`;
});
const debtAsOfText = computed(() => {
    if (!props.debt_as_of) return '';
    try { return `${new Intl.DateTimeFormat(page.props.app?.language || 'vi', { dateStyle: 'medium', timeStyle: 'medium', timeZone: props.debt_timezone || 'UTC' }).format(new Date(props.debt_as_of))} (${props.debt_timezone || 'UTC'})`; }
    catch { return props.debt_as_of; }
});
function applyCashflow() { form.transform(data => ({ ...props.contribution_filters, ...data })).get(props.report_view === 'overview' ? reportPath : `${reportPath}/analysis/${props.report_view}`, { preserveState: true, preserveScroll: true }); }
function applyContributions() { contributionForm.transform(data => ({ ...props.filters, ...data })).get(reportPath, { preserveState: true, preserveScroll: true }); }
</script>

<template>
    <AuthenticatedLayout :title="viewTitle" :subtitle="team.name">
        <p><a :href="`/teams/${encodeURIComponent(team.code)}/reports/hub`">{{ t('reports_all', 'Tất cả báo cáo') }}</a></p>
        <ContentCard :title="t('filters', 'Bộ lọc')" class="mb-3">
            <p class="text-muted">{{ t('team_cashflow_filter_scope') }}</p>
            <form class="row g-3 align-items-end" @submit.prevent="applyCashflow">
                <div class="col-md-3"><FormField id="team-report-date-from" :label="t('date_from', 'Từ ngày')" :error="form.errors.date_from"><input id="team-report-date-from" v-model="form.date_from" class="form-control" type="date"></FormField></div>
                <div class="col-md-3"><FormField id="team-report-date-to" :label="t('date_to', 'Đến ngày')" :error="form.errors.date_to"><input id="team-report-date-to" v-model="form.date_to" class="form-control" type="date"></FormField></div>
                <div class="col-md-auto d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters', 'Áp dụng bộ lọc') }}</button><a v-if="can_export_cashflow" :href="exportUrl" class="btn btn-outline-primary">{{ t('team_cashflow_export') }}</a></div>
            </form>
        </ContentCard>
        <p v-if="team_currency_status" role="status" class="text-muted" data-testid="team-currency-status">{{ t(team_currency_status === 'unset' ? 'team_currency_unset' : 'currency_unknown') }}</p>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`team-report-summary-${currency}`">
            <div class="col-md-4"><MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" /></div>
            <div class="col-md-4"><MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :label="t('net_total', 'Chênh lệch')" :value="totals.net_total" :currency="currency" tone="info" signed /></div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md-4"><MetricCard :label="t('upcoming_income', 'Thu dự kiến')" :value="totals.upcoming_income_total" :currency="currency" /></div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md-4"><MetricCard :label="t('upcoming_expense', 'Chi dự kiến')" :value="totals.upcoming_expense_total" :currency="currency" /></div>
        </div>
        <ContentCard v-if="report_view === 'overview' && can_view_contributions" :title="t('team_contributions')" class="mb-3">
            <form class="row g-3 align-items-end mb-3" @submit.prevent="applyContributions">
                <div class="col-md-3"><FormField id="team-contribution-date-from" :label="t('date_from')" :error="contributionForm.errors.contribution_date_from"><input id="team-contribution-date-from" v-model="contributionForm.contribution_date_from" class="form-control" type="date"></FormField></div>
                <div class="col-md-3"><FormField id="team-contribution-date-to" :label="t('date_to')" :error="contributionForm.errors.contribution_date_to"><input id="team-contribution-date-to" v-model="contributionForm.contribution_date_to" class="form-control" type="date"></FormField></div>
                <div class="col-md-3"><FormField id="team-contribution-status" :label="t('status')" :error="contributionForm.errors.contribution_status"><select id="team-contribution-status" v-model="contributionForm.contribution_status" class="form-select"><option value="">{{ t('all') }}</option><option value="pending_confirmation">{{ t('team_contribution_status_pending') }}</option><option value="confirmed">{{ t('team_contribution_status_confirmed') }}</option><option value="rejected">{{ t('team_contribution_status_rejected') }}</option></select></FormField></div>
                <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters') }}</button><a v-if="can_export_contributions" :href="contributionExportUrl" class="btn btn-outline-primary">{{ t('team_contribution_export') }}</a></div>
            </form>
            <div v-for="(totals, currency) in contribution_summary_by_currency" :key="currency" class="row g-3" :data-testid="`team-report-contributions-${currency}`">
                <div class="col-md-4"><MetricCard :label="t('team_contribution_status_pending')" :value="totals.pending_amount" :currency="currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('team_contribution_status_confirmed')" :value="totals.confirmed_amount" :currency="currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('team_contribution_status_rejected')" :value="totals.rejected_amount" :currency="currency" /></div>
            </div>
            <EmptyState v-if="!Object.keys(contribution_summary_by_currency).length && !unknown_contribution_currency_count" :title="t('team_contribution_report_empty')" />
        </ContentCard>
        <div v-if="report_view === 'overview' && unknown_contribution_currency_count" class="alert alert-warning" role="status">{{ t('team_contributions_unknown_currency') }}</div>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('team_report_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào báo cáo.') }}</div>
        <div v-if="report_view === 'overview' && debt_summary_unavailable" class="alert alert-warning" role="status">{{ t('team_report_debt_currency_unavailable', 'Chưa thể đối chiếu công nợ; hãy kiểm tra từng khoản quyết toán.') }}</div>
        <ContentCard v-if="report_view === 'overview' && debt_summary" :title="t('team_debt_visible', 'Công nợ trong phạm vi được xem')" class="mb-3" data-testid="team-report-debt">
            <p>{{ t('team_debt_as_of') }}: {{ debtAsOfText }}</p>
            <p v-if="can_export_debt"><a :href="`${reportPath}/debt/export`" class="btn btn-outline-primary">{{ t('team_debt_export') }}</a></p>
            <div class="row g-3">
                <div class="col-md-4"><MetricCard :label="t('amount_due', 'Phải trả')" :value="debt_summary.due" :currency="debt_summary.currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('amount_paid', 'Đã xác nhận')" :value="debt_summary.paid" :currency="debt_summary.currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('remaining', 'Còn lại')" :value="debt_summary.remaining" :currency="debt_summary.currency" /></div>
            </div>
        </ContentCard>
        <ContentCard v-if="['overview', 'categories'].includes(report_view)" :title="t('cashflow_by_category', 'Dòng tiền theo phân loại')" flush>
            <div v-if="category_rows.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>{{ t('category', 'Hạng mục') }}</th><th class="text-end">{{ t('income', 'Thu') }}</th><th class="text-end">{{ t('expense', 'Chi') }}</th><th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th><th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th><th class="text-end">{{ t('transactions', 'Giao dịch') }}</th></tr></thead>
                    <tbody><tr v-for="row in category_rows" :key="`${row.sub_category_id}-${row.currency}`"><td>{{ row.category }} / {{ row.sub_category }} <a v-if="can_view_transactions" :href="teamReportDrilldown(team.code, filters, { subCategoryId: row.sub_category_id, currency: row.currency })">{{ t('report_drilldown_view') }}</a></td><td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td><td class="text-end">{{ row.transaction_count }}</td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_report', 'Chưa có dữ liệu báo cáo')" />
        </ContentCard>
        <ContentCard v-if="trends.length && ['overview', 'income-vs-expense'].includes(report_view)" :title="t('monthly_cashflow_trend', 'Xu hướng thu chi thực tế')" :subtitle="t('personal_actual_trend_help')" class="mt-3" data-testid="team-monthly-trend">
            <div v-for="trend in trends" :key="trend.currency">
                <p v-if="trends.length > 1" class="fw-semibold">{{ trend.currency }}</p>
                <CashflowTrendChart v-if="trend.safe" :currency="trend.currency" :rows="trend.rows" />
                <p v-else class="text-muted" role="status">{{ t('personal_chart_precision') }} <a :href="monthlyUrl">{{ t('reports_hub_monthly') }}</a></p>
            </div>
        </ContentCard>
        <ContentCard v-else-if="report_view === 'income-vs-expense'" :title="t('monthly_cashflow_trend')" class="mt-3"><EmptyState :title="t('empty_report')" /></ContentCard>
        <ContentCard v-if="['overview', 'monthly'].includes(report_view)" :title="t('reports_monthly', 'Báo cáo theo tháng')" class="mt-3" flush>
            <div v-if="monthly_rows.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-report-months">
                    <thead><tr><th>{{ t('month', 'Tháng') }}</th><th class="text-end">{{ t('total_income', 'Tổng thu') }}</th><th class="text-end">{{ t('total_expense', 'Tổng chi') }}</th><th class="text-end">{{ t('net_total', 'Chênh lệch') }}</th><th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th><th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th></tr></thead>
                    <tbody><tr v-for="row in monthly_rows" :key="`${row.month}-${row.currency}`"><td>{{ row.month }} <a v-if="can_view_transactions" :href="teamReportDrilldown(team.code, filters, { month: row.month, currency: row.currency })">{{ t('report_drilldown_view') }}</a></td><td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.net_total" :currency="row.currency" signed /></td><td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_report', 'Chưa có dữ liệu báo cáo')" />
        </ContentCard>
        <ContentCard v-if="report_view === 'overview' && can_view_transactions" class="mt-3" :title="t('recent_transactions', 'Giao dịch gần đây')" flush>
            <div v-if="recent_transactions.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-report-transactions">
                    <thead><tr><th>{{ t('date', 'Ngày') }}</th><th>{{ t('name', 'Tên') }}</th><th>{{ t('type', 'Loại') }}</th><th class="text-end">{{ t('amount', 'Số tiền') }}</th></tr></thead>
                    <tbody><tr v-for="transaction in recent_transactions" :key="transaction.id"><td>{{ transaction.transaction_date }}</td><td>{{ transaction.name }}</td><td>{{ t(transaction.type, transaction.type) }}</td><td class="text-end"><MoneyText :amount="transaction.amount" :currency="transaction.currency" /></td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_transactions', 'Chưa có giao dịch')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
