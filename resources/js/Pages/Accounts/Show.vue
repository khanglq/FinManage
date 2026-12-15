<script setup>
import { computed, reactive } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { ArrowLeft, Download } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import CashflowTrendChart from '../../Components/Charts/CashflowTrendChart.vue';
import MoneyText from '../../Components/MoneyText.vue';
import Pagination from '../../Components/Pagination.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import FilterBar from '../../Components/Ui/FilterBar.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    account: Object,
    items: Object,
    summary: Object,
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    filters: Object,
    monthly_activity: Array,
    activity_currency_issue: { type: Boolean, default: false },
    accountBasePath: { type: String, required: true },
});
const { t } = useI18nText();
const { can } = usePermissions();
const typeLabels = {
    income: 'income',
    expense: 'expense',
    upcoming_income: 'upcoming_income',
    upcoming_expense: 'upcoming_expense',
};
const filterForm = reactive({
    search: props.filters.search || '',
    date_from: props.filters.date_from || '',
    date_to: props.filters.date_to || '',
    type: props.filters.type || '',
});
const typeOptions = computed(() => [
    { value: '', label: t('all_types', 'Tất cả loại') },
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
    { value: 'upcoming_income', label: t('upcoming_income', 'Thu sắp tới') },
    { value: 'upcoming_expense', label: t('upcoming_expense', 'Chi sắp tới') },
]);
const exportUrl = () => {
    const params = new URLSearchParams({ account_id: props.account.id, include_voided: '1' });

    Object.entries(filterForm).forEach(([key, value]) => {
        if (value) {
            params.set(key, value);
        }
    });

    return `${props.accountBasePath}/transactions/export?${params.toString()}`;
};
const dateValue = (value) => value ? String(value).slice(0, 10) : '';
const accountTypeLabels = computed(() => ({
    cash: t('cash', 'Tiền mặt'),
    bank: t('bank', 'Ngân hàng'),
    credit: t('credit', 'Tín dụng'),
    other: t('other', 'Khác'),
}));
const accountSubtitle = () => `${props.account.account_number || t('no_account_number', 'Không có số tài khoản')} · ${accountTypeLabels.value[props.account.type] || props.account.type || t('account', 'Tài khoản')} · ${props.account.currency}`;
const transactionTypeLabel = (type) => t(typeLabels[type] || type, type);

function filter() {
    router.get(`${props.accountBasePath}/accounts/${props.account.id}`, filterForm, { preserveState: true, replace: true });
}

function resetFilters() {
    filterForm.search = '';
    filterForm.date_from = '';
    filterForm.date_to = '';
    filterForm.type = '';

    router.get(`${props.accountBasePath}/accounts/${props.account.id}`, {}, { preserveState: true, replace: true });
}
</script>

<template>
    <AuthenticatedLayout
        :title="account.name"
        :subtitle="accountSubtitle()"
        :breadcrumbs="[{ label: t('accounts', 'Tài khoản'), href: `${accountBasePath}/accounts` }, { label: account.name }]"
    >
        <template #actions>
            <Link :href="`${accountBasePath}/accounts`" class="btn btn-outline-secondary btn-sm d-flex align-items-center gap-2">
                <ArrowLeft :size="15" />
                {{ t('list', 'Danh sách') }}
            </Link>
            <a v-if="can('transactions.export')" :href="exportUrl()" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-2" data-testid="account-history-export">
                <Download :size="15" />
                {{ t('export_csv', 'Xuất CSV') }}
            </a>
        </template>

        <div class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard v-if="account.current_balance != null" :label="t('current_balance', 'Số dư hiện tại')" :value="account.current_balance" :currency="account.currency" tone="neutral" /><MetricCard v-else :label="t('visible_movement', 'Biến động được xem')" :value="account.visible_movement ?? '—'" :money="account.visible_movement != null" :currency="account.currency" tone="neutral" /></div>
            <template v-for="(totals, currency) in summary_by_currency" :key="currency"><div class="col-md-4"><MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" /></div><div class="col-md-4"><MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" /></div></template>
        </div>
        <div v-if="unknown_currency_count || activity_currency_issue" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>

        <ContentCard :title="t('six_month_activity', 'Hoạt động 6 tháng')" :subtitle="t('six_month_activity_subtitle', 'Thu và chi phát sinh trên tài khoản')" class="mb-3">
            <CashflowTrendChart v-if="!activity_currency_issue" :rows="monthly_activity" :currency="account.currency" />
        </ContentCard>

        <ContentCard :title="t('transaction_history', 'Lịch sử giao dịch')" :subtitle="t('account_transaction_history_subtitle', 'Lọc giao dịch riêng của tài khoản này')" flush>
            <DataTableShell :empty="items.data.length === 0">
                <template #toolbar>
                    <FilterBar dense @submit.prevent="filter">
                        <div>
                            <label class="form-label small" for="account-filter-search">{{ t('search', 'Tìm kiếm') }}</label>
                            <input id="account-filter-search" v-model="filterForm.search" class="form-control" :placeholder="t('search_transactions', 'Tìm giao dịch')">
                        </div>
                        <div>
                            <label class="form-label small" for="account-filter-from">{{ t('date_from', 'Từ ngày') }}</label>
                            <input id="account-filter-from" v-model="filterForm.date_from" class="form-control" type="date" :aria-label="t('date_from', 'Từ ngày')">
                        </div>
                        <div>
                            <label class="form-label small" for="account-filter-to">{{ t('date_to', 'Đến ngày') }}</label>
                            <input id="account-filter-to" v-model="filterForm.date_to" class="form-control" type="date" :aria-label="t('date_to', 'Đến ngày')">
                        </div>
                        <div>
                            <label class="form-label small" for="account-filter-type">{{ t('type', 'Loại') }}</label>
                            <AppSelect
                                id="account-filter-type"
                                v-model="filterForm.type"
                                :options="typeOptions"
                                :placeholder="t('type', 'Loại')"
                                testid="account-filter-type-select"
                            />
                        </div>
                        <template #actions>
                            <button class="btn btn-outline-primary">{{ t('filter', 'Lọc') }}</button>
                            <button class="btn btn-light" type="button" @click="resetFilters">{{ t('clear_filters', 'Xóa lọc') }}</button>
                        </template>
                    </FilterBar>
                </template>

                <thead>
                    <tr>
                        <th>{{ t('date', 'Ngày') }}</th>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('category', 'Hạng mục') }}</th>
                        <th>{{ t('type', 'Loại') }}</th>
                        <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items.data" :key="item.id">
                        <td>{{ dateValue(item.transaction_date) }}</td>
                        <td>
                            {{ item.name }}
                            <StatusBadge v-if="item.deleted_at" tone="neutral">{{ t('status_voided', 'Đã hủy') }}</StatusBadge>
                            <a v-if="item.receipt_path && can('transactions.view')" :href="`${accountBasePath}/transactions/${item.id}/receipt`" target="_blank" rel="noopener noreferrer">{{ t('receipt', 'Chứng từ') }}</a>
                        </td>
                        <td>{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</td>
                        <td><StatusBadge :tone="item.type.includes('income') ? 'success' : 'danger'">{{ transactionTypeLabel(item.type) }}</StatusBadge></td>
                        <td class="text-end"><MoneyText :amount="item.amount" /></td>
                    </tr>
                </tbody>

                <template #pagination>
                    <Pagination :links="items.links" />
                </template>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>
