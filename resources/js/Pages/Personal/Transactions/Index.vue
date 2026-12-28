<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../../composables/scopeDate.js';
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

const scopePage = useScopePage();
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
    transaction_date: scopeBusinessToday(scopePage.props.activeScope),
    due_date: '',
    reference: '',
    description: '',
    receipt: null,
    date_resolutions: {},
    scope_settings_version: Number(scopePage.props.activeScope?.settingsVersion ?? 0),
});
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
        const response = await fetch(`/personal/finance/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (dateChoices.value[field] !== state || form[field] !== date || state.time !== time.slice(0, 5)) return;
        if (!response.ok) {
            state.message = result.errors?.scope_settings_version?.[0] || result.errors?.time?.[0] || result.message || t('scope_date_choice_failed');
        } else if (!result.date_exists) {
            state.message = t('scope_date_choice_skipped_date');
        } else if (result.midnight_candidates.length === 1) {
            state.message = t('scope_date_choice_not_needed');
        } else if (!result.candidates.length) {
            state.message = t('scope_date_choice_no_time');
        } else {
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
    const state = dateChoices.value[field];
    if (offset === '') return;
    form.date_resolutions = { ...form.date_resolutions,
        [field]: { time: `${state.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const filterForm = useForm({
    search: props.filters.search || '',
    type: props.filters.type || '',
    account_id: props.filters.account_id ? String(props.filters.account_id) : '',
    sub_category_id: props.filters.sub_category_id ? String(props.filters.sub_category_id) : '',
    date_from: props.filters.date_from || '',
    date_to: props.filters.date_to || '',
    report_view: props.filters.report_view || '',
    report_currency: props.filters.report_currency || '',
    report_direction: props.filters.report_direction || '',
    report_uncategorized: props.filters.report_uncategorized || '',
});

const typeLabels = computed(() => ({
    income: t('income', 'Thu'),
    expense: t('expense', 'Chi'),
    upcoming_income: t('upcoming_income', 'Thu dự kiến'),
    upcoming_expense: t('upcoming_expense', 'Chi dự kiến'),
}));
const typeOptions = computed(() => props.typeOptions.map((type) => ({ value: type, label: typeLabels.value[type] || type })));
const isPlanned = computed(() => form.type.startsWith('upcoming_'));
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
    resetDateChoice('transaction_date');
    resetDateChoice('due_date');
    form.type = 'expense';
    form.transaction_date = scopeBusinessToday(scopePage.props.activeScope);
    form.scope_settings_version = Number(scopePage.props.activeScope?.settingsVersion ?? 0);
    form.receipt = null;
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(item) {
    editingId.value = item.id;
    form.scope_settings_version = Number(scopePage.props.activeScope?.settingsVersion ?? 0);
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

    form.transform(data => {
        const planned = data.type.startsWith('upcoming_');
        const resolutions = Object.fromEntries(Object.entries(data.date_resolutions).filter(([key]) => key === (planned ? 'due_date' : 'transaction_date')));
        return { ...data, transaction_date: planned ? null : data.transaction_date, date_resolutions: resolutions,
            ...(editingId.value ? { _method: 'put' } : { expected_account_currency: props.accounts.find(account => String(account.id) === String(data.account_id))?.currency }) };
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

        <div v-if="filters.report_view === '1'" class="alert alert-info" role="status" data-testid="report-drilldown-context">
            <div class="mb-1">{{ t('report_drilldown_context', 'Đang xem các giao dịch cấu thành báo cáo.') }}</div>
            <div class="mb-1">
                <span v-if="filters.date_from || filters.date_to">{{ filters.date_from || '…' }} – {{ filters.date_to || '…' }} · </span>
                <span v-if="filters.report_direction">{{ t('report_drilldown_direction', 'Loại báo cáo: :type, bao gồm khoản dự kiến.').replace(':type', t(filters.report_direction)) }} · </span>
                <span v-if="filters.sub_category_id || filters.report_uncategorized">{{ t('report_drilldown_category', 'Đang áp dụng phân loại từ báo cáo.') }} · </span>
                <span>{{ t('currency', 'Tiền tệ') }}: {{ filters.report_currency }}.</span>
            </div>
            <a href="/personal/finance/transactions">{{ t('report_drilldown_all', 'Xem tất cả giao dịch') }}</a>
        </div>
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
                            <td>{{ dateValue(item.type?.startsWith('upcoming_') ? item.due_date : item.transaction_date) }}</td>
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
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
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
                    <FormField id="personal-transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" :help="t('money_input_explanation')" required>
                        <input id="personal-transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001" data-testid="personal-transaction-amount">
                    </FormField>
                </div>
                <div v-if="!isPlanned" class="col-md-4">
                    <FormField id="personal-transaction-date" :label="t('transaction_date', 'Ngày giao dịch')" :error="form.errors.transaction_date" required>
                        <input id="personal-transaction-date" v-model="form.transaction_date" class="form-control" type="date" @input="resetDateChoice('transaction_date')">
                    </FormField>
                </div>
                <div v-else class="col-md-4">
                    <FormField id="personal-transaction-due-date" :label="t('planned_transaction_date')" :error="form.errors.due_date" required>
                        <input id="personal-transaction-due-date" v-model="form.due_date" class="form-control" type="date" @input="resetDateChoice('due_date')">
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
