<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { BarChart3, ReceiptText, Scale, X } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    organization: { type: Object, required: true },
    report: { type: Object, required: true },
    target_sub_categories: { type: Array, default: () => [] },
    can_override: { type: Boolean, default: false },
    can_export: { type: Boolean, default: false },
});
const { t } = useI18nText();
const filterForm = useForm({
    date_from: props.report.filters?.date_from || '',
    date_to: props.report.filters?.date_to || '',
    type: props.report.filters?.type || '',
    currency: '',
});
const overrideForms = ref({});
const targetOptions = computed(() => props.target_sub_categories.map((item) => ({
    value: String(item.id),
    label: item.display_name || item.name,
})));
const organizationRoutes = computed(() => props.organization.routes || {
    roll_up_report: '/organizations/default-organization/roll-up-report',
    transaction_category_overrides: '/organizations/default-organization/transaction-category-overrides',
});
const exportUrl = computed(() => {
    const params = new URLSearchParams(Object.entries(props.report.filters || {}).filter(([, value]) => value !== null && value !== ''));
    return `${organizationRoutes.value.roll_up_report}/export${params.size ? `?${params}` : ''}`;
});

function applyFilters() {
    filterForm.get(organizationRoutes.value.roll_up_report, {
        preserveState: true,
        preserveScroll: true,
    });
}

function overrideFormFor(transaction) {
    if (!overrideForms.value[transaction.id]) {
        overrideForms.value[transaction.id] = useForm({
            transaction_id: transaction.id,
            target_sub_category_id: transaction.target_sub_category_id ? String(transaction.target_sub_category_id) : '',
            reason: '',
        });
    }

    return overrideForms.value[transaction.id];
}

function saveOverride(transaction) {
    const form = overrideFormFor(transaction);
    form.post(organizationRoutes.value.transaction_category_overrides, {
        preserveScroll: true,
    });
}

function clearOverride(transaction) {
    router.delete(`${organizationRoutes.value.transaction_category_overrides}/${transaction.id}`, {
        data: { reason: overrideFormFor(transaction).reason },
        preserveScroll: true,
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('organization_rollup_report', 'Organization roll-up report')" :subtitle="organization.name">
        <template #actions><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></template>
        <p class="text-muted" data-testid="rollup-scope-notice">{{ t('rollup_authorized_scope_notice', 'Chỉ bao gồm dữ liệu trong phạm vi bạn được phép xem.') }}</p>
        <div v-for="(totals, currency) in report.totals_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`rollup-summary-${currency}`">
            <div class="col-md-3">
                <MetricCard :label="t('income', 'Income')" :value="totals.income_total" :currency="currency" tone="success" :icon="ReceiptText" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('expense', 'Expense')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="ReceiptText" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('net_total', 'Net')" :value="totals.net_total" :currency="currency" tone="info" :icon="Scale" signed />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('unmapped', 'Unmapped')" :value="totals.unmapped_transactions_count" tone="warning" :icon="BarChart3" :money="false" />
            </div>
        </div>
        <div v-if="report.unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>

        <ContentCard :title="t('filters', 'Filters')" class="mb-3">
            <form class="row g-3 align-items-end" data-testid="rollup-filter-form" @submit.prevent="applyFilters">
                <div class="col-md-3">
                    <FormField id="rollup-date-from" :label="t('date_from', 'Date from')" :error="filterForm.errors.date_from">
                        <input id="rollup-date-from" v-model="filterForm.date_from" class="form-control" type="date" data-testid="rollup-date-from">
                    </FormField>
                </div>
                <div class="col-md-3">
                    <FormField id="rollup-date-to" :label="t('date_to', 'Date to')" :error="filterForm.errors.date_to">
                        <input id="rollup-date-to" v-model="filterForm.date_to" class="form-control" type="date" data-testid="rollup-date-to">
                    </FormField>
                </div>
                <div class="col-md-2">
                    <FormField id="rollup-type" :label="t('transaction_type', 'Loại giao dịch')" :error="filterForm.errors.type">
                        <select id="rollup-type" v-model="filterForm.type" class="form-select" data-testid="rollup-type"><option value="">{{ t('all_types', 'Tất cả loại') }}</option><option value="income">{{ t('income', 'Thu') }}</option><option value="expense">{{ t('expense', 'Chi') }}</option></select>
                    </FormField>
                </div>
                <p v-if="report.filters?.currency" class="alert alert-info mb-0" role="status">{{ t('legacy_currency_filter_active').replace(':currency', report.filters.currency) }}</p>
                <div class="col-md-2">
                    <button class="btn btn-primary w-100" type="submit" data-testid="rollup-filter-submit">
                        {{ t('apply_filters', 'Apply filters') }}
                    </button>
                </div>
            </form>
        </ContentCard>

        <ContentCard :title="t('rollup_category_breakdown', 'Roll-up by organization category')" flush>
            <DataTableShell :empty="report.rows.length === 0">
                <thead>
                    <tr>
                        <th>{{ t('category', 'Category') }}</th>
                        <th class="text-end">{{ t('income', 'Income') }}</th>
                        <th class="text-end">{{ t('expense', 'Expense') }}</th>
                        <th class="text-end">{{ t('transactions', 'Transactions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="row in report.rows" :key="row.key">
                        <tr data-testid="rollup-category-row">
                            <td class="fw-semibold">
                                <StatusBadge v-if="row.is_unmapped" tone="warning">{{ t('unmapped', 'Unmapped') }}</StatusBadge>
                                <template v-else>{{ row.category }} / {{ row.sub_category }}</template>
                            </td>
                            <td class="text-end"><MoneyText :amount="row.income_total" :currency="row.currency" /></td>
                            <td class="text-end"><MoneyText :amount="row.expense_total" :currency="row.currency" /></td>
                            <td class="text-end">{{ row.transactions_count }}</td>
                        </tr>
                        <tr v-for="transaction in row.transactions" :key="transaction.id" class="table-light" data-testid="rollup-transaction-row">
                            <td colspan="4">
                                <div class="rollup-transaction-row">
                                    <div>
                                        <div class="fw-semibold">{{ transaction.name }}</div>
                                        <div class="text-muted small">
                                            {{ transaction.source_project?.code || transaction.source_project?.name }}
                                            / {{ transaction.source_category }} / {{ transaction.source_sub_category }}
                                            / {{ transaction.transaction_date }}
                                        </div>
                                    </div>
                                    <div class="text-end">
                                        <MoneyText :amount="transaction.amount" :currency="transaction.currency" />
                                        <StatusBadge tone="info">{{ t(`rollup_resolution_${transaction.resolution}`) }}</StatusBadge>
                                    </div>
                                    <div v-if="can_override && transaction.resolution !== 'direct'" class="override-control">
                                        <AppSelect
                                            :id="`override-target-${transaction.id}`"
                                            v-model="overrideFormFor(transaction).target_sub_category_id"
                                            :options="targetOptions"
                                            searchable
                                            :testid="`override-target-${transaction.id}`"
                                        />
                                        <input v-model="overrideFormFor(transaction).reason" class="form-control form-control-sm" maxlength="1000" :aria-label="t('report_change_reason', 'Lý do thay đổi (không bắt buộc)')" :data-testid="`override-reason-${transaction.id}`">
                                        <button class="btn btn-sm btn-outline-primary" type="button" :data-testid="`override-save-${transaction.id}`" @click="saveOverride(transaction)">
                                            {{ t('override', 'Override') }}
                                        </button>
                                        <button v-if="transaction.resolution === 'override'" class="btn btn-sm btn-outline-secondary" type="button" :title="t('clear_override', 'Clear override')" @click="clearOverride(transaction)">
                                            <X :size="14" />
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    </template>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_rollup_report', 'No roll-up data')" />
                </template>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>

<style scoped>
.rollup-transaction-row {
    align-items: center;
    display: grid;
    gap: 0.75rem;
    grid-template-columns: minmax(12rem, 1fr) auto minmax(16rem, 22rem);
}

.override-control {
    align-items: center;
    display: grid;
    gap: 0.5rem;
    grid-template-columns: minmax(0, 1fr) auto auto;
}

@media (max-width: 767.98px) {
    .rollup-transaction-row {
        align-items: stretch;
        grid-template-columns: 1fr;
    }

    .override-control {
        grid-template-columns: 1fr;
    }
}
</style>
