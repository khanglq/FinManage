<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Coins, Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import GoalProgressHistory from '../../Components/GoalProgressHistory.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../i18n';
import { newGoalProgressIntent } from '../../composables/goalProgressIntent';

const props = defineProps({
    goals: { type: Array, default: () => [] },
    accounts: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const page = usePage();
const showFormModal = ref(false);
const showDepositModal = ref(false);
const editingId = ref(null);
const depositGoalId = ref(null);
const pendingConfirmation = ref(null);
const accountOptions = props.accounts.map((account) => ({ value: String(account.id), label: account.name }));
const form = useForm({
    account_id: '',
    name: '',
    opening_amount: '0.000',
    target_amount: '',
    deposit_amount: '0.000',
    target_date: '',
    date_resolutions: {},
    description: '',
    scope_settings_version: Number(page.props.activeScope?.settingsVersion ?? 0),
});
const depositForm = useForm({ amount: '', recorded_on: '', idempotency_key: '', date_resolutions: {}, scope_settings_version: Number(page.props.activeScope?.settingsVersion ?? 0) });
const dateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });
const depositDateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });

function resetDateChoice() {
    form.date_resolutions = {};
    dateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices(deposit = false) {
    const choiceRef = deposit ? depositDateChoice : dateChoice;
    const activeForm = deposit ? depositForm : form;
    const field = deposit ? 'recorded_on' : 'target_date';
    const state = choiceRef.value;
    const date = activeForm[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    activeForm.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const params = new URLSearchParams({ date, time, scope_settings_version: String(activeForm.scope_settings_version) });
        const response = await fetch(`/personal/finance/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (choiceRef.value !== state || activeForm[field] !== date || state.time !== time.slice(0, 5)) return;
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
    form.date_resolutions = { target_date: { time: `${dateChoice.value.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}

function resetForm() {
    editingId.value = null;
    form.reset();
    resetDateChoice();
    form.scope_settings_version = Number(page.props.activeScope?.settingsVersion ?? 0);
    form.opening_amount = '0.000';
    form.deposit_amount = '0.000';
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(goal) {
    resetDateChoice();
    form.clearErrors();
    editingId.value = goal.id;
    form.scope_settings_version = Number(page.props.activeScope?.settingsVersion ?? 0);
    form.account_id = goal.account_id ? String(goal.account_id) : '';
    form.name = goal.name;
    form.opening_amount = goal.opening_amount || '0.000';
    form.target_amount = goal.target_amount;
    form.deposit_amount = goal.deposit_amount || '0.000';
    form.target_date = goal.target_date ? String(goal.target_date).slice(0, 10) : '';
    form.description = goal.description || '';
    showFormModal.value = true;
}

function closeFormModal() {
    showFormModal.value = false;
    resetForm();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeFormModal };
    form.transform((data) => {
        if (!editingId.value) return data;
        const { deposit_amount, ...rest } = data;
        return rest;
    });

    if (editingId.value) {
        form.put(`/personal/finance/goals/${editingId.value}`, options);
        return;
    }

    form.post('/personal/finance/goals', options);
}

function openDeposit(goal) {
    depositGoalId.value = goal.id;
    depositForm.reset();
    depositDateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
    depositForm.scope_settings_version = Number(page.props.activeScope?.settingsVersion ?? 0);
    Object.assign(depositForm, newGoalProgressIntent(page.props.activeScope));
    depositForm.clearErrors();
    showDepositModal.value = true;
}

function submitDeposit() {
    depositForm.post(`/personal/finance/goals/${depositGoalId.value}/deposit`, {
        preserveScroll: true,
        onSuccess: () => {
            showDepositModal.value = false;
            depositGoalId.value = null;
            depositForm.reset();
        },
    });
}

function destroyGoal(goal) {
    pendingConfirmation.value = {
        message: t('confirm_delete_goal', 'Xóa mục tiêu ":name"?').replace(':name', goal.name),
        confirmText: t('delete', 'Xóa'),
        tone: 'danger',
        action: () => router.delete(`/personal/finance/goals/${goal.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => openCreate());
</script>

<template>
    <AuthenticatedLayout :title="t('personal_goals', 'Mục tiêu cá nhân')" :subtitle="t('personal_goals_subtitle', 'Theo dõi các khoản tiết kiệm riêng')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" @click="openCreate">
                <Plus :size="16" />
                {{ t('add_goal', 'Thêm mục tiêu') }}
            </button>
        </template>

        <ContentCard :title="t('goals', 'Mục tiêu')" flush>
            <div v-if="goals.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('account', 'Tài khoản') }}</th>
                            <th class="text-end">{{ t('target_amount', 'Mục tiêu') }}</th>
                            <th class="text-end">{{ t('deposit_amount', 'Đã góp') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="goal in goals" :key="goal.id">
                            <td>{{ goal.name }}<GoalProgressHistory :entries="goal.progress_history" :currency="page.props.activeScope?.currency || 'UNKNOWN'" /></td>
                            <td>{{ goal.account?.name }}</td>
                            <td class="text-end"><MoneyText :amount="goal.target_amount" :currency="page.props.activeScope?.currency || 'UNKNOWN'" /></td>
                            <td class="text-end"><MoneyText :amount="goal.deposit_amount" :currency="page.props.activeScope?.currency || 'UNKNOWN'" /></td>
                            <td class="text-end">
                                <button class="btn btn-sm btn-outline-success me-1" type="button" @click="openDeposit(goal)">
                                    <Coins :size="15" />
                                </button>
                                <button class="btn btn-sm btn-outline-primary me-1" type="button" @click="edit(goal)">
                                    <Pencil :size="15" />
                                </button>
                                <button class="btn btn-sm btn-outline-danger" type="button" @click="destroyGoal(goal)">
                                    <Trash2 :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_goals', 'Chưa có mục tiêu cá nhân')" />
        </ContentCard>

        <FormModalShell testid="personal-goal-form-modal" :show="showFormModal" :title="editingId ? t('edit_goal', 'Sửa mục tiêu') : t('add_goal', 'Thêm mục tiêu')" :guard-form="form" :processing="form.processing" :submit-text="t('save', 'Lưu')" @close="closeFormModal" @submit="submit">
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="personal-goal-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id">
                <AppSelect id="personal-goal-account" v-model="form.account_id" :options="accountOptions" searchable />
            </FormField>
            <FormField id="personal-goal-name" :label="t('name', 'Tên')" :error="form.errors.name" required>
                <input id="personal-goal-name" v-model="form.name" class="form-control">
            </FormField>
            <FormField id="personal-goal-target" :label="t('target_amount', 'Số tiền mục tiêu')" :error="form.errors.target_amount" required>
                <input id="personal-goal-target" v-model="form.target_amount" class="form-control" type="number" step="0.001">
            </FormField>
            <FormField id="personal-goal-date" :label="t('target_date', 'Ngày mục tiêu')" :error="form.errors.target_date">
                <input id="personal-goal-date" v-model="form.target_date" class="form-control" type="date" @input="resetDateChoice">
            </FormField>

        </FormModalShell>

        <FormModalShell :show="showDepositModal" :title="t('goal_deposit', 'Góp thêm')" :guard-form="depositForm" :processing="depositForm.processing" :submit-text="t('save', 'Lưu')" @close="showDepositModal = false" @submit="submitDeposit">
            <div v-if="depositForm.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ depositForm.errors.scope_settings_version }}</div>
            <FormField id="personal-goal-deposit" :label="t('amount', 'Số tiền')" :error="depositForm.errors.amount" required>
                <input id="personal-goal-deposit" v-model="depositForm.amount" class="form-control" type="number" step="0.001">
            </FormField>
            <p v-if="depositForm.errors.recorded_on" class="text-danger" role="alert">{{ depositForm.errors.recorded_on }}</p>
            <p v-if="depositForm.errors.idempotency_key" class="text-danger" role="alert">{{ depositForm.errors.idempotency_key }}</p>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" :tone="pendingConfirmation?.tone" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
