<script setup>
import { FolderKanban, ReceiptText, Scale } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

defineProps({
    project: { type: Object, required: true },
    summary: { type: Object, default: null },
    unknown_currency_count: { type: Number, default: 0 },
    summary_by_currency: { type: Object, default: () => ({}) },
    project_category_rows: { type: Array, default: () => [] },
});
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('project_reports', 'Báo cáo project')" :subtitle="project.name">
        <p v-if="unknown_currency_count" role="status" class="alert alert-warning">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</p>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`project-report-summary-${currency}`">
            <div class="col-md-3">
                <MetricCard :label="t('income', 'Thu')" :value="totals.income_total" :currency="currency" tone="success" :icon="ReceiptText" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('expense', 'Chi')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ReceiptText" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('net_total', 'Chênh lệch')" :value="totals.net_total" :currency="currency" tone="info" :icon="Scale" signed />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('transactions', 'Giao dịch')" :value="totals.transactions_count" tone="neutral" :icon="FolderKanban" :money="false" />
            </div>
        </div>

        <div class="row g-3">
            <div class="col-12">
                <ContentCard :title="t('project_category_breakdown', 'Phân tích Project category')" :subtitle="t('project_report_project_category_help', 'Chỉ tính Project category của project hiện tại')" flush>
                    <DataTableShell :empty="project_category_rows.length === 0">
                        <thead>
                            <tr>
                                <th>{{ t('category', 'Hạng mục') }}</th>
                                <th>{{ t('sub_category', 'Hạng mục con') }}</th>
                                <th class="text-end">{{ t('expense', 'Chi') }}</th>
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
                                <td>{{ row.sub_category || '—' }}</td>
                                <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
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
    </AuthenticatedLayout>
</template>
