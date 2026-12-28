<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday, scopeMonthStart, formatScopeInstant, scopeInstantDate } from '../../../composables/scopeDate.js';
import { computed, nextTick, ref, watch } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import { CalendarCheck, Check, CreditCard, X } from '@lucide/vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../../Components/MoneyText.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import StatusBadge from '../../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    team: { type: Object, required: true },
    batches: { type: Array, default: () => [] },
    settlements: { type: Array, default: () => [] },
    pending_splits: { type: Array, default: () => [] },
    team_accounts: { type: Array, default: () => [] },
    team_income_sub_categories: { type: Array, default: () => [] },
    personal_accounts: { type: Array, default: () => [] },
    personal_expense_sub_categories: { type: Array, default: () => [] },
    can_manage: { type: Boolean, default: false },
    can_confirm: { type: Boolean, default: false },
    current_user_id: { type: Number, required: true },
    personal_settings_version: { type: Number, required: true },
});
const { t } = useI18nText();
const showCloseModal = ref(false);
const settlementPreview = ref(null);
const previewChanges = ref([]);
const previewWasChanged = ref(false);
const previewLoading = ref(false);
const payingSettlement = ref(null);
const pendingConfirmation = ref(null);
const reviewMessage = ref('');
const rejectingPayment = ref(null);
const adjustingSettlement = ref(null);
const rejectForm = useForm({ reason: '' });
const adjustmentForm = useForm({ idempotency_key: '', amount: '', reason: '' });
const closeForm = useForm({
    period_start: scopeMonthStart(scopePage.props.activeScope),
    period_end: scopeBusinessToday(scopePage.props.activeScope),
    date_resolutions: {},
    scope_settings_version: scopePage.props.activeScope?.settingsVersion,
    expected_preview: '',
});
const dateChoices = ref({
    period_start: { time: '00:00', candidates: [], message: '', loading: false },
    period_end: { time: '00:00', candidates: [], message: '', loading: false },
});

function resetDateChoice(field) {
    const choices = { ...closeForm.date_resolutions };
    delete choices[field];
    closeForm.date_resolutions = choices;
    dateChoices.value[field] = { time: '00:00', candidates: [], message: '', loading: false };
    settlementPreview.value = null;
    closeForm.expected_preview = '';
}

async function findDateChoices(field) {
    const state = dateChoices.value[field];
    const date = closeForm[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    const choices = { ...closeForm.date_resolutions };
    delete choices[field];
    closeForm.date_resolutions = choices;
    settlementPreview.value = null;
    closeForm.expected_preview = '';
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const { data } = await axios.get(`/teams/${encodeURIComponent(props.team.code)}/settlements/date-resolution`, {
            params: { date, time, scope_settings_version: closeForm.scope_settings_version },
        });
        if (dateChoices.value[field] !== state || closeForm[field] !== date || state.time !== time.slice(0, 5)) return;
        if (!data.date_exists) state.message = t('scope_date_choice_skipped_date');
        else if (data.midnight_candidates.length === 1) state.message = t('scope_date_choice_not_needed');
        else if (!data.candidates.length) state.message = t('scope_date_choice_no_time');
        else {
            state.candidates = data.candidates;
            state.message = t(data.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing');
        }
    } catch (error) {
        state.message = error.response?.data?.errors?.scope_settings_version?.[0] || error.response?.data?.errors?.time?.[0] || t('scope_date_choice_failed');
    } finally {
        state.loading = false;
    }
}

function selectDateChoice(field, offset) {
    closeForm.date_resolutions = { ...closeForm.date_resolutions, [field]: { time: `${dateChoices.value[field].time}:00`, offset_seconds: Number(offset) } };
    settlementPreview.value = null;
    closeForm.expected_preview = '';
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const paymentForm = useForm({
    idempotency_key: '',
    amount: '',
    team_account_id: '',
    team_sub_category_id: '',
    personal_account_id: '',
    personal_sub_category_id: '',
    paid_at: scopeBusinessToday(scopePage.props.activeScope),
    date_resolutions: {},
    note: '',
    exchange_rate: '',
    scope_settings_version: null,
    linked_settings_version: null,
});
const teamAccountOptions = computed(() => props.team_accounts.map((item) => ({ value: String(item.id), label: `${item.name} (${item.currency || t('currency_unknown', 'Tiền tệ chưa xác định')})` })));
const teamCategoryOptions = computed(() => props.team_income_sub_categories.map((item) => ({ value: String(item.id), label: `${item.category?.name || ''} / ${item.name}` })));
const personalAccountOptions = computed(() => props.personal_accounts.map((item) => ({ value: String(item.id), label: `${item.name} (${item.currency || t('currency_unknown', 'Tiền tệ chưa xác định')})` })));
const personalCategoryOptions = computed(() => props.personal_expense_sub_categories.map((item) => ({ value: String(item.id), label: `${item.category?.name || ''} / ${item.name}` })));

watch(() => [closeForm.period_start, closeForm.period_end], () => {
    settlementPreview.value = null;
    previewChanges.value = [];
    previewWasChanged.value = false;
    closeForm.expected_preview = '';
});

async function loadPreview(compare = false) {
    const previous = settlementPreview.value;
    const period = { period_start: closeForm.period_start, period_end: closeForm.period_end, scope_settings_version: closeForm.scope_settings_version,
        date_resolutions: { ...closeForm.date_resolutions } };
    const choicesVersion = JSON.stringify(period.date_resolutions);
    previewLoading.value = true;
    closeForm.clearErrors();
    try {
        const { data } = await axios.get(`/teams/${encodeURIComponent(props.team.code)}/settlements/preview`, {
            params: period,
        });
        if (!showCloseModal.value || closeForm.period_start !== period.period_start || closeForm.period_end !== period.period_end
            || JSON.stringify(closeForm.date_resolutions) !== choicesVersion) return;
        if (compare && previous) {
            const before = new Map(previous.items.map((item) => [item.id, item]));
            const after = new Map(data.items.map((item) => [item.id, item]));
            previewChanges.value = [...new Set([...before.keys(), ...after.keys()])].flatMap((id) => {
                const oldItem = before.get(id);
                const newItem = after.get(id);
                if (JSON.stringify(oldItem) === JSON.stringify(newItem)) return [];
                return [{ id, before: oldItem || null, after: newItem || null }];
            });
        } else {
            previewChanges.value = [];
        }
        previewWasChanged.value = compare;
        settlementPreview.value = data;
        closeForm.expected_preview = data.token;
    } catch (error) {
        const errors = error.response?.data?.errors || { preview: [t('request_failed', 'Không thể tải bản xem trước.')] };
        Object.entries(errors).forEach(([key, messages]) => closeForm.setError(key, Array.isArray(messages) ? messages[0] : messages));
        closeForm.expected_preview = '';
    } finally {
        previewLoading.value = false;
    }
}

function closePreviewModal() {
    showCloseModal.value = false;
    settlementPreview.value = null;
    previewChanges.value = [];
    previewWasChanged.value = false;
    closeForm.expected_preview = '';
    resetDateChoice('period_start');
    resetDateChoice('period_end');
    closeForm.clearErrors();
}

function closeBatch() {
    if (!closeForm.expected_preview) {
        loadPreview();
        return;
    }
    closeForm.post(`/teams/${encodeURIComponent(props.team.code)}/settlements/close`, {
        preserveScroll: true,
        onSuccess: closePreviewModal,
        onError: (errors) => { if (errors.preview) loadPreview(true); },
    });
}

function openPayment(settlement) {
    payingSettlement.value = settlement;
    paymentForm.reset();
    paymentForm.idempotency_key = crypto.randomUUID();
    paymentForm.amount = settlement.available_amount;
    paymentForm.paid_at = scopeBusinessToday(scopePage.props.activeScope);
    paymentForm.scope_settings_version = scopePage.props.activeScope?.settingsVersion;
    paymentForm.linked_settings_version = props.personal_settings_version;
}

function submitPayment() {
    paymentForm.post(`/teams/${encodeURIComponent(props.team.code)}/settlements/${payingSettlement.value.id}/payments`, {
        preserveScroll: true,
        onSuccess: () => { payingSettlement.value = null; },
    });
}

function confirmPayment(payment) {
    pendingConfirmation.value = {
        message: t('confirm_settlement_payment', 'Xác nhận đã nhận khoản thanh toán này?'),
        confirmText: t('confirm', 'Xác nhận'),
        action: () => reviewRequest(`/teams/${encodeURIComponent(props.team.code)}/settlement-payments/${payment.id}/confirm`),
    };
}

function rejectPayment(payment) {
    rejectForm.reset();
    rejectForm.clearErrors();
    rejectingPayment.value = payment;
}

async function reviewRequest(url, form = null) {
    if (form) form.processing = true;
    try {
        await axios.post(url, form ? { reason: form.reason } : {}, { headers: { Accept: 'application/json' } });
        reviewMessage.value = '';
        rejectingPayment.value = null;
        if (form) form.reset();
        await nextTick();
        router.reload({ only: ['settlements'] });
    } catch (error) {
        if (error.response?.status === 409) {
            reviewMessage.value = t('settlement_review_conflict', 'Khoản thanh toán đã được xử lý; danh sách đã được cập nhật.');
            rejectingPayment.value = null;
            if (form) form.reset();
            await nextTick();
            router.reload({ only: ['settlements'] });
        } else if (form && error.response?.status === 422) {
            Object.entries(error.response.data.errors || {}).forEach(([key, messages]) => form.setError(key, messages[0]));
        } else {
            reviewMessage.value = t('request_failed', 'Không thể thực hiện yêu cầu.');
        }
    } finally {
        if (form) form.processing = false;
    }
}

function submitRejection() {
    return reviewRequest(`/teams/${encodeURIComponent(props.team.code)}/settlement-payments/${rejectingPayment.value.id}/reject`, rejectForm);
}

function openAdjustment(settlement) {
    adjustmentForm.reset();
    adjustmentForm.clearErrors();
    adjustmentForm.idempotency_key = crypto.randomUUID();
    adjustingSettlement.value = settlement;
}

function submitAdjustment() {
    adjustmentForm.post(`/teams/${encodeURIComponent(props.team.code)}/settlements/${adjustingSettlement.value.id}/adjustments`, {
        preserveScroll: true,
        onSuccess: () => { adjustingSettlement.value = null; },
    });
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
</script>

<template>
    <AuthenticatedLayout :title="t('team_settlements', 'Quyết toán đội nhóm')" :subtitle="team.name">
        <template #actions>
            <button v-if="can_manage" class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-close-settlement" @click="showCloseModal = true">
                <CalendarCheck :size="16" /> {{ t('close_settlement_cycle', 'Chốt kỳ quyết toán') }}
            </button>
        </template>

        <div v-if="$page.props.errors?.payment" class="alert alert-warning" role="alert">{{ $page.props.errors.payment }}</div>
        <div v-if="reviewMessage" class="alert alert-warning" role="alert" data-testid="team-review-message">{{ reviewMessage }}</div>

        <ContentCard :title="t('member_settlements', 'Khoản cần thanh toán')" flush>
            <div v-if="settlements.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-settlement-table">
                    <thead><tr><th>{{ t('member', 'Thành viên') }}</th><th>{{ t('period', 'Kỳ') }}</th><th class="text-end">{{ t('amount_due', 'Phải trả') }}</th><th class="text-end">{{ t('amount_paid', 'Đã xác nhận') }}</th><th>{{ t('status', 'Trạng thái') }}</th><th class="text-end">{{ t('actions', 'Thao tác') }}</th></tr></thead>
                    <tbody>
                        <template v-for="settlement in settlements" :key="settlement.id">
                            <tr>
                                <td>{{ settlement.member?.name }}</td>
                                <td>
                                    {{ String(settlement.batch?.period_start).slice(0, 10) }} - {{ String(settlement.batch?.period_end).slice(0, 10) }}
                                    <div v-if="settlement.batch?.closed_at" class="small text-muted">{{ t('settlement_closed_at', 'Chốt lúc') }}: {{ formatScopeInstant(settlement.batch.closed_at, scopePage.props.activeScope, scopePage.props.app?.language === 'en' ? 'en-US' : 'vi-VN') }}</div>
                                    <details v-if="settlement.visible_splits?.length" class="small mt-1">
                                        <summary>{{ t('settlement_visible_allocations', 'Các khoản phân bổ có thể xem') }}</summary>
                                        <div v-for="split in settlement.visible_splits" :key="split.id">{{ split.transaction_name }} · {{ split.transaction_date }}: <MoneyText :amount="split.amount" :currency="settlement.currency" /></div>
                                    </details>
                                    <details v-if="settlement.timezone_history?.length" class="small mt-1" :data-testid="`settlement-timezone-history-${settlement.id}`">
                                        <summary>{{ t('settlement_timezone_history') }}</summary>
                                        <div v-for="item in settlement.timezone_history" :key="item.run_id" class="border rounded p-2 mt-2">
                                            <div>{{ t('settlement_timezone_history_context') }}: {{ item.period_start }} - {{ item.period_end }} · {{ item.timezone }}</div>
                                            <div>{{ t('settlement_original_due', 'Nợ gốc') }}: <MoneyText :amount="item.amount_due" :currency="item.currency" /></div>
                                            <div>{{ t('amount_due', 'Phải trả') }}: <MoneyText :amount="item.effective_due" :currency="item.currency" /> · {{ t('amount_paid', 'Đã xác nhận') }}: <MoneyText :amount="item.amount_paid" :currency="item.currency" /></div>
                                            <div v-for="split in item.visible_splits" :key="`split-${split.id}`">{{ t('settlement_visible_allocations', 'Các khoản phân bổ có thể xem') }} #{{ split.id }}: <MoneyText :amount="split.amount" :currency="item.currency" /></div>
                                            <div v-for="adjustment in item.adjustments" :key="`adjustment-${adjustment.id}`">{{ t('settlement_adjustments', 'Điều chỉnh') }}: <MoneyText :amount="adjustment.amount" :currency="item.currency" /> · {{ adjustment.reason }}</div>
                                            <div v-for="payment in item.payments" :key="`payment-${payment.id}`">{{ t('payment', 'Thanh toán') }} #{{ payment.id }}: <MoneyText :amount="payment.amount" :currency="item.currency" /> · {{ t('status_' + payment.status, payment.status) }}</div>
                                        </div>
                                    </details>
                                </td>
                                <td class="text-end"><MoneyText :amount="settlement.effective_due" :currency="settlement.currency" />
                                    <details v-if="settlement.adjustments?.length" class="small mt-1">
                                        <summary>{{ t('settlement_adjustments', 'Điều chỉnh') }}</summary>
                                        <div>{{ t('settlement_original_due', 'Nợ gốc') }}: <MoneyText :amount="settlement.amount_due" :currency="settlement.currency" /></div>
                                        <div v-for="item in settlement.adjustments" :key="item.id"><MoneyText :amount="item.amount" :currency="settlement.currency" /> · {{ item.reason }} · {{ item.approver_name }} · {{ formatScopeInstant(item.created_at, scopePage.props.activeScope, scopePage.props.app?.language === 'en' ? 'en-US' : 'vi-VN') }}</div>
                                    </details>
                                </td>
                                <td class="text-end"><MoneyText :amount="settlement.amount_paid" :currency="settlement.currency" /></td>
                                <td><StatusBadge :tone="settlement.status === 'paid' ? 'success' : settlement.status === 'partial' ? 'warning' : 'info'">{{ t('status_' + settlement.status, settlement.status) }}</StatusBadge></td>
                                <td class="text-end">
                                    <button v-if="scopePage.props.activeScope?.writable !== false && settlement.member_user_id === current_user_id && settlement.status !== 'paid'" class="btn btn-sm btn-primary" type="button" data-testid="team-settlement-pay" @click="openPayment(settlement)">
                                        <CreditCard :size="15" />
                                    </button>
                                    <button v-if="can_manage" class="btn btn-sm btn-outline-secondary ms-1" type="button" :data-testid="`team-settlement-adjust-${settlement.id}`" @click="openAdjustment(settlement)">{{ t('adjust', 'Điều chỉnh') }}</button>
                                </td>
                            </tr>
                            <tr v-for="payment in settlement.payments" :key="payment.id" class="table-light">
                                <td colspan="2" class="small">{{ t('payment', 'Thanh toán') }} #{{ payment.id }} · {{ scopeInstantDate(payment.paid_at, scopePage.props.activeScope) }}
                                    <div v-if="payment.original_manual_rate" class="text-muted mt-1">
                                        {{ t('settlement_original_rate') }}: 1 {{ payment.original_manual_rate.personal_currency }} = {{ payment.original_manual_rate.rate }} {{ payment.original_manual_rate.team_currency }}
                                        <br>{{ t('settlement_original_amounts') }}: <MoneyText :amount="payment.original_manual_rate.personal_amount" :currency="payment.original_manual_rate.personal_currency" /> → <MoneyText :amount="payment.original_manual_rate.team_amount" :currency="payment.original_manual_rate.team_currency" />
                                        <br>{{ t('settlement_rate_components_help') }}
                                    </div>
                                </td>
                                <td class="text-end"><MoneyText :amount="payment.amount" :currency="payment.currency" /></td>
                                <td colspan="2"><StatusBadge :tone="payment.status === 'confirmed' ? 'success' : payment.status === 'rejected' ? 'danger' : 'warning'">{{ t('status_' + payment.status, payment.status) }}</StatusBadge></td>
                                <td class="text-end">
                                    <template v-if="can_confirm && payment.status === 'pending_confirmation' && payment.initiated_by_user_id !== current_user_id">
                                        <button class="btn btn-sm btn-success me-1" type="button" :title="t('confirm', 'Xác nhận')" :data-testid="`team-payment-confirm-${payment.id}`" @click="confirmPayment(payment)"><Check :size="14" /></button>
                                        <button class="btn btn-sm btn-outline-danger" type="button" :title="t('reject', 'Từ chối')" :data-testid="`team-payment-reject-${payment.id}`" @click="rejectPayment(payment)"><X :size="14" /></button>
                                    </template>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_settlements', 'Chưa có kỳ quyết toán')" />
        </ContentCard>

        <ContentCard class="mt-3" :title="t('pending_member_charges', 'Khoản phân bổ đang chờ chốt')" flush>
            <div v-if="pending_splits.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>{{ t('member', 'Thành viên') }}</th><th>{{ t('transaction', 'Giao dịch') }}</th><th>{{ t('date', 'Ngày') }}</th><th class="text-end">{{ t('amount', 'Số tiền') }}</th></tr></thead>
                    <tbody><tr v-for="split in pending_splits" :key="split.id"><td>{{ split.member?.name }}</td><td>{{ split.transaction?.name }}</td><td>{{ String(split.transaction?.transaction_date).slice(0, 10) }}</td><td class="text-end"><MoneyText :amount="split.amount" :currency="split.currency" /></td></tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_pending_splits', 'Không có khoản phân bổ đang chờ')" />
        </ContentCard>

        <FormModalShell :show="showCloseModal" :title="t('close_settlement_cycle', 'Chốt kỳ quyết toán')" :guard-form="closeForm" :processing="closeForm.processing || previewLoading" :submit-text="settlementPreview ? t('close_cycle', 'Chốt kỳ') : t('preview', 'Xem trước')" testid="team-close-settlement-modal" @close="closePreviewModal" @submit="closeBatch">
            <div v-if="closeForm.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ closeForm.errors.scope_settings_version }}</div>
            <div v-if="closeForm.errors.currency" class="alert alert-warning" role="alert">{{ closeForm.errors.currency }}</div>
            <div v-if="closeForm.errors.preview" class="alert alert-warning" role="alert">{{ closeForm.errors.preview }}</div>
            <div class="row g-3">
                <div class="col-md-6"><FormField id="settlement-period-start" :label="t('period_start', 'Từ ngày')" :error="closeForm.errors.period_start" required><input id="settlement-period-start" v-model="closeForm.period_start" class="form-control" type="date" @input="resetDateChoice('period_start')"></FormField></div>
                <div class="col-md-6"><FormField id="settlement-period-end" :label="t('period_end', 'Đến ngày')" :error="closeForm.errors.period_end" required><input id="settlement-period-end" v-model="closeForm.period_end" class="form-control" type="date" @input="resetDateChoice('period_end')"></FormField></div>
            </div>
            <div v-for="field in ['period_start', 'period_end']" :key="field">

            </div>
            <div v-if="settlementPreview" class="border rounded p-3" data-testid="team-settlement-preview">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                    <strong>{{ t('settlement_preview', 'Xem trước kỳ quyết toán') }}</strong>
                    <span>{{ t('total', 'Tổng') }}: <MoneyText :amount="settlementPreview.total" :currency="settlementPreview.currency" /></span>
                </div>
                <div class="small text-muted mb-2">{{ t('settlement_preview_at', 'Dữ liệu lúc xem trước') }}: {{ formatScopeInstant(settlementPreview.generated_at, scopePage.props.activeScope, scopePage.props.app?.language === 'en' ? 'en-US' : 'vi-VN') }}</div>
                <div v-if="previewWasChanged" class="alert alert-warning" role="alert" data-testid="team-settlement-preview-changes">
                    <div>{{ t('settlement_preview_review_changes', 'Các khoản sau đã thay đổi. Kiểm tra lại trước khi chốt.') }}</div>
                    <ul class="mb-0 mt-2">
                        <li v-for="change in previewChanges" :key="change.id">
                            {{ change.after?.transaction_name || change.before?.transaction_name }} · {{ change.after?.member_name || change.before?.member_name }}:
                            <span v-if="change.before"><MoneyText :amount="change.before.amount" :currency="settlementPreview.currency" /></span><span v-else>—</span>
                            → <span v-if="change.after"><MoneyText :amount="change.after.amount" :currency="settlementPreview.currency" /></span><span v-else>—</span>
                        </li>
                    </ul>
                </div>
                <div v-if="settlementPreview.items.length" class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th>{{ t('transaction', 'Giao dịch') }}</th><th>{{ t('member', 'Thành viên') }}</th><th class="text-end">{{ t('amount', 'Số tiền') }}</th></tr></thead>
                        <tbody><tr v-for="item in settlementPreview.items" :key="item.id"><td>{{ item.transaction_name }} · {{ item.transaction_date }}</td><td>{{ item.member_name }}</td><td class="text-end"><MoneyText :amount="item.amount" :currency="settlementPreview.currency" /></td></tr></tbody>
                    </table>
                </div>
                <div v-else class="text-muted">{{ t('empty_pending_splits', 'Không có khoản phân bổ đang chờ') }}</div>
            </div>
        </FormModalShell>

        <FormModalShell :show="Boolean(payingSettlement)" :title="t('pay_settlement', 'Thanh toán khoản quyết toán')" :guard-form="paymentForm" :processing="paymentForm.processing" :submit-text="t('submit_payment', 'Gửi thanh toán')" testid="team-settlement-payment-modal" @close="payingSettlement = null" @submit="submitPayment">
            <div v-if="paymentForm.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ paymentForm.errors.scope_settings_version }}</div>
            <div v-if="paymentForm.errors.team" class="alert alert-warning" role="alert">{{ paymentForm.errors.team }}</div>
            <FormField id="settlement-payment-amount" :label="t('amount', 'Số tiền')" :error="paymentForm.errors.amount" required><input id="settlement-payment-amount" v-model="paymentForm.amount" class="form-control" type="number" step="0.001" data-testid="team-settlement-payment-amount"></FormField>
            <FormField v-if="payingSettlement?.requires_manual_rate" id="settlement-exchange-rate" :label="t('settlement_exchange_rate')" :error="paymentForm.errors.exchange_rate || paymentForm.errors.rate" required>
                <p class="small text-muted">{{ t('settlement_exchange_rate_help') }} (1 {{ payingSettlement.personal_currency }} = ? {{ payingSettlement.currency }})</p>
                <input id="settlement-exchange-rate" v-model="paymentForm.exchange_rate" type="text" inputmode="decimal" class="form-control" data-testid="team-settlement-exchange-rate">
            </FormField>
            <FormField id="settlement-team-account" :label="t('team_receiving_account', 'Tài khoản team nhận')" :error="paymentForm.errors.team_account_id" required><AppSelect id="settlement-team-account" v-model="paymentForm.team_account_id" :options="teamAccountOptions" searchable testid="settlement-team-account-select" /></FormField>
            <FormField id="settlement-team-category" :label="t('team_income_category', 'Phân loại thu của team')" :error="paymentForm.errors.team_sub_category_id" required><AppSelect id="settlement-team-category" v-model="paymentForm.team_sub_category_id" :options="teamCategoryOptions" searchable testid="settlement-team-category-select" /></FormField>
            <FormField id="settlement-personal-account" :label="t('personal_payment_account', 'Tài khoản cá nhân thanh toán')" :error="paymentForm.errors.personal_account_id" required><AppSelect id="settlement-personal-account" v-model="paymentForm.personal_account_id" :options="personalAccountOptions" searchable testid="settlement-personal-account-select" /></FormField>
            <FormField id="settlement-personal-category" :label="t('personal_expense_category', 'Phân loại chi cá nhân')" :error="paymentForm.errors.personal_sub_category_id" required><AppSelect id="settlement-personal-category" v-model="paymentForm.personal_sub_category_id" :options="personalCategoryOptions" searchable testid="settlement-personal-category-select" /></FormField>
            <div v-if="paymentForm.errors.paid_at" class="text-danger" role="alert">{{ paymentForm.errors.paid_at }}</div>
        </FormModalShell>

        <FormModalShell :show="Boolean(rejectingPayment)" :title="t('reject_settlement_payment', 'Từ chối khoản thanh toán')" :guard-form="rejectForm" :processing="rejectForm.processing" :submit-text="t('reject', 'Từ chối')" testid="team-payment-reject-modal" @close="rejectingPayment = null" @submit="submitRejection">
            <FormField id="settlement-rejection-reason" :label="t('reason', 'Lý do')" :error="rejectForm.errors.reason" required><textarea id="settlement-rejection-reason" v-model="rejectForm.reason" class="form-control" rows="3" data-testid="team-payment-rejection-reason" /></FormField>
        </FormModalShell>

        <FormModalShell :show="Boolean(adjustingSettlement)" :title="t('settlement_adjustment', 'Điều chỉnh nghĩa vụ')" :guard-form="adjustmentForm" :processing="adjustmentForm.processing" :submit-text="t('save', 'Lưu')" testid="team-settlement-adjustment-modal" @close="adjustingSettlement = null" @submit="submitAdjustment">
            <p class="small text-muted">{{ t('settlement_adjustment_hint', 'Nhập số âm để giảm, số dương để tăng nghĩa vụ; thao tác này không tạo giao dịch tiền.') }}</p>
            <FormField id="settlement-adjustment-amount" :label="t('amount', 'Số tiền')" :error="adjustmentForm.errors.amount" required><input id="settlement-adjustment-amount" v-model="adjustmentForm.amount" class="form-control" type="text" inputmode="decimal" data-testid="team-settlement-adjustment-amount"></FormField>
            <FormField id="settlement-adjustment-reason" :label="t('reason', 'Lý do')" :error="adjustmentForm.errors.reason" required><textarea id="settlement-adjustment-reason" v-model="adjustmentForm.reason" class="form-control" rows="3" data-testid="team-settlement-adjustment-reason" /></FormField>
            <div v-if="adjustmentForm.errors.adjustment || adjustmentForm.errors.idempotency_key" class="alert alert-warning" role="alert">{{ adjustmentForm.errors.adjustment || adjustmentForm.errors.idempotency_key }}</div>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
