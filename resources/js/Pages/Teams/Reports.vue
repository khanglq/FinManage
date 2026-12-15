<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import { useI18nText } from '../../i18n';

defineProps({
    team: { type: Object, required: true },
    summary: { type: Object, default: null },
    summary_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    debt_summary: { type: Object, default: null },
    debt_summary_unavailable: { type: Boolean, default: false },
    category_rows: { type: Array, default: () => [] },
    recent_transactions: { type: Array, default: () => [] },
});
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('team_reports', 'Báo cáo đội nhóm')" :subtitle="team.name">
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`team-report-summary-${currency}`">
            <div class="col-md-4"><MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" /></div>
            <div class="col-md-4"><MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :label="t('net_total', 'Chênh lệch')" :value="totals.net_total" :currency="currency" tone="info" signed /></div>
        </div>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('team_report_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào báo cáo.') }}</div>
        <div v-if="debt_summary_unavailable" class="alert alert-warning" role="status">{{ t('team_report_debt_currency_unavailable', 'Chưa thể đối chiếu công nợ; hãy kiểm tra từng khoản quyết toán.') }}</div>
        <ContentCard v-if="debt_summary" :title="t('team_debt_visible', 'Công nợ trong phạm vi được xem')" class="mb-3" data-testid="team-report-debt">
            <div class="row g-3">
                <div class="col-md-4"><MetricCard :label="t('amount_due', 'Phải trả')" :value="debt_summary.due" :currency="debt_summary.currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('amount_paid', 'Đã xác nhận')" :value="debt_summary.paid" :currency="debt_summary.currency" /></div>
                <div class="col-md-4"><MetricCard :label="t('remaining', 'Còn lại')" :value="debt_summary.remaining" :currency="debt_summary.currency" /></div>
            </div>
        </ContentCard>
        <ContentCard :title="t('cashflow_by_category', 'Dòng tiền theo phân loại')" flush>
            <div v-if="category_rows.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>{{ t('category', 'Hạng mục') }}</th><th class="text-end">{{ t('income', 'Thu') }}</th><th class="text-end">{{ t('expense', 'Chi') }}</th><th class="text-end">{{ t('transactions', 'Giao dịch') }}</th></tr></thead>
                    <tbody><tr v-for="row in category_rows" :key="`${row.sub_category_id}-${row.currency}`"><td>{{ row.category }} / {{ row.sub_category }}</td><td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td><td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td><td class="text-end">{{ row.transaction_count }}</td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_report', 'Chưa có dữ liệu báo cáo')" />
        </ContentCard>
        <ContentCard class="mt-3" :title="t('recent_transactions', 'Giao dịch gần đây')" flush>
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
