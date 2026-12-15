<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ReportTabs from '../../Components/ReportTabs.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { sumReportAmounts, subtractReportAmounts } from './reportMoneyMath';

const props = defineProps({ year: Number, months: Array, currency: String, currency_error: Boolean, reportBasePath: { type: String, default: '/reports' } });
const { t } = useI18nText();
const { can } = usePermissions();
const totalIncome = computed(() => sumReportAmounts(props.months.map((month) => month.income)));
const totalExpense = computed(() => sumReportAmounts(props.months.map((month) => month.expense)));
const totalBalance = computed(() => subtractReportAmounts(totalIncome.value, totalExpense.value));
const exportUrl = computed(() => `${props.reportBasePath}/export/income-vs-expense?year=${props.year}`);
const copyText = computed(() => props.months.map((month) => [
    month.month,
    month.income,
    month.expense,
    month.balance,
].join('\t')).join('\n'));

function changeYear(event) {
    router.get(`${props.reportBasePath}/income-vs-expense`, { year: event.target.value }, { preserveState: true, replace: true });
}
</script>

<template>
    <AuthenticatedLayout :title="t('reports_income_expense', 'So sánh thu và chi')" :subtitle="t('reports_income_expense_subtitle', 'Tổng quan dòng tiền năm :year').replace(':year', year)">
        <template #actions>
            <input class="form-control form-control-sm year-input" type="number" :value="year" min="2000" max="2100" :aria-label="t('report_year', 'Năm báo cáo')" @change="changeYear">
            <ExportActions v-if="can('reports.export') && !currency_error" :csv-url="exportUrl" :copy-text="copyText" />
        </template>

        <ReportTabs :base-path="reportBasePath" />

        <p v-if="currency_error" class="alert alert-warning" role="status">{{ t('report_currency_mixed_unsupported') }}</p>
        <div v-if="!currency_error" class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('total_income', 'Tổng thu')" :value="totalIncome" tone="success" /></div>
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('total_expense', 'Tổng chi')" :value="totalExpense" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :currency="currency" :label="t('balance_delta', 'Chênh lệch')" :value="totalBalance" tone="info" signed /></div>
        </div>

        <ContentCard v-if="!currency_error" :title="t('year_trend', 'Xu hướng năm')" :subtitle="t('year_trend_subtitle', 'Đường thu và chi theo từng tháng')" class="mb-3">
            <CashflowTrendChart :currency="currency" :rows="months" :height="340" />
        </ContentCard>

        <ContentCard v-if="!currency_error" :title="t('monthly_details', 'Chi tiết theo tháng')" flush>
            <DataTableShell :empty="months.length === 0">
                <thead>
                    <tr>
                        <th>{{ t('month', 'Tháng') }}</th>
                        <th class="text-end">{{ t('income', 'Thu') }}</th>
                        <th class="text-end">{{ t('expense', 'Chi') }}</th>
                        <th class="text-end">{{ t('balance_delta', 'Chênh lệch') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="month in months" :key="month.month">
                        <td>{{ t('month_number', 'Tháng :month').replace(':month', month.month) }}</td>
                        <td class="text-end"><MoneyText :currency="currency" :amount="month.income" /></td>
                        <td class="text-end"><MoneyText :currency="currency" :amount="month.expense" /></td>
                        <td class="text-end"><MoneyText :currency="currency" :amount="month.balance" signed /></td>
                    </tr>
                </tbody>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>
