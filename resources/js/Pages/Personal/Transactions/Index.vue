<script setup>
import AppFileInput from "../../../Components/Form/AppFileInput.vue";
import { useQuickCreate } from '../../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { CheckCircle2, Pencil, Plus, ReceiptText, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../../Components/MoneyText.vue';
import Pagination from '../../../Components/Pagination.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../../Components/Ui/ConfirmDialog.vue';
import ScheduledPaymentDialog from '../../../Components/Form/ScheduledPaymentDialog.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import MetricCard from '../../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../../i18n';

const props = defineProps({
    items: Object,
    summary: Object,
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    filters: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    typeOptions: {
        type: Array,
        default: () => ['income', 'expense', 'upcoming_income', 'upcoming_expense'],
    },
});
const { t } = useI18nText();
const editingId = ref(null);
const archivedAccount = ref(null);
const archivedSubCategory = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    type: 'expense',
    account_id: '',
    sub_category_id: '',
    name: '',
    amount: '',
    transaction_date: new Date().toISOString().slice(0, 10),
    due_date: '',
    reference: '',
    description: '',
    receipt: null,
});
const filterForm = useForm({
    search: props.filters.search || '',
    type: props.filters.type || '',
    account_id: props.filters.account_id ? String(props.filters.account_id) : '',
    sub_category_id: props.filters.sub_category_id ? String(props.filters.sub_category_id) : '',
});

const typeLabels = computed(() => ({
    income: t('income', 'Thu'),
    expense: t('expense', 'Chi'),
    upcoming_income: t('upcoming_income', 'Thu sắp tới'),
    upcoming_expense: t('upcoming_expense', 'Chi sắp tới'),
}));
const typeOptions = computed(() => props.typeOptions.map((type) => ({ value: type, label: typeLabels.value[type] || type })));
const accountOptions = computed(() => {
    const accounts = props.accounts.map((account) => ({ value: String(account.id), label: account.name }));
    if (archivedAccount.value && !accounts.some((account) => account.value === String(archivedAccount.value.id))) {
        accounts.push({ value: String(archivedAccount.value.id), label: `${archivedAccount.value.name} (${t('status_archived', 'Đã lưu trữ')})` });
    }
    return accounts;
});
const subCategoryOptions = computed(() => {
    const options = props.sub_categories.map((sub) => ({ value: String(sub.id), label: sub.display_name || `${sub.category?.name || ''} / ${sub.name}` }));
    if (archivedSubCategory.value && !options.some((item) => item.value === String(archivedSubCategory.value.id))) {
        const item = archivedSubCategory.value;
        const name = item.category?.name ? `${item.category.name} / ${item.name}` : item.name;
        options.push({ value: String(item.id), label: `${name} (${t('status_archived', 'Đã lưu trữ')})` });
    }
    return options;
});
const filterTypeOptions = computed(() => [{ value: '', label: t('all_types', 'Tất cả loại') }, ...typeOptions.value]);

function dateValue(value) {
    return value ? String(value).slice(0, 10) : '';
}

function resetForm() {
    editingId.value = null;
    archivedAccount.value = null;
    archivedSubCategory.value = null;
    form.reset();
    form.type = 'expense';
    form.transaction_date = new Date().toISOString().slice(0, 10);
    form.receipt = null;
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(item) {
    editingId.value = item.id;
    archivedAccount.value = item.account || null;
    archivedSubCategory.value = item.sub_category || null;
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
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetForm();
}

function submit() {
    const url = editingId.value ? `/personal/finance/transactions/${editingId.value}` : '/personal/finance/transactions';

    form.transform(data => editingId.value ? { ...data, _method: 'put' } : {
        ...data,
        expected_account_currency: props.accounts.find(account => String(account.id) === String(data.account_id))?.currency,
    })
        .post(url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: closeModal,
        });
}

function destroyTransaction(item) {
    pendingConfirmation.value = {
        message: t('confirm_void_transaction', 'Hủy giao dịch ":name"? Giao dịch vẫn được giữ trong lịch sử.').replace(':name', item.name),
        confirmText: t('void_transaction', 'Hủy giao dịch'),
        tone: 'danger',
        action: () => router.delete(`/personal/finance/transactions/${item.id}`, { preserveScroll: true }),
    };
}

const payment = ref(null);
function payTransaction(item) {
    payment.value = { transaction: item, url: `/personal/finance/transactions/${item.id}/pay` };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function filter() {
    router.get('/personal/finance/transactions', filterForm.data(), { preserveState: true, replace: true });
}

function typeTone(type) {
    if (type.includes('income')) {
        return type.includes('upcoming') ? 'info' : 'success';
    }

    return type.includes('upcoming') ? 'warning' : 'danger';
}
useQuickCreate('create', ['income', 'expense', 'upcoming_income', 'upcoming_expense'], (type) => { openCreate(); form.type = type; });
</script>

<template>
    <AuthenticatedLayout :title="t('personal_transactions', 'Giao dịch cá nhân')" :subtitle="t('personal_transactions_subtitle', 'Thu chi riêng theo tài khoản và hạng mục cá nhân')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="personal-transaction-add" @click="openCreate">
                <Plus :size="16" />
                {{ t('add_transaction', 'Thêm giao dịch') }}
            </button>
        </template>

        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</div>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`personal-transaction-summary-${currency}`">
            <div class="col-md-4">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('balance_delta', 'Chênh lệch')" :value="totals.balance" :currency="currency" tone="info" signed />
            </div>
        </div>

        <ContentCard :title="t('transaction_list', 'Danh sách giao dịch')" flush>
            <form class="row g-2 m-0 p-3" @submit.prevent="filter">
                <div class="col-md-4">
                    <input v-model="filterForm.search" class="form-control" :placeholder="t('search', 'Tìm kiếm')">
                </div>
                <div class="col-md-3">
                    <AppSelect v-model="filterForm.type" :options="filterTypeOptions" :placeholder="t('all_types', 'Tất cả loại')" />
                </div>
                <div class="col-md-3">
                    <AppSelect v-model="filterForm.account_id" :options="[{ value: '', label: t('all_accounts', 'Tất cả tài khoản') }, ...accountOptions]" searchable />
                </div>
                <div class="col-md-2">
                    <button class="btn btn-outline-primary w-100">{{ t('filter_data', 'Lọc') }}</button>
                </div>
            </form>

            <div v-if="items.data.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="personal-transaction-table">
                    <thead>
                        <tr>
                            <th>{{ t('date', 'Ngày') }}</th>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('account', 'Tài khoản') }}</th>
                            <th>{{ t('category', 'Hạng mục') }}</th>
                            <th>{{ t('type', 'Loại') }}</th>
                            <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in items.data" :key="item.id">
                            <td>{{ dateValue(item.transaction_date) }}</td>
                            <td>{{ item.name }} <StatusBadge v-if="item.is_voided" tone="neutral">{{ t('status_voided', 'Đã hủy') }}</StatusBadge></td>
                            <td>{{ item.account?.name }}</td>
                            <td>{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</td>
                            <td><StatusBadge :tone="typeTone(item.type)">{{ typeLabels[item.type] || item.type }}</StatusBadge></td>
                            <td class="text-end"><MoneyText :amount="item.amount" :currency="item.resolved_currency" /></td>
                            <td class="text-end">
                                <button v-if="!item.is_voided && item.status === 'upcoming'" class="btn btn-sm btn-success me-1" type="button" :title="t('mark_paid', 'Đánh dấu đã thanh toán')" @click="payTransaction(item)">
                                    <CheckCircle2 :size="15" />
                                </button>
                                <a v-if="item.receipt_path" class="btn btn-sm btn-outline-secondary me-1" :href="`/personal/finance/transactions/${item.id}/receipt`" target="_blank" rel="noopener noreferrer">
                                    <ReceiptText :size="15" />
                                </a>
                                <button v-if="!item.is_voided" class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('edit', 'Sửa')" @click="edit(item)">
                                    <Pencil :size="15" />
                                </button>
                                <button v-if="!item.is_voided" class="btn btn-sm btn-outline-danger" type="button" :title="t('void_transaction', 'Hủy giao dịch')" @click="destroyTransaction(item)">
                                    <Trash2 :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <Pagination :links="items.links" />
            </div>
            <EmptyState v-else :title="t('empty_personal_transactions', 'Chưa có giao dịch cá nhân')" />
        </ContentCard>

        <FormModalShell :show="showFormModal" :title="editingId ? t('edit_transaction', 'Sửa giao dịch') : t('add_transaction', 'Thêm giao dịch')" :guard-form="form" :processing="form.processing" :submit-text="t('save_transaction', 'Lưu giao dịch')" testid="personal-transaction-form-modal" @close="closeModal" @submit="submit">
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="personal-transaction-type" :label="t('transaction_type', 'Loại giao dịch')" :error="form.errors.type" required>
                        <AppSelect id="personal-transaction-type" v-model="form.type" :options="typeOptions" testid="personal-transaction-type-select" />
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="personal-transaction-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required>
                        <AppSelect id="personal-transaction-account" v-model="form.account_id" :options="accountOptions" searchable testid="personal-transaction-account-select" />
                    </FormField>
                </div>
            </div>
            <FormField id="personal-transaction-category" :label="t('sub_category', 'Phân loại')" :error="form.errors.sub_category_id" required>
                <AppSelect id="personal-transaction-category" v-model="form.sub_category_id" :options="subCategoryOptions" searchable testid="personal-transaction-sub-category-select" />
            </FormField>
            <FormField id="personal-transaction-name" :label="t('transaction_name', 'Tên giao dịch')" :error="form.errors.name" required>
                <input id="personal-transaction-name" v-model="form.name" class="form-control" data-testid="personal-transaction-name">
            </FormField>
            <div class="row g-3">
                <div class="col-md-4">
                    <FormField id="personal-transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" required>
                        <input id="personal-transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001" data-testid="personal-transaction-amount">
                    </FormField>
                </div>
                <div class="col-md-4">
                    <FormField id="personal-transaction-date" :label="t('transaction_date', 'Ngày giao dịch')" :error="form.errors.transaction_date" required>
                        <input id="personal-transaction-date" v-model="form.transaction_date" class="form-control" type="date">
                    </FormField>
                </div>
                <div class="col-md-4">
                    <FormField id="personal-transaction-due-date" :label="t('due_date', 'Ngày đến hạn')" :error="form.errors.due_date">
                        <input id="personal-transaction-due-date" v-model="form.due_date" class="form-control" type="date">
                    </FormField>
                </div>
            </div>
            <FormField id="personal-transaction-reference" :label="t('reference', 'Tham chiếu')" :error="form.errors.reference">
                <input id="personal-transaction-reference" v-model="form.reference" class="form-control" maxlength="255" data-testid="personal-transaction-reference">
            </FormField>
            <FormField id="personal-transaction-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="personal-transaction-description" v-model="form.description" class="form-control" rows="2" />
            </FormField>
            <FormField id="personal-transaction-receipt" :label="t('receipt', 'Biên lai')" :error="form.errors.receipt">
                <AppFileInput id="personal-transaction-receipt" class="form-control" type="file" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" @input="form.receipt = $event.target.files[0]" />
            </FormField>
        </FormModalShell>

        <ScheduledPaymentDialog v-if="payment" :transaction="payment.transaction" :accounts="accounts" :url="payment.url" @close="payment = null" />
        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" :tone="pendingConfirmation?.tone" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
