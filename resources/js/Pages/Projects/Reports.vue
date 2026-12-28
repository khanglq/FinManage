<script setup>
import { FolderKanban, ReceiptText, Scale } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import FormField from '../../Components/Form/FormField.vue';
import { monthlyCashflowTrends } from '../Reports/monthlyCashflowTrend.js';
import { projectReportDrilldown } from '../Reports/reportDrilldown.js';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    project: { type: Object, required: true },
    summary: { type: Object, default: null },
    unknown_currency_count: { type: Number, default: 0 },
    summary_by_currency: { type: Object, default: () => ({}) },
    project_category_rows: { type: Array, default: () => [] },
    monthly_rows: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    can_export: { type: Boolean, default: false },
    can_view_transactions: { type: Boolean, default: false },
    report_view: { type: String, default: 'overview' },
});
const { t } = useI18nText();
const reportBase = computed(() => `/projects/${encodeURIComponent(props.project.code)}/reports`);
const viewTitle = computed(() => ({ monthly: t('reports_hub_monthly'), 'income-vs-expense': t('reports_hub_income_vs_expense'), categories: t('category_report') }[props.report_view] || t('project_reports')));
const trends = computed(() => monthlyCashflowTrends(props.monthly_rows));
const filterForm = useForm({ date_from: props.filters.date_from || '', date_to: props.filters.date_to || '',
    type: props.filters.type || '', account_id: props.filters.account_id || '', sub_category_id: props.filters.sub_category_id || '' });
function applyFilters() {
    filterForm.get(props.report_view === 'overview' ? reportBase.value : `${reportBase.value}/analysis/${props.report_view}`, { preserveState: true, preserveScroll: true });
}
const exportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    if (['monthly', 'income-vs-expense'].includes(props.report_view)) query.set('report_section', props.report_view);
    return `${reportBase.value}/export${query.size ? `?${query}` : ''}`;
});
const monthlyUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    return `${reportBase.value}/analysis/monthly${query.size ? `?${query}` : ''}`;
});
</script>

<template>
    <AuthenticatedLayout :title="viewTitle" :subtitle="project.name">
        <p><a :href="`/projects/${encodeURIComponent(project.code)}/reports/hub`">{{ t('reports_all', 'Tất cả báo cáo') }}</a></p>
        <ContentCard :title="t('filters', 'Bộ lọc')" class="mb-3">
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3">
                    <FormField id="project-report-date-from" :label="t('date_from', 'Từ ngày')" :error="filterForm.errors.date_from">
                        <input id="project-report-date-from" v-model="filterForm.date_from" class="form-control" type="date">
                    </FormField>
                </div>
                <div class="col-md-3">
                    <FormField id="project-report-date-to" :label="t('date_to', 'Đến ngày')" :error="filterForm.errors.date_to">
                        <input id="project-report-date-to" v-model="filterForm.date_to" class="form-control" type="date">
                    </FormField>
                </div>
                <div class="col-md-2"><FormField id="project-report-type" :label="t('type', 'Loại')" :error="filterForm.errors.type"><select id="project-report-type" v-model="filterForm.type" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option value="income">{{ t('income', 'Thu') }}</option><option value="expense">{{ t('expense', 'Chi') }}</option></select></FormField></div>
                <div v-if="accounts.length" class="col-md-2"><FormField id="project-report-account" :label="t('account', 'Tài khoản')" :error="filterForm.errors.account_id"><select id="project-report-account" v-model="filterForm.account_id" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option></select></FormField></div>
                <div class="col-md-2"><FormField id="project-report-category" :label="t('sub_category', 'Phân loại')" :error="filterForm.errors.sub_category_id"><select id="project-report-category" v-model="filterForm.sub_category_id" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="category in sub_categories" :key="category.id" :value="category.id">{{ category.display_name }}</option></select></FormField></div>
                <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters', 'Áp dụng bộ lọc') }}</button><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv', 'Xuất CSV') }}</a></div>
            </form>
        </ContentCard>
        <p v-if="unknown_currency_count" role="status" class="alert alert-warning">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</p>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`project-report-summary-${currency}`">
            <div class="col-md">
                <MetricCard :label="t('income', 'Thu')" :value="totals.income_total" :currency="currency" tone="success" :icon="ReceiptText" />
            </div>
            <div class="col-md">
                <MetricCard :label="t('expense', 'Chi')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ReceiptText" />
            </div>
            <div class="col-md">
                <MetricCard :label="t('net_total', 'Chênh lệch')" :value="totals.net_total" :currency="currency" tone="info" :icon="Scale" signed />
            </div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md"><MetricCard :label="t('upcoming_income', 'Thu dự kiến')" :value="totals.upcoming_income_total" :currency="currency" /></div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md"><MetricCard :label="t('upcoming_expense', 'Chi dự kiến')" :value="totals.upcoming_expense_total" :currency="currency" /></div>
            <div class="col-md">
                <MetricCard :label="t('transactions', 'Giao dịch')" :value="totals.transactions_count" tone="neutral" :icon="FolderKanban" :money="false" />
            </div>
        </div>

        <div v-if="['overview', 'categories'].includes(report_view)" class="row g-3">
            <div class="col-12">
                <ContentCard :title="t('project_category_breakdown', 'Phân tích Project category')" :subtitle="t('project_report_project_category_help', 'Chỉ tính Project category của project hiện tại')" flush>
                    <DataTableShell :empty="project_category_rows.length === 0">
                        <thead>
                            <tr>
                                <th>{{ t('category', 'Hạng mục') }}</th>
                                <th>{{ t('sub_category', 'Hạng mục con') }}</th>
                                <th class="text-end">{{ t('income', 'Thu') }}</th>
                                <th class="text-end">{{ t('expense', 'Chi') }}</th>
                                <th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th>
                                <th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th>
                                <th class="text-end">{{ t('transactions', 'Giao dịch') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in project_category_rows" :key="`${row.sub_category_id}-${row.currency}`">
                                <td class="fw-semibold">
                                    <span class="d-inline-flex align-items-center gap-2">
                                        <FolderKanban :size="16" />
                                        {{ row.category || '—' }}
                                    </span>
                                </td>
                                <td>{{ row.sub_category || '—' }} <a v-if="can_view_transactions" :href="projectReportDrilldown(project.code, filters, { subCategoryId: row.sub_category_id, currency: row.currency })">{{ t('report_drilldown_view') }}</a></td>
                                <td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td>
                                <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
                                <td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td>
                                <td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td>
                                <td class="text-end">{{ row.transactions_count }}</td>
                            </tr>
                        </tbody>
                        <template #empty>
                            <EmptyState :title="t('empty_project_category_breakdown', 'Chưa có dữ liệu Project category')" />
                        </template>
                    </DataTableShell>
                </ContentCard>
            </div>
        </div>
        <ContentCard v-if="trends.length && ['overview', 'income-vs-expense'].includes(report_view)" :title="t('monthly_cashflow_trend', 'Xu hướng thu chi thực tế')" :subtitle="t('personal_actual_trend_help')" class="mt-3" data-testid="project-monthly-trend">
            <div v-for="trend in trends" :key="trend.currency">
                <p v-if="trends.length > 1" class="fw-semibold">{{ trend.currency }}</p>
                <CashflowTrendChart v-if="trend.safe" :currency="trend.currency" :rows="trend.rows" />
                <p v-else class="text-muted" role="status">{{ t('personal_chart_precision') }} <a :href="monthlyUrl">{{ t('reports_hub_monthly') }}</a></p>
            </div>
        </ContentCard>
        <ContentCard v-else-if="report_view === 'income-vs-expense'" :title="t('monthly_cashflow_trend')" class="mt-3"><EmptyState :title="t('empty_report')" /></ContentCard>
        <ContentCard v-if="['overview', 'monthly'].includes(report_view)" :title="t('reports_monthly', 'Báo cáo theo tháng')" class="mt-3" flush>
            <div v-if="monthly_rows.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="project-report-months">
                    <thead><tr><th>{{ t('month', 'Tháng') }}</th><th class="text-end">{{ t('total_income', 'Tổng thu') }}</th><th class="text-end">{{ t('total_expense', 'Tổng chi') }}</th><th class="text-end">{{ t('net_total', 'Chênh lệch') }}</th><th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th><th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th></tr></thead>
                    <tbody><tr v-for="row in monthly_rows" :key="`${row.month}-${row.currency}`"><td>{{ row.month }} <a v-if="can_view_transactions" :href="projectReportDrilldown(project.code, filters, { month: row.month, currency: row.currency })">{{ t('report_drilldown_view') }}</a></td><td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.net_total" :currency="row.currency" signed /></td><td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_report', 'Chưa có dữ liệu báo cáo')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
