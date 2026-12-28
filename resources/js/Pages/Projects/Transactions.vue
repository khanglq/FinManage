<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../composables/scopeDate.js';
import AppFileInput from "../../Components/Form/AppFileInput.vue";
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, Pencil, Plus, ReceiptText, Trash2, Upload, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import Pagination from '../../Components/Pagination.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppModal from '../../Components/Ui/AppModal.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ScheduledPaymentDialog from '../../Components/Form/ScheduledPaymentDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import CsvImportWizard from '../../Components/CsvImportWizard.vue';

const scopePage = useScopePage();
const props = defineProps({
    project: { type: Object, required: true },
    items: { type: Object, required: true },
    summary: { type: Object, default: null },
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    accounts: { type: Array, default: () => [] },
    project_sub_categories: { type: Array, default: () => [] },
    requires_project_category: { type: Boolean, default: false },
    filters: { type: Object, default: () => ({}) },
});
const { t } = useI18nText();
const { can } = usePermissions();
const editingId = ref(null);
const detail = ref(null);
const showFormModal = ref(false);
const showImportModal = ref(false);
const pendingConfirmation = ref(null);
const archivedAccount = ref(null);
const form = useForm({
    scope_settings_version: scopePage.props.activeScope?.settingsVersion ?? 0,
    account_id: '',
    sub_category_id: '',
    type: 'expense',
    name: '',
    amount: '0.000',
    transaction_date: scopeBusinessToday(scopePage.props.activeScope),
    due_date: '',
    date_resolutions: {},
    reference: '',
    description: '',
    receipt: null,
});

const transactions = computed(() => props.items.data || []);
const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const dateChoices = ref({ transaction_date: { time: '00:00', candidates: [], message: '', loading: false },
    due_date: { time: '00:00', candidates: [], message: '', loading: false } });

function resetDateChoice(field) {
    const { [field]: ignored, ...remaining } = form.date_resolutions;
    form.date_resolutions = remaining;
    dateChoices.value[field] = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices(field) {
    const state = dateChoices.value[field];
    const date = form[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    const { [field]: ignored, ...remaining } = form.date_resolutions;
    form.date_resolutions = remaining;
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const params = new URLSearchParams({ date, time, scope_settings_version: String(form.scope_settings_version) });
        const response = await fetch(`${basePath.value}/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (dateChoices.value[field] !== state || form[field] !== date || state.time !== time.slice(0, 5)) return;
        if (!response.ok) state.message = result.errors?.scope_settings_version?.[0] || result.errors?.time?.[0] || result.message || t('scope_date_choice_failed');
        else if (!result.date_exists) state.message = t('scope_date_choice_skipped_date');
        else if (result.midnight_candidates.length === 1) state.message = t('scope_date_choice_not_needed');
        else if (!result.candidates.length) state.message = t('scope_date_choice_no_time');
        else {
            state.candidates = result.candidates;
            state.message = t(result.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing');
        }
    } catch {
        state.message = t('scope_date_choice_failed');
    } finally {
        state.loading = false;
    }
}

function selectDateChoice(field, offset) {
    form.date_resolutions = { ...form.date_resolutions,
        [field]: { time: `${dateChoices.value[field].time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const projectWritable = useProjectWritable(() => props.project);
const exportUrl = computed(() => {
    const params = new URLSearchParams();

    Object.entries(props.filters || {}).forEach(([key, value]) => {
        if (value !== '' && value !== null && value !== undefined) {
            params.set(key, value);
        }
    });

    return `${basePath.value}/transactions/export${params.size ? `?${params.toString()}` : ''}`;
});
const copyText = computed(() => transactions.value.filter((transaction) => !transaction.is_voided).map((transaction) => [
    transaction.transaction_date || '',
    transaction.name,
    transaction.account?.name || '',
    categoryLabel(transaction.project_sub_category),
    transaction.type,
    transaction.amount,
].join('\t')).join('\n'));
const accountOptions = computed(() => {
    const options = props.accounts.map((account) => ({ value: String(account.id), label: account.name }));
    if (archivedAccount.value && !options.some((item) => item.value === String(archivedAccount.value.id))) {
        options.push({ value: String(archivedAccount.value.id), label: `${archivedAccount.value.name} (${t('status_archived', 'Đã lưu trữ')})` });
    }
    return options;
});
const projectCategoryOptions = computed(() => [
    { value: '', label: t('none', 'Không chọn') },
    ...props.project_sub_categories.map((subCategory) => ({
        value: String(subCategory.id),
        label: subCategory.display_name || subCategory.name,
    })),
]);
const typeOptions = computed(() => [
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
    { value: 'upcoming_income', label: t('upcoming_income', 'Thu dự kiến') },
    { value: 'upcoming_expense', label: t('upcoming_expense', 'Chi dự kiến') },
]);

function statusLabel(transaction) {
    return transaction.is_voided ? t('status_voided', 'Đã hủy') : t('status_' + transaction.status, transaction.status);
}

function categoryLabel(subCategory) {
    if (!subCategory) {
        return '—';
    }

    return [subCategory.category, subCategory.name].filter(Boolean).join(' / ');
}

function resetEditor() {
    editingId.value = null;
    archivedAccount.value = null;
    form.reset();
    resetDateChoice('transaction_date');
    resetDateChoice('due_date');
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion ?? 0;
    form.clearErrors();
    form.type = 'expense';
    form.amount = '0.000';
    form.transaction_date = scopeBusinessToday(scopePage.props.activeScope);
    form.receipt = null;
}

function openCreate() {
    resetEditor();
    showFormModal.value = true;
}

function edit(transaction) {
    resetDateChoice('transaction_date');
    resetDateChoice('due_date');
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion ?? 0;
    editingId.value = transaction.id;
    archivedAccount.value = transaction.account || null;
    form.account_id = transaction.account?.id ? String(transaction.account.id) : '';
    form.sub_category_id = transaction.project_sub_category?.id ? String(transaction.project_sub_category.id) : '';
    form.type = transaction.type || 'expense';
    form.name = transaction.name || '';
    form.amount = transaction.amount || '0.000';
    form.transaction_date = transaction.transaction_date || scopeBusinessToday(scopePage.props.activeScope);
    form.due_date = transaction.due_date || '';
    form.reference = transaction.reference || '';
    form.description = transaction.description || '';
    form.receipt = null;
    form.clearErrors();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };
    const normalizeDates = data => {
        const planned = data.type.startsWith('upcoming_');
        return { ...data, transaction_date: planned ? null : data.transaction_date,
            date_resolutions: Object.fromEntries(Object.entries(data.date_resolutions).filter(([key]) => key === (planned ? 'due_date' : 'transaction_date'))) };
    };

    if (editingId.value) {
        if (form.receipt) {
            form.transform(data => ({ ...normalizeDates(data), _method: 'PUT' })).post(`${basePath.value}/transactions/${editingId.value}`, options);
        } else {
            form.transform(normalizeDates).put(`${basePath.value}/transactions/${editingId.value}`, options);
        }
        return;
    }

    form.transform(data => ({ ...normalizeDates(data), expected_account_currency: props.accounts.find(account => String(account.id) === String(data.account_id))?.currency })).post(`${basePath.value}/transactions`, options);
}

function destroyTransaction(transaction) {
    pendingConfirmation.value = {
        message: t('confirm_void_transaction', 'Hủy giao dịch ":name"? Giao dịch vẫn được giữ trong lịch sử.').replace(':name', transaction.name),
        confirmText: t('void_transaction', 'Hủy giao dịch'),
        action: () => router.delete(`${basePath.value}/transactions/${transaction.id}`, { preserveScroll: true }),
    };
}

const payment = ref(null);
function payTransaction(transaction) {
    payment.value = { transaction: transaction, url: `${basePath.value}/transactions/${transaction.id}/pay` };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['income', 'expense'], (type) => { if (projectWritable.value && can('transactions.create')) { openCreate(); form.type = type; } });
</script>

<template>
    <AuthenticatedLayout :title="t('project_transactions', 'Giao dịch project')" :subtitle="project.name">
        <div v-if="!projectWritable" class="alert alert-info" role="status" data-testid="project-transactions-read-only">{{ t('project_transactions_read_only', 'Vùng dự án hoặc tổ chức cha không hoạt động; bạn chỉ có thể xem giao dịch.') }}</div>
        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency', 'Một số giao dịch chưa xác định tiền tệ nên không được cộng vào tổng.') }}</div>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`project-transaction-summary-${currency}`">
            <div class="col-md-4">
                <MetricCard :label="t('income', 'Thu')" :value="totals.income_total" :currency="currency" tone="success" :icon="WalletCards" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('expense', 'Chi')" :value="totals.expense_total" :currency="currency" tone="danger" :icon="WalletCards" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('balance', 'Số dư')" :value="totals.balance" :currency="currency" tone="info" :icon="WalletCards" />
            </div>
        </div>

        <ContentCard :title="t('transaction_list', 'Danh sách giao dịch')" :subtitle="t('project_transaction_list_subtitle', 'Giao dịch thuộc dự án, theo hạng mục dự án')" flush>
            <DataTableShell :empty="transactions.length === 0" data-testid="project-transaction-table">
                <template #toolbar>
                    <form method="get" :action="basePath + '/transactions'" class="d-flex flex-wrap align-items-end gap-2 mb-3">
                        <div>
                            <label for="project-transaction-search" class="form-label">{{ t('search', 'Tìm kiếm') }}</label>
                            <input id="project-transaction-search" type="search" name="search" :value="filters.search" class="form-control">
                        </div>
                        <button type="submit" class="btn btn-primary" data-testid="project-transaction-filter">{{ t('filter', 'Lọc') }}</button>
                        <a :href="basePath + '/transactions'" class="btn btn-outline-secondary" data-testid="project-transaction-reset">{{ t('clear_filters', 'Xóa bộ lọc') }}</a>
                        <input v-if="filters.account_id" type="hidden" name="account_id" :value="filters.account_id">
                        <input v-if="filters.type" type="hidden" name="type" :value="filters.type">
                    </form>
                    <TableToolbar>
                        <template #primary>
                            <AppButton v-if="projectWritable && can('transactions.create')" type="button" data-testid="project-transaction-add-action" @click="openCreate">
                                <Plus :size="15" />
                                {{ t('add_transaction', 'Thêm giao dịch') }}
                            </AppButton>
                            <AppButton v-if="projectWritable && can('transactions.import')" type="button" variant="outline-primary" data-testid="project-transaction-import-action" @click="showImportModal = true">
                                <Upload :size="15" />
                                {{ t('import_csv', 'Nhập CSV') }}
                            </AppButton>
                        </template>
                        <ExportActions v-if="can('transactions.export')" :csv-url="exportUrl" :copy-text="copyText" />
                    </TableToolbar>
                </template>
                <thead>
                    <tr>
                        <th>{{ t('date', 'Ngày') }}</th>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('account', 'Tài khoản') }}</th>
                        <th>{{ t('project_category', 'Project category') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="transaction in transactions" :key="transaction.id" :data-testid="`project-transaction-row-${transaction.id}`">
                        <td>{{ (transaction.type?.startsWith('upcoming_') ? transaction.due_date : transaction.transaction_date) || '—' }}</td>
                        <td><button type="button" class="btn btn-link text-start p-0 fw-semibold" @click="detail = transaction">{{ transaction.name }}</button></td>
                        <td>{{ transaction.account?.name || '—' }}</td>
                        <td data-testid="project-transaction-project-category-cell">{{ categoryLabel(transaction.project_sub_category) }}</td>
                        <td>
                            <StatusBadge :tone="transaction.is_voided ? 'neutral' : transaction.status === 'settled' ? 'success' : 'warning'">
                                {{ statusLabel(transaction) }}
                            </StatusBadge>
                        </td>
                        <td class="text-end"><MoneyText :amount="transaction.amount" :currency="transaction.resolved_currency" /></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <IconButton v-if="projectWritable && !transaction.is_voided && can('transactions.pay') && transaction.status === 'upcoming'" variant="outline-success" :title="t('pay', 'Thanh toán')" :data-testid="`project-transaction-pay-${transaction.id}`" @click="payTransaction(transaction)">
                                    <CheckCircle2 :size="15" />
                                </IconButton>
                                <a
                                    v-if="transaction.receipt_path"
                                    class="btn btn-sm btn-outline-secondary"
                                    :href="`${basePath}/transactions/${transaction.id}/receipt`"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    :title="t('receipt', 'Biên lai')"
                                    :data-testid="`project-transaction-receipt-${transaction.id}`"
                                >
                                    <ReceiptText :size="15" />
                                </a>
                                <IconButton v-if="projectWritable && !transaction.is_voided && can('transactions.update')" variant="outline-primary" :title="t('edit', 'Sửa')" :data-testid="`project-transaction-edit-${transaction.id}`" @click="edit(transaction)">
                                    <Pencil :size="15" />
                                </IconButton>
                                <IconButton v-if="projectWritable && !transaction.is_voided && can('transactions.delete')" variant="outline-danger" :title="t('void_transaction', 'Hủy giao dịch')" :data-testid="`project-transaction-delete-${transaction.id}`" @click="destroyTransaction(transaction)">
                                    <Trash2 :size="15" />
                                </IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #pagination>
                    <Pagination :links="items.links" />
                </template>
                <template #empty>
                    <EmptyState :title="t('empty_transactions', 'Chưa có giao dịch')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <AppModal v-if="detail" show :title="detail.name" size="md" testid="project-transaction-detail" @close="detail = null">
            <dl class="row mb-0">
                <dt class="col-5">{{ t('status', 'Trạng thái') }}</dt><dd class="col-7">{{ statusLabel(detail) }}</dd>
                <dt class="col-5">{{ detail.type?.startsWith('upcoming_') ? t('planned_transaction_date') : t('transaction_date') }}</dt><dd class="col-7">{{ (detail.type?.startsWith('upcoming_') ? detail.due_date : detail.transaction_date) || '—' }}</dd>
                <dt class="col-5">{{ t('account', 'Tài khoản') }}</dt><dd class="col-7">{{ detail.account?.name }}</dd>
                <dt class="col-5">{{ t('amount', 'Số tiền') }}</dt><dd class="col-7"><MoneyText :amount="detail.amount" :currency="detail.resolved_currency" /></dd>
                <dt class="col-5">{{ t('project_category', 'Hạng mục dự án') }}</dt><dd class="col-7">{{ categoryLabel(detail.project_sub_category) }}</dd>
            </dl>
            <template #footer><button type="button" class="btn btn-light" data-testid="project-transaction-close-detail" @click="detail = null">{{ t('close', 'Đóng') }}</button></template>
        </AppModal>

        <FormModalShell
            :show="showFormModal"
            :title="editingId ? t('edit_transaction', 'Sửa giao dịch') : t('add_transaction', 'Thêm giao dịch')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_transaction', 'Lưu giao dịch')"
            testid="project-transaction-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="project-transaction-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required>
                <AppSelect id="project-transaction-account" v-model="form.account_id" :options="accountOptions" :placeholder="t('select_account', 'Chọn tài khoản')" searchable testid="project-transaction-account-select" />
            </FormField>
            <FormField id="project-transaction-project-category" :label="t('project_category', 'Project category')" :error="form.errors.sub_category_id" :required="requires_project_category" data-testid="project-category-select">
                <AppSelect id="project-transaction-project-category" v-model="form.sub_category_id" :options="projectCategoryOptions" :placeholder="t('project_category', 'Project category')" searchable testid="project-transaction-project-category-select" />
            </FormField>
            <div v-if="form.errors.category" class="invalid-feedback d-block">{{ form.errors.category }}</div>
            <div class="row g-3">
                <div class="col-md-5">
                    <FormField id="project-transaction-type" :label="t('type', 'Loại')" :error="form.errors.type" required>
                        <AppSelect id="project-transaction-type" v-model="form.type" :options="typeOptions" :placeholder="t('type', 'Loại')" testid="project-transaction-type-select" />
                    </FormField>
                </div>
                <div class="col-md-7">
                    <FormField id="project-transaction-name" :label="t('name', 'Tên')" :error="form.errors.name" required>
                        <input id="project-transaction-name" v-model="form.name" class="form-control" :placeholder="t('transaction_name', 'Tên giao dịch')">
                    </FormField>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-md-4">
                    <FormField id="project-transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" :help="t('money_input_explanation')" required>
                        <input id="project-transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001">
                    </FormField>
                </div>
                <div v-if="!form.type.startsWith('upcoming_')" class="col-md-4">
                    <FormField id="project-transaction-date" :label="t('date', 'Ngày')" :error="form.errors.transaction_date" required>
                        <input id="project-transaction-date" v-model="form.transaction_date" class="form-control" type="date" @input="resetDateChoice('transaction_date')">
                    </FormField>
                </div>
                <div v-else class="col-md-4">
                    <FormField id="project-transaction-due-date" :label="t('planned_transaction_date')" :error="form.errors.due_date" required>
                        <input id="project-transaction-due-date" v-model="form.due_date" class="form-control" type="date" @input="resetDateChoice('due_date')">
                    </FormField>
                </div>
            </div>
            <FormField id="project-transaction-reference" :label="t('reference', 'Mã tham chiếu')" :error="form.errors.reference">
                <input id="project-transaction-reference" v-model="form.reference" class="form-control" :placeholder="t('reference', 'Mã tham chiếu')">
            </FormField>
            <FormField id="project-transaction-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="project-transaction-description" v-model="form.description" class="form-control" rows="3" :placeholder="t('description', 'Mô tả')" />
            </FormField>
            <FormField id="project-transaction-receipt" :label="t('receipt', 'Biên lai')" :error="form.errors.receipt" :help="t('receipt_help', 'Hỗ trợ JPG, PNG hoặc PDF tối đa 5MB')">
                <AppFileInput
                    id="project-transaction-receipt"
                    class="form-control"
                    type="file"
                    accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                    data-testid="project-transaction-receipt-upload"
                    @input="form.receipt = $event.target.files[0]" />
            </FormField>
        </FormModalShell>

        <CsvImportWizard :show="showImportModal && projectWritable && can('transactions.import')" :endpoint="`${basePath}/transactions/import`" :template-url="`${basePath}/transactions/import-template`" testid="project-csv-batch" @close="showImportModal = false" @committed="router.reload({ only: ['items', 'summary', 'summary_by_currency', 'unknown_currency_count'], preserveState: true })" />

        <ScheduledPaymentDialog v-if="payment" :transaction="payment.transaction" :accounts="accounts" :url="payment.url" @close="payment = null" />
        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
    </AuthenticatedLayout>
</template>
