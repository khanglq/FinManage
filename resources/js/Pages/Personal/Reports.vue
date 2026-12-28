<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import FormField from '../../Components/Form/FormField.vue';
import { monthlyCashflowTrends } from '../Reports/monthlyCashflowTrend.js';
import { personalReportDrilldown } from '../Reports/reportDrilldown.js';
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    summary: { type: Object, default: null },
    summary_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    filters: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    monthly_rows: { type: Array, default: () => [] },
    report_view: { type: String, default: 'overview' },
});
const { t } = useI18nText();
const viewTitle = computed(() => ({ monthly: t('reports_hub_monthly'), 'income-vs-expense': t('reports_hub_income_vs_expense'), categories: t('category_report') }[props.report_view] || t('personal_reports')));
const reportUrl = computed(() => props.report_view === 'overview' ? '/personal/finance/reports' : `/personal/finance/reports/analysis/${props.report_view}`);
const trends = computed(() => monthlyCashflowTrends(props.monthly_rows));
const filterForm = useForm({
    date_from: props.filters.date_from || '', date_to: props.filters.date_to || '',
    type: props.filters.type || '', account_id: props.filters.account_id || '',
    sub_category_id: props.filters.sub_category_id || '',
});
function applyFilters() {
    filterForm.get(reportUrl.value, { preserveState: true, preserveScroll: true });
}
const exportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    if (props.report_view === 'income-vs-expense') query.set('only_actual', '1');
    return `/personal/finance/reports/export${query.size ? `?${query}` : ''}`;
});
const monthlyUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    return `/personal/finance/reports/analysis/monthly${query.size ? `?${query}` : ''}`;
});
</script>

<template>
    <AuthenticatedLayout :title="viewTitle" :subtitle="t('personal_reports_subtitle', 'Báo cáo vận hành trên dữ liệu cá nhân của bạn')">
        <p><a href="/personal/finance/reports/hub">{{ t('reports_all', 'Tất cả báo cáo') }}</a></p>
        <ContentCard :title="t('filters', 'Bộ lọc')" class="mb-3">
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="personal-report-from" :label="t('date_from', 'Từ ngày')" :error="filterForm.errors.date_from"><input id="personal-report-from" v-model="filterForm.date_from" type="date" class="form-control"></FormField></div>
                <div class="col-md-3"><FormField id="personal-report-to" :label="t('date_to', 'Đến ngày')" :error="filterForm.errors.date_to"><input id="personal-report-to" v-model="filterForm.date_to" type="date" class="form-control"></FormField></div>
                <div class="col-md-2"><FormField id="personal-report-type" :label="t('type', 'Loại')" :error="filterForm.errors.type"><select id="personal-report-type" v-model="filterForm.type" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option value="income">{{ t('income', 'Thu') }}</option><option value="expense">{{ t('expense', 'Chi') }}</option></select></FormField></div>
                <div class="col-md-2"><FormField id="personal-report-account" :label="t('account', 'Tài khoản')" :error="filterForm.errors.account_id"><select id="personal-report-account" v-model="filterForm.account_id" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="account in accounts" :key="account.id" :value="account.id">{{ account.name }}</option></select></FormField></div>
                <div class="col-md-2"><FormField id="personal-report-category" :label="t('sub_category', 'Phân loại')" :error="filterForm.errors.sub_category_id"><select id="personal-report-category" v-model="filterForm.sub_category_id" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="category in sub_categories" :key="category.id" :value="category.id">{{ category.category?.name }} / {{ category.name }}</option></select></FormField></div>
                <div class="col-12 d-flex gap-2"><button type="submit" class="btn btn-primary">{{ t('apply_filters', 'Áp dụng bộ lọc') }}</button><a :href="exportUrl" class="btn btn-outline-primary">{{ t('export_transactions_csv', 'Xuất CSV giao dịch') }}</a></div>
            </form>
        </ContentCard>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`personal-report-summary-${currency}`">
            <div class="col-md">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" />
            </div>
            <div class="col-md">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" />
            </div>
            <div class="col-md"><MetricCard :label="t('net_total', 'Chênh lệch')" :value="totals.net_total" :currency="currency" tone="info" signed /></div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md"><MetricCard :label="t('upcoming_income', 'Thu dự kiến')" :value="totals.upcoming_income_total" :currency="currency" /></div>
            <div v-if="report_view !== 'income-vs-expense'" class="col-md"><MetricCard :label="t('upcoming_expense', 'Chi dự kiến')" :value="totals.upcoming_expense_total" :currency="currency" /></div>
        </div>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>

        <ContentCard v-if="['overview', 'categories'].includes(report_view)" :title="t('category_report', 'Báo cáo theo phân loại')" flush>
            <div v-if="rows.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ t('category', 'Hạng mục') }}</th>
                            <th>{{ t('sub_category', 'Phân loại') }}</th>
                            <th class="text-end">{{ t('total_income', 'Tổng thu') }}</th>
                            <th class="text-end">{{ t('total_expense', 'Tổng chi') }}</th>
                            <th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th>
                            <th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th>
                            <th class="text-end">{{ t('transactions', 'Giao dịch') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="`${row.sub_category_id}-${row.currency}`">
                            <td>{{ row.category }}</td>
                            <td>{{ row.sub_category }} <a :href="personalReportDrilldown(filters, { subCategoryId: row.sub_category_id, currency: row.currency })">{{ t('report_drilldown_view', 'Xem giao dịch') }}</a></td>
                            <td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td>
                            <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
                            <td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td>
                            <td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td>
                            <td class="text-end">{{ row.transaction_count }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_report', 'Chưa có dữ liệu báo cáo cá nhân')" />
        </ContentCard>
        <ContentCard v-if="trends.length && ['overview', 'income-vs-expense'].includes(report_view)" :title="t('monthly_cashflow_trend', 'Xu hướng thu chi thực tế')" :subtitle="t('personal_actual_trend_help', 'Chỉ gồm giao dịch đã ghi sổ.')" class="mt-3" data-testid="personal-monthly-trend">
            <div v-for="trend in trends" :key="trend.currency">
                <p v-if="trends.length > 1" class="fw-semibold">{{ trend.currency }}</p>
                <CashflowTrendChart v-if="trend.safe" :currency="trend.currency" :rows="trend.rows" />
                <p v-else class="text-muted" role="status">{{ t('personal_chart_precision', 'Số tiền quá lớn để hiển thị chính xác trên biểu đồ.') }} <a :href="monthlyUrl">{{ t('reports_hub_monthly') }}</a></p>
            </div>
        </ContentCard>
        <ContentCard v-else-if="report_view === 'income-vs-expense'" :title="t('monthly_cashflow_trend')" class="mt-3">
            <EmptyState :title="t('empty_personal_report')" />
        </ContentCard>
        <ContentCard v-if="['overview', 'monthly'].includes(report_view)" :title="t('reports_monthly', 'Báo cáo theo tháng')" class="mt-3" flush>
            <div v-if="monthly_rows.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="personal-report-months">
                    <thead><tr><th>{{ t('month', 'Tháng') }}</th><th class="text-end">{{ t('total_income', 'Tổng thu') }}</th><th class="text-end">{{ t('total_expense', 'Tổng chi') }}</th><th class="text-end">{{ t('net_total', 'Chênh lệch') }}</th><th class="text-end">{{ t('upcoming_income', 'Thu dự kiến') }}</th><th class="text-end">{{ t('upcoming_expense', 'Chi dự kiến') }}</th></tr></thead>
                    <tbody><tr v-for="row in monthly_rows" :key="`${row.month}-${row.currency}`"><td>{{ row.month }} <a :href="personalReportDrilldown(filters, { month: row.month, currency: row.currency })">{{ t('report_drilldown_view', 'Xem giao dịch') }}</a></td><td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.net_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.upcoming_expense_total" :currency="row.currency" /></td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_report', 'Chưa có dữ liệu báo cáo cá nhân')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
