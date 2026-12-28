<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../composables/scopeDate.js';
import AppFileInput from "../../Components/Form/AppFileInput.vue";
import { computed, reactive, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import FormField from '../../Components/Form/FormField.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import FilterBar from '../../Components/Ui/FilterBar.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import Pagination from '../../Components/Pagination.vue';
import MoneyText from '../../Components/MoneyText.vue';
import CsvImportWizard from '../../Components/CsvImportWizard.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ScheduledPaymentDialog from '../../Components/Form/ScheduledPaymentDialog.vue';
import { useI18nText } from '../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    organization: { type: Object, required: true },
    items: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    filter_accounts: { type: Array, default: () => [] },
    filter_sub_categories: { type: Array, default: () => [] },
    filters: { type: Object, default: () => ({}) },
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    can_create: { type: Boolean, default: false },
    can_update: { type: Boolean, default: false },
    can_delete: { type: Boolean, default: false },
    can_pay: { type: Boolean, default: false },
    can_import: { type: Boolean, default: false },
    can_export: { type: Boolean, default: false },
    can_setup: { type: Boolean, default: false },
});

const { t } = useI18nText();
const page = usePage();
const showForm = ref(false);
const showImport = ref(false);
const editing = ref(null);
const confirmation = ref(null);
const payment = ref(null);
const accountSearch = ref('');
const categorySearch = ref('');
const transactionUrl = `/organizations/${encodeURIComponent(props.organization.code)}/transactions`;
const exportUrl = computed(() => {
    const params = new URLSearchParams({ include_voided: '1' });
    Object.entries(props.filters).forEach(([key, value]) => { if (value != null && value !== '') params.set(key, String(value)); });
    return `${transactionUrl}/export?${params}`;
});
const copyText = computed(() => props.items.data.map(item => [item.date, item.name, item.account, item.category,
    t(item.type, item.type), item.amount, item.currency, item.is_voided ? t('status_voided') : t(`status_${item.status}`, item.status)].join('\t')).join('\n'));
const filterForm = reactive({ search: props.filters.search || '', date_from: props.filters.date_from || '', date_to: props.filters.date_to || '',
    type: props.filters.type || '', account_id: String(props.filters.account_id || ''), sub_category_id: String(props.filters.sub_category_id || '') });
const filterTypes = computed(() => [{ value: '', label: t('all_types') }, ...['income', 'expense', 'upcoming_income', 'upcoming_expense']
    .map(value => ({ value, label: t(value) }))]);
const filterAccounts = computed(() => [{ value: '', label: t('all_accounts') }, ...props.filter_accounts.map(account => ({ value: String(account.id), label: account.name }))]);
const filterCategories = computed(() => [{ value: '', label: t('all_sub_categories') }, ...props.filter_sub_categories.map(category => ({ value: String(category.id), label: category.display_name }))]);
function applyFilters() { router.get(transactionUrl, filterForm, { preserveState: true, replace: true }); }
function resetFilters() {
    Object.assign(filterForm, { search: '', date_from: '', date_to: '', type: '', account_id: '', sub_category_id: '' });
    router.get(transactionUrl, {}, { preserveState: true, replace: true });
}
const accountSetup = useForm({ name: '', currency: page.props.activeScope?.currency || '', opening_balance: '0' });
const categorySetup = useForm({ category_name: '', leaf_name: '', type: 'expense' });
const setupUrl = `/organizations/${encodeURIComponent(props.organization.code)}/finance-setup`;
function submitAccount() {
    accountSetup.post(`${setupUrl}/accounts`, { preserveScroll: true, onSuccess: () => accountSetup.reset() });
}
function submitCategory() {
    categorySetup.post(`${setupUrl}/categories`, { preserveScroll: true, onSuccess: () => categorySetup.reset() });
}
const form = useForm({
    scope_settings_version: scopePage.props.activeScope?.settingsVersion ?? 0,
    type: 'expense',
    account_id: '',
    sub_category_id: '',
    name: '',
    amount: '',
    transaction_date: scopeBusinessToday(scopePage.props.activeScope),
    due_date: '',
    date_resolutions: {},
    reference: '',
    description: '',
    receipt: null,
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
        const response = await fetch(`/organizations/${encodeURIComponent(props.organization.code)}/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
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
const categories = computed(() => props.sub_categories.filter(category =>
    category.assignable && category.category?.type === (form.type.includes('income') ? 'income' : 'expense'),
));
const normalizeSearch = value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/đ/g, 'd').trim();
const filteredAccounts = computed(() => props.accounts.filter(account =>
    Number(account.id) === Number(form.account_id) || normalizeSearch(`${account.name} (${account.currency})`).includes(normalizeSearch(accountSearch.value)),
));
const filteredCategories = computed(() => categories.value.filter(category =>
    Number(category.id) === Number(form.sub_category_id) || normalizeSearch(category.display_name).includes(normalizeSearch(categorySearch.value)),
));

function openCreate() {
    editing.value = null;
    form.reset();
    resetDateChoice('transaction_date');
    resetDateChoice('due_date');
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion ?? 0;
    form.type = filterForm.type || 'expense';
    accountSearch.value = '';
    categorySearch.value = '';
    form.clearErrors();
    showForm.value = true;
}

function openEdit(item) {
    editing.value = item;
    form.reset();
    resetDateChoice('transaction_date');
    resetDateChoice('due_date');
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion ?? 0;
    accountSearch.value = '';
    categorySearch.value = '';
    form.clearErrors();
    Object.assign(form, { type: item.type, account_id: item.account_id, sub_category_id: item.sub_category_id,
        name: item.name, amount: item.amount, transaction_date: item.date, due_date: item.due_date || '',
        reference: item.reference || '', description: item.description || '', receipt: null });
    showForm.value = true;
}

function submit() {
    const account = props.accounts.find(item => String(item.id) === String(form.account_id));
    const url = editing.value ? `${transactionUrl}/${editing.value.id}` : transactionUrl;
    form.transform(data => {
        const planned = data.type.startsWith('upcoming_');
        return { ...data, transaction_date: planned ? null : data.transaction_date,
            date_resolutions: Object.fromEntries(Object.entries(data.date_resolutions).filter(([key]) => key === (planned ? 'due_date' : 'transaction_date'))),
            expected_account_currency: account?.currency, ...(editing.value ? { _method: 'put' } : {}) };
    })
        .post(url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                showForm.value = false;
                form.reset();
                editing.value = null;
            },
        });
}

function confirmAction(item, action) {
    if (action === 'pay') {
        payment.value = { transaction: item, url: `${transactionUrl}/${item.id}/pay` };
        return;
    }
    confirmation.value = { message: (action === 'receipt' ? t('confirm_detach_receipt')
        : t('confirm_void_transaction', 'Hủy giao dịch ":name"?')).replace(':name', item.name), item, action };
}

function confirmPendingAction() {
    const current = confirmation.value;
    confirmation.value = null;
    router.delete(`${transactionUrl}/${current.item.id}${current.action === 'receipt' ? '/receipt' : ''}`, { preserveScroll: true });
}

function editable(item) {
    return props.accounts.some(account => Number(account.id) === Number(item.account_id))
        && props.sub_categories.some(category => Number(category.id) === Number(item.sub_category_id) && category.assignable);
}
</script>

<template>
    <AuthenticatedLayout :title="t(filters.type || 'transactions')" :subtitle="organization.name">
        <p v-if="unknown_currency_count" role="status" class="alert alert-warning">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</p>
        <div v-for="(summary, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" data-testid="organization-transaction-summary">
            <div class="col-md-4"><MetricCard :label="t('total_income')" :value="summary.income_total" :currency="currency" tone="success" /></div>
            <div class="col-md-4"><MetricCard :label="t('total_expense')" :value="summary.expense_total" :currency="currency" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :label="t('balance_delta')" :value="summary.balance" :currency="currency" tone="info" signed /></div>
        </div>
        <div v-if="page.props.errors?.transaction || page.props.errors?.account_id || page.props.errors?.sub_category_id" class="alert alert-danger" role="alert">{{ page.props.errors.transaction || page.props.errors.account_id || page.props.errors.sub_category_id }}</div>
        <details v-if="can_setup" class="card mb-3" data-testid="organization-finance-setup">
            <summary class="card-header" role="button">{{ t('organization_finance_setup', 'Chuẩn bị tài khoản và phân loại') }}</summary>
            <div class="card-body row g-4">
                <form class="col-lg-6" @submit.prevent="submitAccount">
                    <h2 class="h6">{{ t('add_account', 'Thêm tài khoản') }}</h2>
                    <FormField id="organization-setup-account-name" :label="t('account_name', 'Tên tài khoản')" :error="accountSetup.errors.name" required>
                        <input id="organization-setup-account-name" v-model="accountSetup.name" class="form-control" required>
                    </FormField>
                    <p v-if="accountSetup.errors.currency" class="text-danger mb-0" role="alert">{{ accountSetup.errors.currency }}</p>
                    <FormField id="organization-setup-opening" :label="`${t('opening_balance')} (${accountSetup.currency || '—'})`" :error="accountSetup.errors.opening_balance" required>
                        <input id="organization-setup-opening" v-model="accountSetup.opening_balance" class="form-control" type="number" step="0.001" required>
                    </FormField>
                    <button type="submit" class="btn btn-outline-primary" :disabled="accountSetup.processing" data-testid="organization-setup-account-submit">{{ t('save_account', 'Lưu tài khoản') }}</button>
                </form>
                <form class="col-lg-6" @submit.prevent="submitCategory">
                    <h2 class="h6">{{ t('add_category', 'Thêm danh mục') }}</h2>
                    <FormField id="organization-setup-category-name" :label="t('category_name', 'Tên danh mục')" :error="categorySetup.errors.category_name" required>
                        <input id="organization-setup-category-name" v-model="categorySetup.category_name" class="form-control" required>
                    </FormField>
                    <FormField id="organization-setup-leaf-name" :label="t('sub_category', 'Phân loại')" :error="categorySetup.errors.leaf_name" required>
                        <input id="organization-setup-leaf-name" v-model="categorySetup.leaf_name" class="form-control" required>
                    </FormField>
                    <FormField id="organization-setup-category-type" :label="t('transaction_type', 'Loại giao dịch')" :error="categorySetup.errors.type" required>
                        <select id="organization-setup-category-type" v-model="categorySetup.type" class="form-select"><option value="expense">{{ t('expense', 'Chi') }}</option><option value="income">{{ t('income', 'Thu') }}</option></select>
                    </FormField>
                    <button type="submit" class="btn btn-outline-primary" :disabled="categorySetup.processing" data-testid="organization-setup-category-submit">{{ t('save_category', 'Lưu danh mục') }}</button>
                </form>
            </div>
        </details>
        <div class="d-flex flex-wrap justify-content-end gap-2 mb-3">
            <ExportActions v-if="can_export" :csv-url="exportUrl" :copy-text="copyText" csv-testid="organization-transaction-export" />
            <button v-if="can_import" class="btn btn-outline-primary" type="button" data-testid="organization-transaction-import" @click="showImport = true">
                {{ t('import_csv', 'Nhập CSV') }}
            </button>
            <button v-if="can_create" class="btn btn-primary" type="button" data-testid="organization-transaction-add" @click="openCreate">
                {{ t('add_transaction', 'Thêm giao dịch') }}
            </button>
        </div>
        <FilterBar dense class="mb-3" data-testid="organization-transaction-filters" @submit.prevent="applyFilters">
            <div><label for="organization-filter-search" class="form-label small">{{ t('search') }}</label><input id="organization-filter-search" v-model="filterForm.search" class="form-control"></div>
            <div><label for="organization-filter-from" class="form-label small">{{ t('date_from') }}</label><input id="organization-filter-from" v-model="filterForm.date_from" class="form-control" type="date"></div>
            <div><label for="organization-filter-to" class="form-label small">{{ t('date_to') }}</label><input id="organization-filter-to" v-model="filterForm.date_to" class="form-control" type="date"></div>
            <div><label for="organization-filter-type" class="form-label small">{{ t('type') }}</label><AppSelect id="organization-filter-type" v-model="filterForm.type" :options="filterTypes" testid="organization-filter-type-select" /></div>
            <div><label for="organization-filter-account" class="form-label small">{{ t('account') }}</label><AppSelect id="organization-filter-account" v-model="filterForm.account_id" :options="filterAccounts" testid="organization-filter-account-select" /></div>
            <div><label for="organization-filter-category" class="form-label small">{{ t('sub_category') }}</label><AppSelect id="organization-filter-category" v-model="filterForm.sub_category_id" :options="filterCategories" testid="organization-filter-category-select" /></div>
            <template #actions><button class="btn btn-outline-primary">{{ t('filter') }}</button><button class="btn btn-light" type="button" @click="resetFilters">{{ t('clear_filters') }}</button></template>
        </FilterBar>
        <div v-if="page.props.errors?.date_from || page.props.errors?.date_to" class="alert alert-danger" role="alert">{{ page.props.errors.date_from || page.props.errors.date_to }}</div>
        <div class="table-responsive">
            <table class="table align-middle">
                <thead>
                    <tr>
                        <th>{{ t('date', 'Ngày') }}</th>
                        <th>{{ t('transaction_name', 'Tên giao dịch') }}</th>
                        <th>{{ t('account', 'Tài khoản') }}</th>
                        <th>{{ t('sub_category', 'Phân loại') }}</th>
                        <th>{{ t('transaction_type', 'Loại giao dịch') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in items.data" :key="item.id">
                        <td>{{ item.date }}</td>
                        <td>
                            {{ item.name }} <span v-if="item.is_voided">{{ t('status_voided', 'Đã hủy') }}</span>
                            <a v-if="item.has_receipt" :href="`/organizations/${encodeURIComponent(organization.code)}/transactions/${item.id}/receipt`" target="_blank" rel="noopener">
                                {{ t('receipt', 'Biên lai') }}
                            </a>
                        </td>
                        <td>{{ item.account }}</td>
                        <td>{{ item.category }}</td>
                        <td>{{ t(item.type, item.type) }}</td>
                        <td>{{ item.is_voided ? t('status_voided', 'Đã hủy') : t('status_' + item.status, item.status) }}</td>
                        <td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency" /></td>
                        <td class="text-end">
                            <div v-if="!item.is_voided && !item.is_operation" class="d-inline-flex gap-1">
                                <button v-if="can_update && editable(item)" type="button" class="btn btn-sm btn-outline-primary" :data-testid="`organization-transaction-edit-${item.id}`" @click="openEdit(item)">{{ t('edit', 'Sửa') }}</button>
                                <button v-if="can_update && item.has_receipt && editable(item)" type="button" class="btn btn-sm btn-outline-secondary" :data-testid="`organization-transaction-detach-receipt-${item.id}`" @click="confirmAction(item, 'receipt')">{{ t('detach_receipt') }}</button>
                                <button v-if="can_pay && ['upcoming', 'pending'].includes(item.status) && item.type.startsWith('upcoming_')" type="button" class="btn btn-sm btn-outline-success" :data-testid="`organization-transaction-pay-${item.id}`" @click="confirmAction(item, 'pay')">{{ t('pay', 'Thanh toán') }}</button>
                                <button v-if="can_delete" type="button" class="btn btn-sm btn-outline-danger" :data-testid="`organization-transaction-void-${item.id}`" @click="confirmAction(item, 'void')">{{ t('void_transaction', 'Hủy giao dịch') }}</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <Pagination :links="items.links" />
        </div>
        <FormModalShell :show="showForm" :title="editing ? t('edit_transaction', 'Sửa giao dịch') : t('add_transaction', 'Thêm giao dịch')" :guard-form="form"
            :processing="form.processing" :submit-text="t('save_transaction', 'Lưu giao dịch')"
            testid="organization-transaction-form" @close="showForm = false" @submit="submit">
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="organization-transaction-type" :label="t('transaction_type', 'Loại giao dịch')" :error="form.errors.type" required>
                <select id="organization-transaction-type" v-model="form.type" class="form-select" @change="form.sub_category_id = ''; categorySearch = ''">
                    <option v-if="!editing || !editing.type.startsWith('upcoming_')" value="expense">{{ t('expense', 'Chi') }}</option>
                    <option v-if="!editing || !editing.type.startsWith('upcoming_')" value="income">{{ t('income', 'Thu') }}</option>
                    <option v-if="!editing || editing.type.startsWith('upcoming_')" value="upcoming_expense">{{ t('upcoming_expense', 'Chi dự kiến') }}</option>
                    <option v-if="!editing || editing.type.startsWith('upcoming_')" value="upcoming_income">{{ t('upcoming_income', 'Thu dự kiến') }}</option>
                </select>
            </FormField>
            <FormField id="organization-transaction-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required>
                <input v-model="accountSearch" type="search" class="form-control mb-2" :placeholder="`${t('search')} ${t('account')}`" :aria-label="`${t('search')} ${t('account')}`" data-testid="organization-transaction-account-search">
                <select id="organization-transaction-account" v-model="form.account_id" class="form-select">
                    <option value="">{{ t('select_account', 'Chọn tài khoản') }}</option>
                    <option v-for="account in filteredAccounts" :key="account.id" :value="account.id">{{ account.name }} ({{ account.currency }})</option>
                </select>
            </FormField>
            <FormField id="organization-transaction-category" :label="t('sub_category', 'Phân loại')" :error="form.errors.sub_category_id" required>
                <input v-model="categorySearch" type="search" class="form-control mb-2" :placeholder="`${t('search')} ${t('sub_category')}`" :aria-label="`${t('search')} ${t('sub_category')}`" data-testid="organization-transaction-category-search">
                <select id="organization-transaction-category" v-model="form.sub_category_id" class="form-select">
                    <option value="">{{ t('select_category', 'Chọn phân loại') }}</option>
                    <option v-for="category in filteredCategories" :key="category.id" :value="category.id">{{ category.display_name }}</option>
                </select>
            </FormField>
            <FormField id="organization-transaction-name" :label="t('transaction_name', 'Tên giao dịch')" :error="form.errors.name" required>
                <input id="organization-transaction-name" v-model="form.name" class="form-control">
            </FormField>
            <FormField id="organization-transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" :help="t('money_input_explanation')" required>
                <input id="organization-transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001">
            </FormField>
            <FormField v-if="!form.type.startsWith('upcoming_')" id="organization-transaction-date" :label="t('transaction_date', 'Ngày giao dịch')" :error="form.errors.transaction_date" required>
                <input id="organization-transaction-date" v-model="form.transaction_date" class="form-control" type="date" @input="resetDateChoice('transaction_date')">
            </FormField>
            <FormField v-else id="organization-transaction-due" :label="t('planned_transaction_date')" :error="form.errors.due_date" required>
                <input id="organization-transaction-due" v-model="form.due_date" class="form-control" type="date" @input="resetDateChoice('due_date')">
            </FormField>
            <FormField id="organization-transaction-reference" :label="t('reference', 'Tham chiếu')" :error="form.errors.reference">
                <input id="organization-transaction-reference" v-model="form.reference" class="form-control">
            </FormField>
            <FormField id="organization-transaction-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="organization-transaction-description" v-model="form.description" class="form-control" rows="2" />
            </FormField>
            <FormField id="organization-transaction-receipt" :label="t('receipt', 'Biên lai')" :error="form.errors.receipt">
                <AppFileInput id="organization-transaction-receipt" class="form-control" type="file" accept=".jpg,.jpeg,.png,.pdf" @change="form.receipt = $event.target.files[0]" />
            </FormField>
        </FormModalShell>
        <ConfirmDialog :show="Boolean(confirmation)" :message="confirmation?.message || ''" @cancel="confirmation = null" @confirm="confirmPendingAction" />
        <ScheduledPaymentDialog v-if="payment" :transaction="payment.transaction" :accounts="accounts" :url="payment.url" @close="payment = null" />
        <CsvImportWizard :show="showImport" :endpoint="`${transactionUrl}/import`" :template-url="`${transactionUrl}/import-template`"
            testid="organization-transaction-import-wizard" @close="showImport = false" @committed="router.reload({ only: ['items', 'summary_by_currency', 'unknown_currency_count'] })" />
    </AuthenticatedLayout>
</template>
