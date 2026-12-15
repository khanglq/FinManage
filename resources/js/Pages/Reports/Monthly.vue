<script setup>
import { computed, reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ReportTabs from '../../Components/ReportTabs.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import FilterBar from '../../Components/Ui/FilterBar.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { sumReportAmounts } from './reportMoneyMath';

const props = defineProps({ year: Number, type: String, rows: Array, currency: String, currency_error: Boolean, reportBasePath: { type: String, default: '/reports' } });
const { t } = useI18nText();
const { can } = usePermissions();
const filters = reactive({ year: props.year, type: props.type || '' });
const typeOptions = computed(() => [
    { value: '', label: t('income_and_expense', 'Thu và chi') },
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
]);
const monthLabels = ['T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12'];
const grandTotal = computed(() => sumReportAmounts(props.rows.map((row) => row.total)));
const incomeTotal = computed(() => sumReportAmounts(props.rows.filter((row) => row.type === 'income').map((row) => row.total)));
const expenseTotal = computed(() => sumReportAmounts(props.rows.filter((row) => row.type === 'expense').map((row) => row.total)));
const exportUrl = computed(() => `${props.reportBasePath}/export/monthly?year=${filters.year}&type=${filters.type || ''}`);
const copyText = computed(() => props.rows.map((row) => [
    row.type,
    row.category,
    ...Array.from({ length: 12 }, (_, index) => row.months[index + 1]),
    row.total,
].join('\t')).join('\n'));

function filter() {
    router.get(`${props.reportBasePath}/monthly`, filters, { preserveState: true, replace: true });
}

function resetFilters() {
    filters.year = new Date().getFullYear();
    filters.type = '';

    router.get(`${props.reportBasePath}/monthly`, {}, { preserveState: true, replace: true });
}
</script>

<template>
    <AuthenticatedLayout :title="t('reports_monthly', 'Báo cáo theo tháng')" :subtitle="t('reports_monthly_subtitle', 'Tổng hợp theo hạng mục trong năm :year').replace(':year', year)">
        <template #actions>
            <ExportActions v-if="can('reports.export') && !currency_error" :csv-url="exportUrl" :copy-text="copyText" />
        </template>
        <ReportTabs :base-path="reportBasePath" />

        <p v-if="currency_error" class="alert alert-warning" role="status">{{ t('report_currency_mixed_unsupported') }}</p>
        <div v-if="!currency_error" class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('total_income', 'Tổng thu')" :value="incomeTotal" tone="success" /></div>
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('total_expense', 'Tổng chi')" :value="expenseTotal" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('visible_total', 'Tổng hiển thị')" :value="grandTotal" tone="neutral" /></div>
        </div>

        <ContentCard :title="t('filters', 'Bộ lọc')" class="mb-3">
            <FilterBar dense @submit.prevent="filter">
                <div>
                    <label class="form-label small" for="monthly-year">{{ t('year', 'Năm') }}</label>
                    <input id="monthly-year" v-model="filters.year" class="form-control year-input" type="number" min="2000" max="2100">
                </div>
                <div>
                    <label class="form-label small" for="monthly-type">{{ t('type', 'Loại') }}</label>
                    <AppSelect
                        id="monthly-type"
                        v-model="filters.type"
                        :options="typeOptions"
                        :placeholder="t('type', 'Loại')"
                        testid="monthly-type-select"
                    />
                </div>
                <template #actions>
                    <button class="btn btn-outline-primary">{{ t('view', 'Xem') }}</button>
                    <button class="btn btn-light" type="button" @click="resetFilters">{{ t('clear_filters', 'Xóa lọc') }}</button>
                </template>
            </FilterBar>
        </ContentCard>

        <ContentCard v-if="!currency_error" :title="t('summary_table', 'Bảng tổng hợp')" flush>
            <DataTableShell :empty="rows.length === 0" table-class="monthly-report-table">
                <thead>
                    <tr>
                        <th>{{ t('type', 'Loại') }}</th>
                        <th>{{ t('category', 'Hạng mục') }}</th>
                        <th v-for="label in monthLabels" :key="label" class="text-end">{{ label }}</th>
                        <th class="text-end">{{ t('total', 'Tổng') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="`${row.type}-${row.category}`">
                        <td>{{ row.type === 'income' ? t('income', 'Thu') : t('expense', 'Chi') }}</td>
                        <td>{{ row.category }}</td>
                        <td v-for="month in 12" :key="month" class="text-end"><MoneyText :currency="currency" :amount="row.months[month]" /></td>
                        <td class="text-end fw-semibold"><MoneyText :currency="currency" :amount="row.total" /></td>
                    </tr>
                </tbody>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>
