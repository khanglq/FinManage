<script setup>
import { computed, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { FolderTree, ReceiptText, Scale } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MoneyText from '../../Components/MoneyText.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    mode: { type: String, default: 'all_common_classified' },
    rows: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    totals_by_currency: { type: Object, default: () => ({}) },
    scope_options: { type: Array, default: () => [] },
    reportBasePath: { type: String, default: '/reports' },
});
const { t } = useI18nText();
const { can } = usePermissions();
const page = usePage();
const selectedScope = ref(props.mode);
const summaryGroups = computed(() => Object.keys(props.totals_by_currency).length ? props.totals_by_currency : { [page.props.app?.currency || 'VND']: props.totals });
const scopeOptions = computed(() => props.scope_options.map((option) => ({
    value: option.value,
    label: t(option.label_key, option.value),
})));

watch(selectedScope, (scope) => {
    router.get(`${props.reportBasePath}/categories`, { scope }, { preserveState: true, preserveScroll: true });
});
</script>

<template>
    <AuthenticatedLayout :title="t('common_category_report', 'Báo cáo Common category')" :subtitle="t('common_category_report_subtitle', 'Tổng hợp theo Common category, có thể bao gồm project records được phép')">
        <template #actions><ExportActions v-if="can('reports.export')" :csv-url="`${reportBasePath}/export/categories?scope=${encodeURIComponent(selectedScope)}`" /></template>
        <p v-if="totals_by_currency.UNKNOWN?.income_total === null" class="alert alert-warning" role="status">{{ t('unknown_currency_totals_unavailable') }}</p>
        <div v-for="(currencyTotals, currency) in summaryGroups" :key="currency" class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('income', 'Thu')" :value="currencyTotals.income_total ?? '—'" :money="currencyTotals.income_total !== null" :currency="currency" tone="success" :icon="ReceiptText" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('expense', 'Chi')" :value="currencyTotals.expense_total ?? '—'" :money="currencyTotals.expense_total !== null" :currency="currency" tone="danger" :icon="ReceiptText" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('net_total', 'Chênh lệch')" :value="currencyTotals.net_total ?? '—'" :money="currencyTotals.net_total !== null" :currency="currency" tone="info" :icon="Scale" signed />
            </div>
        </div>

        <ContentCard :title="t('common_category_breakdown', 'Phân tích Common category')" :subtitle="t('common_category_report_scope_help', 'Project transaction vẫn thuộc project; scope này chỉ quyết định report có bao gồm project records đã được phân quyền hay không.')" flush>
            <template #actions>
                <div class="report-scope-control">
                    <FormField id="common-category-report-scope" :label="t('scope', 'Phạm vi')">
                        <AppSelect id="common-category-report-scope" v-model="selectedScope" :options="scopeOptions" testid="common-category-report-scope-select" />
                    </FormField>
                </div>
            </template>

            <DataTableShell :empty="rows.length === 0">
                <thead>
                    <tr>
                        <th>{{ t('category', 'Hạng mục') }}</th>
                        <th>{{ t('sub_category', 'Hạng mục con') }}</th>
                        <th class="text-end">{{ t('income', 'Thu') }}</th>
                        <th class="text-end">{{ t('expense', 'Chi') }}</th>
                        <th class="text-end">{{ t('transactions', 'Giao dịch') }}</th>
                        <th>{{ t('projects', 'Dự án') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.row_key">
                        <td class="fw-semibold">
                            <span class="d-inline-flex align-items-center gap-2">
                                <FolderTree :size="16" />
                                {{ row.category || '—' }}
                            </span>
                        </td>
                        <td>{{ row.sub_category || '—' }}</td>
                        <td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td>
                        <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
                        <td class="text-end">{{ row.transactions_count }}</td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                <StatusBadge v-if="row.global_transactions_count > 0" tone="neutral">{{ t('organization_direct_label', 'Organization') }}</StatusBadge>
                                <StatusBadge v-for="project in row.projects" :key="project.id" tone="info">
                                    {{ project.code || project.name }}
                                </StatusBadge>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_common_category_report', 'Chưa có dữ liệu Common category trong scope này')" />
                </template>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>

<style scoped>
.report-scope-control {
    min-width: 15rem;
}
</style>
