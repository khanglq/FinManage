<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import { useI18nText } from '../../i18n';

defineProps({
    rows: { type: Array, default: () => [] },
    summary: { type: Object, default: null },
    summary_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
});
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('personal_reports', 'Báo cáo cá nhân')" :subtitle="t('personal_reports_subtitle', 'Báo cáo vận hành trên dữ liệu cá nhân của bạn')">
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`personal-report-summary-${currency}`">
            <div class="col-md-6">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" />
            </div>
            <div class="col-md-6">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" />
            </div>
        </div>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>

        <ContentCard :title="t('category_report', 'Báo cáo theo phân loại')" flush>
            <div v-if="rows.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ t('category', 'Hạng mục') }}</th>
                            <th>{{ t('sub_category', 'Phân loại') }}</th>
                            <th class="text-end">{{ t('total_income', 'Tổng thu') }}</th>
                            <th class="text-end">{{ t('total_expense', 'Tổng chi') }}</th>
                            <th class="text-end">{{ t('transactions', 'Giao dịch') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="`${row.sub_category_id}-${row.currency}`">
                            <td>{{ row.category }}</td>
                            <td>{{ row.sub_category }}</td>
                            <td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td>
                            <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
                            <td class="text-end">{{ row.transaction_count }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_report', 'Chưa có dữ liệu báo cáo cá nhân')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
