<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../composables/scopeDate.js';
import AppFileInput from "../../Components/Form/AppFileInput.vue";
import { computed, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { CheckCircle2, Pencil, ReceiptText, Trash2, Upload } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import Pagination from '../../Components/Pagination.vue';
import ReportTabs from '../../Components/ReportTabs.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ScheduledPaymentDialog from '../../Components/Form/ScheduledPaymentDialog.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import FilterBar from '../../Components/Ui/FilterBar.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import CsvImportWizard from '../../Components/CsvImportWizard.vue';

const scopePage = useScopePage();
const props = defineProps({
    title: { type: String, default: '' },
    titleKey: { type: String, default: '' },
    reportKey: { type: String, default: '' },
    items: Object,
    summary: Object,
    unknown_currency_count: { type: Number, default: 0 },
    summary_by_currency: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] },
    subCategories: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    typeOptions: {
        type: Array,
        default: () => ['income', 'expense', 'upcoming_income', 'upcoming_expense'],
    },
    allowCreate: { type: Boolean, default: true },
    showReportTabs: { type: Boolean, default: false },
    reportBasePath: { type: String, default: '/reports' },
    transactionBasePath: { type: String, default: '/transactions' },
});

const page = usePage();
const { t } = useI18nText();
const { can } = usePermissions();
const editingId = ref(null);
const showFormModal = ref(false);
const showImportModal = ref(false);
const pendingConfirmation = ref(null);
const defaultCreateType = props.typeOptions.includes('expense') ? 'expense' : props.typeOptions[0] || 'expense';
const initialType = props.filters.type || defaultCreateType;
const basePath = computed(() => page.url.split('?')[0]);

const typeLabels = computed(() => ({
    income: t('income', 'Thu'),
    expense: t('expense', 'Chi'),
    upcoming_income: t('upcoming_income', 'Thu dự kiến'),
    upcoming_expense: t('upcoming_expense', 'Chi dự kiến'),
}));
const statusLabels = computed(() => ({
    paid: t('paid', 'Đã thanh toán'),
    upcoming: t('upcoming', 'Dự kiến'),
    settled: t('status_settled', 'Đã ghi sổ'),
    pending_confirmation: t('status_pending_confirmation', 'Chờ xác nhận'),
}));
const pageTitle = computed(() => {
    if (props.showReportTabs) {
        return t(props.titleKey || 'reports_transactions');
    }

    const singleType = props.typeOptions.length === 1 ? props.typeOptions[0] : props.filters.type;

    return typeLabels.value[singleType] || t('transactions', props.title || 'Giao dịch');
});

const form = useForm({
    type: initialType,
    account_id: '',
    sub_category_id: '',
    name: '',
    amount: '',
    transaction_date: scopeBusinessToday(scopePage.props.activeScope),
    due_date: '',
    reference: '',
    description: '',
    receipt: null,
});

const reportFilters = useForm({
    search: props.filters.search || '',
    date_from: props.filters.date_from || '',
    date_to: props.filters.date_to || '',
    type: props.filters.type || '',
    account_id: props.filters.account_id ? String(props.filters.account_id) : '',
    sub_category_id: props.filters.sub_category_id ? String(props.filters.sub_category_id) : '',
    currency: '',
});


const allSubCategories = computed(() => props.subCategories.length ? props.subCategories : props.sub_categories);

const transactionTypeOptions = computed(() => props.typeOptions.map((type) => ({
    value: type,
    label: typeLabels.value[type] || type,
})));
const filterTypeOptions = computed(() => [
    { value: '', label: t('all_types', 'Tất cả loại') },
    ...transactionTypeOptions.value,
]);
const accountOptions = computed(() => props.accounts.map((account) => ({
    value: String(account.id),
    label: account.name,
})));
const filterAccountOptions = computed(() => [
    { value: '', label: t('all_accounts', 'Tất cả tài khoản') },
    ...accountOptions.value,
]);
const allSubCategoryOptions = computed(() => allSubCategories.value.map((sub) => ({
    value: String(sub.id),
    label: sub.display_name || sub.name,
})));
const filterSubCategoryOptions = computed(() => [
    { value: '', label: t('all_sub_categories', 'Tất cả phân loại') },
    ...allSubCategoryOptions.value,
]);
const exportUrl = computed(() => {
    const params = new URLSearchParams();
    const path = props.showReportTabs && props.reportKey
        ? `${props.reportBasePath}/export/${props.reportKey}`
        : '/transactions/export';

    Object.entries(reportFilters.data()).forEach(([key, value]) => {
        if (value !== '' && value !== null) {
            params.set(key, value);
        }
    });

    return `${path}${params.size ? `?${params.toString()}` : ''}`;
});
const canExport = computed(() => props.showReportTabs ? can('reports.export') : can('transactions.export'));
const copyText = computed(() => props.items.data.map((item) => [
    dateValue(item.transaction_date),
    item.name,
    item.account?.name || '',
    item.sub_category?.category?.name || '',
    item.sub_category?.name || '',
    typeLabels.value[item.type] || item.type,
    item.amount,
    item.resolved_currency || 'UNKNOWN',
    item.status,
].join('\t')).join('\n'));

function dateValue(value) {
    return value ? String(value).slice(0, 10) : '';
}

function resetEditor() {
    editingId.value = null;
    form.reset();
    form.type = initialType;
    form.transaction_date = scopeBusinessToday(scopePage.props.activeScope);
    form.receipt = null;
    form.clearErrors();
}

function openCreate(type = initialType) {
    if (! props.allowCreate || ! can('transactions.create')) {
        return;
    }

    resetEditor();
    if (props.typeOptions.includes(type)) {
        form.type = type;
    }
    showFormModal.value = true;
}

function closeFormModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const url = editingId.value ? `${props.transactionBasePath}/${editingId.value}` : props.transactionBasePath;

    form.transform(data => ({ ...data, transaction_date: data.type.startsWith('upcoming_') ? null : data.transaction_date,
        ...(editingId.value ? { _method: 'put' } : {
            expected_account_currency: props.accounts.find(account => String(account.id) === String(data.account_id))?.currency,
        }) }))
        .post(url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: closeFormModal,
        });
}

function startEdit(item) {
    if (! can('transactions.update')) {
        return;
    }

    editingId.value = item.id;
    form.type = item.type;
    form.account_id = item.account_id ? String(item.account_id) : '';
    form.sub_category_id = item.sub_category_id ? String(item.sub_category_id) : '';
    form.name = item.name;
    form.amount = item.amount;
    form.transaction_date = dateValue(item.transaction_date);
    form.due_date = dateValue(item.due_date);
    form.reference = item.reference || '';
    form.description = item.description || '';
    form.receipt = null;
    form.clearErrors();
    showFormModal.value = true;
}

function destroyTransaction(item) {
    if (! can('transactions.delete')) {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_delete_transaction', 'Xóa giao dịch ":name"?').replace(':name', item.name),
        confirmText: t('delete', 'Xóa'),
        tone: 'danger',
        action: () => router.delete(`${props.transactionBasePath}/${item.id}`, { preserveScroll: true }),
    };
}

const payment = ref(null);
function payTransaction(item) {
    payment.value = { transaction: item, url: `${props.transactionBasePath}/${item.id}/pay` };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function filter() {
    router.get(basePath.value, reportFilters.data(), { preserveState: true, replace: true });
}

function resetFilters() {
    reportFilters.search = '';
    reportFilters.date_from = '';
    reportFilters.date_to = '';
    reportFilters.type = props.filters.type || '';
    reportFilters.account_id = '';
    reportFilters.sub_category_id = '';
    reportFilters.currency = '';
    filter();
}

function typeTone(type) {
    if (type.includes('income')) {
        return type.includes('upcoming') ? 'info' : 'success';
    }

    return type.includes('upcoming') ? 'warning' : 'danger';
}

function openCreateFromQuery(url) {
    const params = new URLSearchParams((url || '').split('?')[1] || '');
    const requestedType = params.get('create');

    if (! requestedType || ! props.allowCreate || ! can('transactions.create')) {
        return;
    }

    if (props.typeOptions.includes(requestedType)) {
        openCreate(requestedType);
    }
}

watch(() => page.url, openCreateFromQuery, { immediate: true });
</script>

<template>
    <AuthenticatedLayout :title="pageTitle" :subtitle="t('transactions_subtitle', 'Lọc, nhập và kiểm soát các dòng tiền hằng ngày')">
        <ReportTabs v-if="showReportTabs" :base-path="reportBasePath" />

        <p v-if="unknown_currency_count" role="status" class="alert alert-warning">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</p>
        <div v-for="(currencySummary, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="currencySummary.income_total" :currency="currency" tone="success" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="currencySummary.expense_total" :currency="currency" tone="danger" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('balance_delta', 'Chênh lệch')" :value="currencySummary.balance" :currency="currency" tone="info" signed />
            </div>
        </div>

        <ContentCard :title="t('transaction_list', 'Danh sách giao dịch')" :subtitle="t('transaction_list_subtitle', 'Lọc theo ngày, loại, tài khoản hoặc hạng mục')" flush>
            <DataTableShell :empty="items.data.length === 0" data-testid="transaction-table">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <button v-if="allowCreate && can('transactions.create')" class="btn btn-primary btn-sm" type="button" data-testid="transaction-add-action" @click="openCreate">
                                {{ t('add_transaction', 'Thêm giao dịch') }}
                            </button>
                            <button v-if="allowCreate && can('transactions.import')" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-2" type="button" data-testid="transaction-import-action" @click="showImportModal = true">
                                <Upload :size="15" />
                                {{ t('import_csv', 'Nhập CSV') }}
                            </button>
                        </template>
                        <ExportActions v-if="canExport" :csv-url="exportUrl" :copy-text="copyText" />
                    </TableToolbar>

                    <FilterBar class="mt-3" data-testid="transaction-filter-bar" @submit.prevent="filter">
                        <div>
                            <label class="form-label small" for="filter-search">{{ t('search', 'Tìm kiếm') }}</label>
                            <input id="filter-search" v-model="reportFilters.search" class="form-control" :placeholder="t('search_name_or_reference', 'Tìm tên hoặc tham chiếu')">
                        </div>
                        <div>
                            <label class="form-label small" for="filter-date-from">{{ t('date_from', 'Từ ngày') }}</label>
                            <input id="filter-date-from" v-model="reportFilters.date_from" class="form-control" type="date" :aria-label="t('date_from', 'Từ ngày')">
                        </div>
                        <div>
                            <label class="form-label small" for="filter-date-to">{{ t('date_to', 'Đến ngày') }}</label>
                            <input id="filter-date-to" v-model="reportFilters.date_to" class="form-control" type="date" :aria-label="t('date_to', 'Đến ngày')">
                        </div>
                        <div>
                            <label class="form-label small" for="filter-type">{{ t('type', 'Loại') }}</label>
                            <AppSelect
                                id="filter-type"
                                v-model="reportFilters.type"
                                :options="filterTypeOptions"
                                :placeholder="t('filter_transaction_type', 'Lọc loại giao dịch')"
                                testid="transaction-filter-type-select"
                            />
                        </div>
                        <div>
                            <label class="form-label small" for="filter-account">{{ t('account', 'Tài khoản') }}</label>
                            <AppSelect
                                id="filter-account"
                                v-model="reportFilters.account_id"
                                :options="filterAccountOptions"
                                :placeholder="t('filter_account', 'Lọc tài khoản')"
                                searchable
                                testid="transaction-filter-account-select"
                            />
                        </div>
                        <div>
                            <label class="form-label small" for="filter-sub-category">{{ t('sub_category', 'Phân loại') }}</label>
                            <AppSelect
                                id="filter-sub-category"
                                v-model="reportFilters.sub_category_id"
                                :options="filterSubCategoryOptions"
                                :placeholder="t('filter_sub_category', 'Lọc phân loại con')"
                                searchable
                                testid="transaction-filter-sub-category-select"
                            />
                        </div>
                        <p v-if="props.filters.currency" class="alert alert-info mb-0" role="status">{{ t('legacy_currency_filter_active').replace(':currency', props.filters.currency) }}</p>
                        <template #actions>
                            <button class="btn btn-outline-primary">{{ t('filter_data', 'Lọc dữ liệu') }}</button>
                            <button class="btn btn-light" type="button" @click="resetFilters">{{ t('clear_filters', 'Xóa lọc') }}</button>
                        </template>
                    </FilterBar>
                </template>

                <thead>
                    <tr>
                        <th>{{ t('date', 'Ngày') }}</th>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('account', 'Tài khoản') }}</th>
                        <th>{{ t('category', 'Hạng mục') }}</th>
                        <th>{{ t('type', 'Loại') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items.data" :key="item.id">
                        <td>{{ dateValue(item.type?.startsWith('upcoming_') ? item.due_date : item.transaction_date) || '—' }}</td>
                        <td>
                            <div class="fw-semibold">{{ item.name }}</div>
                            <div v-if="item.reference" class="small text-muted">{{ item.reference }}</div>
                        </td>
                        <td>{{ item.account?.name }}</td>
                        <td>{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</td>
                        <td><StatusBadge :tone="typeTone(item.type)">{{ typeLabels[item.type] || item.type }}</StatusBadge></td>
                        <td><StatusBadge :tone="item.status === 'upcoming' ? 'warning' : 'success'">{{ statusLabels[item.status] || item.status }}</StatusBadge></td>
                        <td class="text-end"><MoneyText :amount="item.amount" :currency="item.resolved_currency || 'UNKNOWN'" /></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <button
                                    v-if="item.status === 'upcoming' && can('transactions.pay')"
                                    class="btn btn-sm btn-success"
                                    type="button"
                                    :title="t('mark_paid', 'Đánh dấu đã thanh toán')"
                                    @click="payTransaction(item)"
                                >
                                    <CheckCircle2 :size="15" />
                                </button>
                                <a
                                    v-if="item.receipt_path && can('transactions.view')"
                                    class="btn btn-sm btn-outline-secondary"
                                    :href="`${transactionBasePath}/${item.id}/receipt`"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :title="t('receipt', 'Biên lai')"
                                >
                                    <ReceiptText :size="15" />
                                </a>
                                <button v-if="can('transactions.update')" class="btn btn-sm btn-outline-primary" type="button" :title="t('edit', 'Sửa')" @click="startEdit(item)">
                                    <Pencil :size="15" />
                                </button>
                                <button v-if="can('transactions.delete')" class="btn btn-sm btn-outline-danger" type="button" :title="t('delete', 'Xóa')" @click="destroyTransaction(item)">
                                    <Trash2 :size="15" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>

                <template #empty>
                    <EmptyState :title="t('empty_filtered_transactions', 'Không có giao dịch phù hợp')" :message="t('empty_filtered_transactions_message', 'Thử đổi bộ lọc hoặc thêm giao dịch mới.')" />
                </template>
                <template #pagination>
                    <Pagination :links="items.links" />
                </template>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('transactions.update') : can('transactions.create'))"
            :title="editingId ? t('edit_transaction', 'Sửa giao dịch') : t('add_transaction', 'Thêm giao dịch')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_transaction', 'Lưu giao dịch')"
            testid="transaction-form-modal"
            @close="closeFormModal"
            @submit="submit"
        >
            <FormField id="transaction-type" :label="t('transaction_type', 'Loại giao dịch')" :error="form.errors.type" required>
                <AppSelect
                    id="transaction-type"
                    v-model="form.type"
                    :options="transactionTypeOptions"
                    :placeholder="t('transaction_type', 'Loại giao dịch')"
                    testid="transaction-type-select"
                />
            </FormField>

            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="transaction-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required>
                        <AppSelect
                            id="transaction-account"
                            v-model="form.account_id"
                            :options="accountOptions"
                            :placeholder="t('select_account', 'Chọn tài khoản')"
                            searchable
                            testid="transaction-account-select"
                        />
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="transaction-sub-category" :label="t('sub_category_child', 'Phân loại con')" :error="form.errors.sub_category_id" required>
                        <AppSelect
                            id="transaction-sub-category"
                            v-model="form.sub_category_id"
                            :options="allSubCategoryOptions"
                            :placeholder="t('select_sub_category', 'Chọn phân loại con')"
                            searchable
                            testid="transaction-sub-category-select"
                        />
                    </FormField>
                </div>
            </div>

            <FormField id="transaction-name" :label="t('transaction_name', 'Tên giao dịch')" :error="form.errors.name" required>
                <input id="transaction-name" v-model="form.name" class="form-control" :placeholder="t('transaction_name', 'Tên giao dịch')">
            </FormField>

            <div class="row g-3">
                <div class="col-md-4">
                    <FormField id="transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" :help="t('money_input_explanation')" required>
                        <input id="transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001" :placeholder="t('amount', 'Số tiền')">
                    </FormField>
                </div>
                <div v-if="!form.type.startsWith('upcoming_')" class="col-md-4">
                    <FormField id="transaction-date" :label="t('transaction_date', 'Ngày giao dịch')" :error="form.errors.transaction_date" required>
                        <input id="transaction-date" v-model="form.transaction_date" class="form-control" type="date" :aria-label="t('transaction_date', 'Ngày giao dịch')">
                    </FormField>
                </div>
                <div v-else class="col-md-4">
                    <FormField id="transaction-due-date" :label="t('planned_transaction_date')" :error="form.errors.due_date" required>
                        <input id="transaction-due-date" v-model="form.due_date" class="form-control" type="date" :aria-label="t('planned_transaction_date')">
                    </FormField>
                </div>
            </div>

            <FormField id="transaction-reference" :label="t('reference', 'Tham chiếu')" :error="form.errors.reference">
                <input id="transaction-reference" v-model="form.reference" class="form-control" :placeholder="t('reference', 'Tham chiếu')">
            </FormField>

            <FormField id="transaction-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="transaction-description" v-model="form.description" class="form-control" rows="2" :placeholder="t('notes', 'Ghi chú')" />
            </FormField>

            <FormField id="transaction-receipt" :label="t('receipt', 'Biên lai')" :error="form.errors.receipt" :help="t('receipt_help', 'Hỗ trợ JPG, PNG hoặc PDF tối đa 5MB')">
                <AppFileInput
                    id="transaction-receipt"
                    class="form-control"
                    type="file"
                    accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                    data-testid="receipt-upload"
                    @input="form.receipt = $event.target.files[0]" />
            </FormField>
        </FormModalShell>

        <CsvImportWizard :show="showImportModal && can('transactions.import')" endpoint="/transactions/import" template-url="/transactions/import-template" testid="global-csv-batch" @close="showImportModal = false" @committed="router.reload({ only: ['items', 'summary', 'summary_by_currency', 'unknown_currency_count'], preserveState: true })" />

        <ScheduledPaymentDialog v-if="payment" :transaction="payment.transaction" :accounts="accounts" :url="payment.url" @close="payment = null" />
        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            :tone="pendingConfirmation?.tone"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
    </AuthenticatedLayout>
</template>
