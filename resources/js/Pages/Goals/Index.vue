<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Pencil, PlusCircle, Target, Trash2, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import GoalProgressHistory from '../../Components/GoalProgressHistory.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { newGoalProgressIntent } from '../../composables/goalProgressIntent';

const props = defineProps({ goals: Array, accounts: Array, goalBasePath: { type: String, required: true } });
const page = usePage();
const { t } = useI18nText();
const { can } = usePermissions();

const editingId = ref(null);
const depositGoal = ref(null);
const showFormModal = ref(false);
const showDepositModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    scope_settings_version: page.props.activeScope?.settingsVersion ?? 0,
    account_id: '',
    name: '',
    opening_amount: '0.000',
    target_amount: '',
    deposit_amount: '0.000',
    target_date: '',
    date_resolutions: {},
    status: 'active',
    description: '',
});
const depositForm = useForm({ amount: '', recorded_on: '', idempotency_key: '', date_resolutions: {}, scope_settings_version: page.props.activeScope?.settingsVersion ?? 0 });
const goalChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });
const depositChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });
function resetChoice(deposit = false) {
    const state = deposit ? depositChoice : goalChoice;
    const target = deposit ? depositForm : form;
    state.value = { time: '00:00', candidates: [], message: '', loading: false };
    target.date_resolutions = {};
}
async function findDateChoices(deposit = false) {
    const stateRef = deposit ? depositChoice : goalChoice;
    const target = deposit ? depositForm : form;
    const field = deposit ? 'recorded_on' : 'target_date';
    const state = stateRef.value;
    const date = target[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    target.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const params = new URLSearchParams({ date, time, scope_settings_version: String(target.scope_settings_version) });
        const response = await fetch(`${props.goalBasePath}/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (stateRef.value !== state || target[field] !== date || state.time !== time.slice(0, 5)) return;
        if (!response.ok) state.message = result.errors?.scope_settings_version?.[0] || result.errors?.time?.[0] || result.message || t('scope_date_choice_failed');
        else if (!result.date_exists) state.message = t('scope_date_choice_skipped_date');
        else if (result.midnight_candidates.length === 1) state.message = t('scope_date_choice_not_needed');
        else if (!result.candidates.length) state.message = t('scope_date_choice_no_time');
        else {
            state.candidates = result.candidates;
            state.message = t(result.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing');
        }
    } catch { state.message = t('scope_date_choice_failed'); }
    finally { state.loading = false; }
}
function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const totalTarget = computed(() => props.goals.reduce((sum, goal) => sum + Number(goal.target_amount || 0), 0));
const totalProgress = computed(() => props.goals.reduce((sum, goal) => sum + Number(goal.progress_amount || 0), 0));
const activeGoals = computed(() => props.goals.filter((goal) => goal.status === 'active').length);
const accountOptions = computed(() => [
    { value: '', label: t('no_account_attached', 'Không gắn tài khoản') },
    ...props.accounts.filter((account) => account.assignable !== false || (editingId.value && String(props.goals.find((goal) => goal.id === editingId.value)?.account_id) === String(account.id))).map((account) => ({
        value: String(account.id),
        label: `${account.name}${account.assignable === false ? ` (${t('goal_account_unavailable')})` : ''}`,
    })),
]);
const statusOptions = computed(() => [
    { value: 'active', label: t('active_goals', 'Đang thực hiện') },
    { value: 'completed', label: t('completed', 'Hoàn thành') },
    { value: 'archived', label: t('archived', 'Lưu trữ') },
]);
const copyText = computed(() => props.goals.map((goal) => [
    goal.name,
    goal.account?.name || '',
    goal.progress_amount,
    goal.target_amount,
    goal.progress_percent,
    goal.status,
].join('\t')).join('\n'));

function resetEditor() {
    editingId.value = null;
    form.reset();
    resetChoice();
    form.scope_settings_version = page.props.activeScope?.settingsVersion ?? 0;
    form.clearErrors();
}

function openCreate() {
    if (! can('goals.create')) {
        return;
    }

    resetEditor();
    showFormModal.value = true;
}

function closeFormModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeFormModal };
    form.transform((data) => {
        if (!editingId.value) return data;
        const { deposit_amount, ...rest } = data;
        return rest;
    });

    if (editingId.value) {
        form.put(`${props.goalBasePath}/${editingId.value}`, options);
        return;
    }

    form.post(props.goalBasePath, options);
}

function edit(goal) {
    if (! can('goals.update')) {
        return;
    }

    resetChoice();
    form.clearErrors();
    form.scope_settings_version = page.props.activeScope?.settingsVersion ?? 0;
    editingId.value = goal.id;
    form.account_id = goal.account_id ? String(goal.account_id) : '';
    form.name = goal.name;
    form.opening_amount = goal.opening_amount;
    form.target_amount = goal.target_amount;
    form.deposit_amount = goal.deposit_amount;
    form.target_date = goal.target_date ? String(goal.target_date).slice(0, 10) : '';
    form.status = goal.status;
    form.description = goal.description || '';
    showFormModal.value = true;
}

function openDeposit(goal) {
    if (! can('goals.deposit')) {
        return;
    }

    depositGoal.value = goal;
    depositForm.reset();
    resetChoice(true);
    depositForm.scope_settings_version = page.props.activeScope?.settingsVersion ?? 0;
    Object.assign(depositForm, newGoalProgressIntent(page.props.activeScope));
    depositForm.clearErrors();
    showDepositModal.value = true;
}

function closeDepositModal() {
    showDepositModal.value = false;
    depositGoal.value = null;
    depositForm.reset();
}

function deposit() {
    if (! depositGoal.value) {
        return;
    }

    depositForm.post(`${props.goalBasePath}/${depositGoal.value.id}/deposit`, {
        preserveScroll: true,
        onSuccess: closeDepositModal,
    });
}

function destroyGoal(goal) {
    if (! can('goals.delete')) {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_hide_goal', 'Ẩn mục tiêu ":name"?').replace(':name', goal.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${props.goalBasePath}/${goal.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function goalTone(goal) {
    if (goal.status === 'completed' || Number(goal.progress_percent) >= 100) {
        return 'success';
    }

    if (goal.status === 'archived') {
        return 'neutral';
    }

    return 'info';
}

function openCreateFromQuery(url) {
    const params = new URLSearchParams((url || '').split('?')[1] || '');

    if (params.get('create') && can('goals.create')) {
        openCreate();
    }
}

watch(() => page.url, openCreateFromQuery, { immediate: true });
</script>

<template>
    <AuthenticatedLayout :title="t('goals_full', 'Mục tiêu tài chính')" :subtitle="t('goals_subtitle', 'Theo dõi tiến độ tiết kiệm và các khoản cần tích lũy')">
        <div class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :label="t('total_goals', 'Tổng mục tiêu')" :value="totalTarget" tone="neutral" :icon="Target" /></div>
            <div class="col-md-4"><MetricCard :label="t('saved_total', 'Đã tích lũy')" :value="totalProgress" tone="success" :icon="WalletCards" /></div>
            <div class="col-md-4"><MetricCard :label="t('active_goals', 'Đang thực hiện')" :value="activeGoals" tone="info" :icon="Target" :money="false" /></div>
        </div>

        <ContentCard :title="t('goal_progress', 'Tiến độ mục tiêu')" :subtitle="t('goal_progress_card_subtitle', 'Nạp thêm tiền trực tiếp vào từng mục tiêu')">
            <template #actions>
                <TableToolbar>
                    <template #primary>
                        <AppButton v-if="can('goals.create')" type="button" data-testid="goal-add-action" @click="openCreate">
                            <PlusCircle :size="15" />
                            {{ t('add_goal', 'Thêm mục tiêu') }}
                        </AppButton>
                    </template>
                    <ExportActions v-if="can('reports.export')" :copy-text="copyText" />
                </TableToolbar>
            </template>
            <div class="compact-list">
                <div v-for="goal in goals" :key="goal.id" class="compact-list-item">
                    <div class="d-flex justify-content-between gap-3">
                        <div>
                            <strong>{{ goal.name }}</strong>
                            <div class="small text-muted">{{ goal.account?.name || t('no_account_attached', 'Không gắn tài khoản') }} · {{ goal.target_date ? String(goal.target_date).slice(0, 10) : t('no_deadline', 'Chưa có hạn') }}</div>
                        </div>
                        <div class="d-flex align-items-start gap-1">
                            <StatusBadge :tone="goalTone(goal)">{{ goal.progress_percent }}%</StatusBadge>
                            <IconButton v-if="can('goals.deposit')" variant="outline-success" :title="t('deposit_money', 'Nạp tiền')" @click="openDeposit(goal)">
                                <PlusCircle :size="15" />
                            </IconButton>
                            <IconButton v-if="can('goals.update')" variant="outline-primary" :title="t('edit', 'Sửa')" @click="edit(goal)">
                                <Pencil :size="15" />
                            </IconButton>
                            <IconButton v-if="can('goals.delete')" variant="outline-danger" :title="t('hide', 'Ẩn')" @click="destroyGoal(goal)">
                                <Trash2 :size="15" />
                            </IconButton>
                        </div>
                    </div>
                    <div class="small text-muted my-2">
                        <MoneyText :amount="goal.progress_amount" :currency="page.props.activeScope?.currency || 'UNKNOWN'" /> / <MoneyText :amount="goal.target_amount" :currency="page.props.activeScope?.currency || 'UNKNOWN'" />
                    </div>
                    <div class="progress mb-2" style="height: 8px;">
                        <div class="progress-bar bg-success" :style="{ width: `${goal.progress_percent}%` }" />
                    </div>
                    <span class="small">{{ t('remaining', 'Còn lại') }} <MoneyText :amount="goal.remaining_amount" :currency="page.props.activeScope?.currency || 'UNKNOWN'" /></span>
                    <GoalProgressHistory :entries="goal.progress_history" :currency="page.props.activeScope?.currency || 'UNKNOWN'" />
                </div>
                <EmptyState v-if="goals.length === 0" :title="t('empty_goals', 'Chưa có mục tiêu')" :message="t('empty_goals_message', 'Tạo mục tiêu để theo dõi tiến độ tích lũy.')" />
            </div>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('goals.update') : can('goals.create'))"
            :title="editingId ? t('edit_goal', 'Sửa mục tiêu') : t('add_goal', 'Thêm mục tiêu')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_goal', 'Lưu mục tiêu')"
            testid="goal-form-modal"
            @close="closeFormModal"
            @submit="submit"
        >
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="goal-name" :label="t('goal_name', 'Tên mục tiêu')" :error="form.errors.name" required>
                <input id="goal-name" v-model="form.name" class="form-control" :placeholder="t('goal_name', 'Tên mục tiêu')">
            </FormField>
            <FormField id="goal-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id">
                <AppSelect
                    id="goal-account"
                    v-model="form.account_id"
                    :options="accountOptions"
                    :placeholder="t('no_account_attached', 'Không gắn tài khoản')"
                    searchable
                    testid="goal-account-select"
                />
            </FormField>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="goal-opening" :label="t('opening_amount', 'Ban đầu')" :error="form.errors.opening_amount">
                        <input id="goal-opening" v-model="form.opening_amount" class="form-control" type="number" step="0.001" :placeholder="t('opening_amount', 'Ban đầu')">
                    </FormField>
                </div>
                <div v-if="!editingId" class="col-md-6">
                    <FormField id="goal-deposit" :label="t('deposit_amount', 'Đã nạp')" :error="form.errors.deposit_amount">
                        <input id="goal-deposit" v-model="form.deposit_amount" class="form-control" type="number" step="0.001" :placeholder="t('deposit_amount', 'Đã nạp')">
                    </FormField>
                </div>
            </div>
            <FormField id="goal-target" :label="t('target_amount', 'Số tiền mục tiêu')" :error="form.errors.target_amount" required>
                <input id="goal-target" v-model="form.target_amount" class="form-control" type="number" step="0.001" :placeholder="t('target_amount', 'Số tiền mục tiêu')">
            </FormField>
            <FormField id="goal-date" :label="t('target_date', 'Ngày mục tiêu')" :error="form.errors.target_date">
                <input id="goal-date" v-model="form.target_date" class="form-control" type="date" @input="resetChoice()">
            </FormField>

            <FormField id="goal-status" :label="t('status', 'Trạng thái')" :error="form.errors.status">
                <AppSelect
                    id="goal-status"
                    v-model="form.status"
                    :options="statusOptions"
                    :placeholder="t('status', 'Trạng thái')"
                    testid="goal-status-select"
                />
            </FormField>
            <FormField id="goal-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="goal-description" v-model="form.description" class="form-control" rows="2" :placeholder="t('notes', 'Ghi chú')" />
            </FormField>
        </FormModalShell>

        <FormModalShell
            :show="showDepositModal && can('goals.deposit')"
            :title="depositGoal ? t('deposit_money_to_goal', 'Nạp tiền: :name').replace(':name', depositGoal.name) : t('deposit_money', 'Nạp tiền')"
            :guard-form="depositForm" :processing="depositForm.processing"
            :submit-text="t('deposit_money', 'Nạp tiền')"
            testid="goal-deposit-modal"
            @close="closeDepositModal"
            @submit="deposit"
        >
            <div v-if="depositForm.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ depositForm.errors.scope_settings_version }}</div>
            <FormField id="goal-deposit-amount" :label="t('goal_deposit_amount', 'Số tiền nạp')" :error="depositForm.errors.amount" required>
                <input id="goal-deposit-amount" v-model="depositForm.amount" class="form-control" type="number" step="0.001" :placeholder="t('goal_deposit_amount', 'Số tiền nạp')">
            </FormField>
            <p v-if="depositForm.errors.recorded_on" class="text-danger" role="alert">{{ depositForm.errors.recorded_on }}</p>
            <p v-if="depositForm.errors.idempotency_key" class="text-danger" role="alert">{{ depositForm.errors.idempotency_key }}</p>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
    </AuthenticatedLayout>
</template>
