<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../composables/scopeDate.js';
import AppFileInput from "../../Components/Form/AppFileInput.vue";
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import TransactionSplitEditor from '../../Components/Teams/TransactionSplitEditor.vue';
import MoneyText from '../../Components/MoneyText.vue';
import Pagination from '../../Components/Pagination.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ScheduledPaymentDialog from '../../Components/Form/ScheduledPaymentDialog.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    team: { type: Object, required: true },
    items: { type: Object, required: true },
    summary: { type: Object, default: null },
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    filters: { type: Object, default: () => ({}) },
    accounts: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
    active_members: { type: Array, default: () => [] },
    can_manage: { type: Boolean, default: false },
    can_create: { type: Boolean, default: false },
    can_update: { type: Boolean, default: false },
    can_delete: { type: Boolean, default: false },
});
const { t } = useI18nText();
const page = usePage();
const editingId = ref(null);
const editingCreatorId = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const payment = ref(null);
const archivedAccount = ref(null);
const archivedSubCategory = ref(null);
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
    splits_enabled: false,
    split_version: null,
    split_mode: 'equal',
    select_all_members: false,
    participant_ids: [],
    split_amounts: {},
});
const dateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });
const dateField = computed(() => form.type.startsWith('upcoming_') ? 'due_date' : 'transaction_date');

function resetDateChoice() {
    form.date_resolutions = {};
    dateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices() {
    const state = dateChoice.value;
    const field = dateField.value;
    const date = form[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    form.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const params = new URLSearchParams({ date, time, scope_settings_version: String(form.scope_settings_version) });
        const response = await fetch(`/teams/${encodeURIComponent(props.team.code)}/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (dateChoice.value !== state || dateField.value !== field || form[field] !== date || state.time !== time.slice(0, 5)) return;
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

function selectDateChoice(offset) {
    form.date_resolutions = { [dateField.value]: { time: `${dateChoice.value.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const typeOptions = computed(() => [
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
    { value: 'upcoming_income', label: t('upcoming_income', 'Thu dự kiến') },
    { value: 'upcoming_expense', label: t('upcoming_expense', 'Chi dự kiến') },
]);
const accountOptions = computed(() => {
    const options = props.accounts.map((item) => ({ value: String(item.id), label: item.name }));
    if (archivedAccount.value && !options.some((item) => item.value === String(archivedAccount.value.id))) {
        options.push({ value: String(archivedAccount.value.id), label: `${archivedAccount.value.name} (${t('status_archived', 'Đã lưu trữ')})` });
    }
    return options;
});
const selectedCurrency = computed(() => {
    const account = props.accounts.find((item) => String(item.id) === String(form.account_id))
        || (String(archivedAccount.value?.id) === String(form.account_id) ? archivedAccount.value : null);
    return account ? (account.currency || page.props.app?.currency || 'VND') : null;
});
const splitCreatorId = computed(() => editingId.value ? editingCreatorId.value : page.props.auth?.user?.id);
const subCategoryOptions = computed(() => {
    const options = props.sub_categories.map((item) => ({ value: String(item.id), label: item.display_name || item.name }));
    if (archivedSubCategory.value && !options.some((item) => item.value === String(archivedSubCategory.value.id))) {
        const item = archivedSubCategory.value;
        const name = item.category?.name ? `${item.category.name} / ${item.name}` : item.name;
        options.push({ value: String(item.id), label: `${name} (${t('status_archived', 'Đã lưu trữ')})` });
    }
    return options;
});

function resetForm() {
    editingId.value = null;
    editingCreatorId.value = null;
    archivedAccount.value = null;
    archivedSubCategory.value = null;
    form.reset();
    resetDateChoice();
    Object.assign(form, {
        type: 'expense',
        scope_settings_version: scopePage.props.activeScope?.settingsVersion ?? 0,
        transaction_date: scopeBusinessToday(scopePage.props.activeScope),
        splits_enabled: false,
        split_version: null,
        split_mode: 'equal',
        select_all_members: false,
        participant_ids: [],
        split_amounts: {},
    });
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(item) {
    resetDateChoice();
    form.clearErrors();
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion ?? 0;
    editingId.value = item.id;
    form.receipt = null;
    editingCreatorId.value = item.created_by_user_id;
    archivedAccount.value = item.account || null;
    archivedSubCategory.value = item.sub_category || null;
    const splits = item.team_splits || [];
    Object.assign(form, {
        type: item.type,
        account_id: String(item.account_id || ''),
        sub_category_id: String(item.sub_category_id || ''),
        name: item.name,
        amount: item.amount,
        transaction_date: String(item.transaction_date || '').slice(0, 10),
        due_date: String(item.due_date || '').slice(0, 10),
        reference: item.reference || '',
        description: item.description || '',
        splits_enabled: splits.length > 0,
        split_version: item.team_split_revisions?.[0]?.version ?? 0,
        split_mode: splits.length > 0 ? 'custom' : 'equal',
        participant_ids: splits.map((split) => split.member_user_id),
        split_amounts: Object.fromEntries(splits.map((split) => [split.member_user_id, split.amount])),
    });
    showFormModal.value = true;
}

function submit() {
    const base = `/teams/${encodeURIComponent(props.team.code)}/transactions`;
    const options = { preserveScroll: true, onSuccess: () => { showFormModal.value = false; resetForm(); } };
    form.transform(data => {
        const planned = data.type.startsWith('upcoming_');
        const normalized = { ...data, transaction_date: planned ? null : data.transaction_date,
            date_resolutions: Object.fromEntries(Object.entries(data.date_resolutions).filter(([key]) => key === (planned ? 'due_date' : 'transaction_date'))) };
        return editingId.value ? { ...normalized, _method: 'put' } : normalized;
    })
        .post(editingId.value ? `${base}/${editingId.value}` : base, options);
}

function destroyTransaction(item) {
    pendingConfirmation.value = {
        message: t('confirm_void_transaction', 'Hủy giao dịch ":name"? Giao dịch vẫn được giữ trong lịch sử.').replace(':name', item.name),
        confirmText: t('void_transaction', 'Hủy giao dịch'),
        action: () => router.delete(`/teams/${encodeURIComponent(props.team.code)}/transactions/${item.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['income', 'expense'], (type) => { if (props.can_create) { openCreate(); form.type = type; } });
</script>

<template>
    <AuthenticatedLayout :title="t('team_transactions', 'Giao dịch đội nhóm')" :subtitle="team.name">
        <template #actions>
            <button v-if="can_create" class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-transaction-add" @click="openCreate">
                <Plus :size="16" /> {{ t('add_transaction', 'Thêm giao dịch') }}
            </button>
        </template>

        <div v-if="unknown_currency_count" class="alert alert-warning" role="status">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</div>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" :data-testid="`team-transaction-summary-${currency}`">
            <div class="col-md-4"><MetricCard :label="t('total_income', 'Tổng thu')" :value="totals.income_total" :currency="currency" tone="success" /></div>
            <div class="col-md-4"><MetricCard :label="t('total_expense', 'Tổng chi')" :value="totals.expense_total" :currency="currency" tone="danger" /></div>
            <div class="col-md-4"><MetricCard :label="t('balance_delta', 'Chênh lệch')" :value="totals.balance" :currency="currency" tone="info" signed /></div>
        </div>

        <ContentCard :title="t('transaction_list', 'Danh sách giao dịch')" flush>
            <div v-if="items.data.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-transaction-table">
                    <thead><tr><th>{{ t('date', 'Ngày') }}</th><th>{{ t('name', 'Tên') }}</th><th>{{ t('category', 'Hạng mục') }}</th><th>{{ t('member_split', 'Phân bổ thành viên') }}</th><th class="text-end">{{ t('amount', 'Số tiền') }}</th><th v-if="can_update || can_delete" class="text-end">{{ t('actions', 'Thao tác') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="item in items.data" :key="item.id">
                            <td>{{ String((item.type?.startsWith('upcoming_') ? item.due_date : item.transaction_date) || '').slice(0, 10) || '—' }}</td>
                            <td><div class="fw-semibold">{{ item.name }}</div>
                                <a v-if="item.receipt_path" :href="`/teams/${encodeURIComponent(team.code)}/transactions/${item.id}/receipt`" target="_blank" rel="noopener noreferrer">{{ t('receipt', 'Chứng từ') }}</a>
                                <StatusBadge :tone="item.type.includes('income') ? 'success' : 'danger'">{{ typeOptions.find(option => option.value === item.type)?.label || item.type }}</StatusBadge> <StatusBadge v-if="item.is_voided" tone="neutral">{{ t('status_voided', 'Đã hủy') }}</StatusBadge></td>
                            <td>{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</td>
                            <td>
                                {{ item.team_splits?.length || 0 }}
                                <details v-if="item.team_split_revisions?.length" class="mt-1" :data-testid="`split-history-${item.id}`">
                                    <summary>{{ t('split_revision_history', 'Lịch sử phân bổ') }}</summary>
                                    <div v-for="revision in item.team_split_revisions" :key="revision.id" class="small border-top py-2">
                                        <strong>v{{ revision.version }} · {{ t('split_revision_' + revision.action, revision.action) }}</strong>
                                        <div>{{ revision.actor?.name || '—' }} · {{ revision.created_at }}</div>
                                        <div v-for="side in ['before', 'after']" :key="side">
                                            {{ t('split_' + side, side) }}:
                                            <span v-if="!revision[side + '_state']?.length">—</span>
                                            <span v-for="(split, index) in revision[side + '_state']" :key="split.id">
                                                {{ index ? '; ' : '' }}{{ split.member_name || `#${split.member_user_id}` }}: <MoneyText :amount="split.amount" :currency="item.resolved_currency" /> ({{ t('status_' + split.status, split.status) }})<template v-if="split.note"> — {{ split.note }}</template>
                                            </span>
                                        </div>
                                    </div>
                                </details>
                            </td>
                            <td class="text-end"><MoneyText :amount="item.amount" :currency="item.resolved_currency" /></td>
                            <td v-if="can_update || can_delete" class="text-end">
                                <template v-if="!item.is_voided">
                                <button v-if="can_update && item.status === 'upcoming'" class="btn btn-sm btn-outline-success me-1" type="button" @click="payment = item">{{ t('mark_paid', 'Đánh dấu đã thanh toán') }}</button>
                                <button v-if="can_update" class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('edit', 'Sửa')" @click="edit(item)"><Pencil :size="15" /></button>
                                <button v-if="can_delete" class="btn btn-sm btn-outline-danger" type="button" :title="t('void_transaction', 'Hủy giao dịch')" @click="destroyTransaction(item)"><Trash2 :size="15" /></button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <Pagination :links="items.links" />
            </div>
            <EmptyState v-else :title="t('empty_team_transactions', 'Chưa có giao dịch đội nhóm')" />
        </ContentCard>

        <FormModalShell :show="showFormModal" :title="editingId ? t('edit_transaction', 'Sửa giao dịch') : t('add_transaction', 'Thêm giao dịch')" :guard-form="form" :processing="form.processing" :submit-text="t('save', 'Lưu')" testid="team-transaction-form-modal" @close="showFormModal = false" @submit="submit">
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <div class="row g-3">
                <div class="col-md-6"><FormField id="team-transaction-type" :label="t('transaction_type', 'Loại giao dịch')" :error="form.errors.type" required><AppSelect id="team-transaction-type" v-model="form.type" :options="typeOptions" testid="team-transaction-type-select" /></FormField></div>
                <div class="col-md-6"><FormField id="team-transaction-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required><AppSelect id="team-transaction-account" v-model="form.account_id" :options="accountOptions" searchable testid="team-transaction-account-select" /></FormField></div>
            </div>
            <FormField id="team-transaction-category" :label="t('sub_category', 'Phân loại')" :error="form.errors.sub_category_id" required><AppSelect id="team-transaction-category" v-model="form.sub_category_id" :options="subCategoryOptions" searchable testid="team-transaction-sub-category-select" /></FormField>
            <FormField id="team-transaction-name" :label="t('transaction_name', 'Tên giao dịch')" :error="form.errors.name" required><input id="team-transaction-name" v-model="form.name" class="form-control" data-testid="team-transaction-name"></FormField>
            <div class="row g-3">
                <div class="col-md-6"><FormField id="team-transaction-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" :help="t('money_input_explanation')" required><input id="team-transaction-amount" v-model="form.amount" class="form-control" type="number" step="0.001" data-testid="team-transaction-amount"></FormField></div>
                <div v-if="dateField === 'transaction_date'" class="col-md-6"><FormField id="team-transaction-date" :label="t('transaction_date', 'Ngày giao dịch')" :error="form.errors.transaction_date" required><input id="team-transaction-date" v-model="form.transaction_date" class="form-control" type="date" @input="resetDateChoice"></FormField></div>
                <div v-else class="col-md-6"><FormField id="team-transaction-due" :label="t('planned_transaction_date')" :error="form.errors.due_date" required><input id="team-transaction-due" v-model="form.due_date" class="form-control" type="date" @input="resetDateChoice"></FormField></div>
            </div>
            <FormField id="team-transaction-receipt" :label="t('receipt', 'Chứng từ')" :error="form.errors.receipt">
                <AppFileInput id="team-transaction-receipt" type="file" class="form-control" accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf" @change="form.receipt = $event.target.files[0] ?? null" />
            </FormField>
            <div v-if="form.errors.split_version" class="invalid-feedback d-block">{{ form.errors.split_version }}</div>
            <TransactionSplitEditor :form="form" :members="active_members" :amount="form.amount" :currency="selectedCurrency" :creator-id="splitCreatorId" />
        </FormModalShell>

        <ScheduledPaymentDialog v-if="payment" :transaction="payment" :accounts="accounts" :url="`/teams/${encodeURIComponent(team.code)}/transactions/${payment.id}/pay`" @close="payment = null" />
        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
