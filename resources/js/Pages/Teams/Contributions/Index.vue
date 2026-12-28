<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../../composables/scopeDate.js';
import { useQuickCreate } from '../../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import axios from 'axios';
import { router, useForm } from '@inertiajs/vue3';
import { Check, Plus, X } from '@lucide/vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../../Components/MoneyText.vue';
import Pagination from '../../../Components/Pagination.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ContributionSettingsForm from '../../../Components/Teams/ContributionSettingsForm.vue';
import ContributionStatusBadge from '../../../Components/Teams/ContributionStatusBadge.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import StatusBadge from '../../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    team: { type: Object, required: true },
    contributions: { type: Object, required: true },
    settings: { type: Object, required: true },
    members: { type: Array, default: () => [] },
    team_accounts: { type: Array, default: () => [] },
    team_income_sub_categories: { type: Array, default: () => [] },
    setting_accounts: { type: Array, default: () => [] },
    setting_income_sub_categories: { type: Array, default: () => [] },
    can_record: { type: Boolean, default: false },
    can_confirm: { type: Boolean, default: false },
    can_manage_settings: { type: Boolean, default: false },
    can_override_dimensions: { type: Boolean, default: false },
});

const { t } = useI18nText();
const showRecordForm = ref(false);
const reviewMessage = ref('');
const rejectingContribution = ref(null);
const recordForm = useForm({
    idempotency_key: '',
    contributor_user_id: '',
    amount: '',
    contributed_at: scopeBusinessToday(scopePage.props.activeScope),
    date_resolutions: {},
    scope_settings_version: scopePage.props.activeScope?.settingsVersion,
    team_account_id: '',
    team_sub_category_id: '',
    note: '',
});
const dateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });

function resetDateChoice() {
    recordForm.date_resolutions = {};
    dateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices() {
    const state = dateChoice.value;
    const date = recordForm.contributed_at;
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    recordForm.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const { data } = await axios.get(`/teams/${encodeURIComponent(props.team.code)}/contributions/date-resolution`, {
            params: { date, time, scope_settings_version: recordForm.scope_settings_version },
        });
        if (dateChoice.value !== state || recordForm.contributed_at !== date || state.time !== time.slice(0, 5)) return;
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

function selectDateChoice(offset) {
    recordForm.date_resolutions = { contributed_at: { time: `${dateChoice.value.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const rejectForm = useForm({
    reason: '',
});
const memberOptions = computed(() => props.members.map((member) => ({
    value: String(member.id),
    label: member.email ? `${member.name} (${member.email})` : member.name,
})));
const accountOptions = computed(() => props.team_accounts.map((item) => ({
    value: String(item.id),
    label: `${item.name} (${item.currency || t('currency_unknown', 'Tiền tệ chưa xác định')})`,
})));
const categoryOptions = computed(() => props.team_income_sub_categories.map((item) => ({
    value: String(item.id),
    label: `${item.category?.name || ''} / ${item.name}`,
})));

function newIdempotencyKey() {
    return globalThis.crypto?.randomUUID?.()
        || fallbackUuid();
}

function fallbackUuid() {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (character) => {
        const random = Math.floor(Math.random() * 16);
        const value = character === 'x' ? random : (random & 0x3) | 0x8;

        return value.toString(16);
    });
}

function openRecordForm() {
    recordForm.reset();
    resetDateChoice();
    recordForm.idempotency_key = newIdempotencyKey();
    recordForm.contributed_at = scopeBusinessToday(scopePage.props.activeScope);
    recordForm.scope_settings_version = scopePage.props.activeScope?.settingsVersion;
    recordForm.clearErrors();
    showRecordForm.value = true;
}

function closeRecordForm() {
    showRecordForm.value = false;
    recordForm.reset();
    resetDateChoice();
    recordForm.clearErrors();
}

function submitRecordedContribution() {
    recordForm.post(`/teams/${encodeURIComponent(props.team.code)}/contributions/record`, {
        preserveScroll: true,
        onSuccess: closeRecordForm,
    });
}

function confirmContribution(item) {
    reviewRequest(`/teams/${encodeURIComponent(props.team.code)}/contributions/${item.id}/confirm`);
}

function openReject(item) {
    rejectingContribution.value = item;
    rejectForm.reset();
    rejectForm.clearErrors();
}

function closeReject() {
    rejectingContribution.value = null;
    rejectForm.reset();
    rejectForm.clearErrors();
}

async function reviewRequest(url, form = null) {
    if (form) form.processing = true;
    try {
        await axios.post(url, form ? { reason: form.reason } : {}, { headers: { Accept: 'application/json' } });
        reviewMessage.value = '';
        closeReject();
        router.reload({ only: ['contributions'] });
    } catch (error) {
        if (error.response?.status === 409) {
            reviewMessage.value = t('contribution_review_conflict', 'Khoản đóng quỹ đã được xử lý; danh sách đã được cập nhật.');
            closeReject();
            router.reload({ only: ['contributions'] });
        } else if (form && error.response?.status === 422) {
            Object.entries(error.response.data.errors || {}).forEach(([key, messages]) => form.setError(key, messages[0]));
        } else {
            reviewMessage.value = t('request_failed', 'Không thể thực hiện yêu cầu.');
        }
    } finally {
        if (form) form.processing = false;
    }
}

function rejectContribution() {
    return reviewRequest(`/teams/${encodeURIComponent(props.team.code)}/contributions/${rejectingContribution.value.id}/reject`, rejectForm);
}

function entryModeLabel(mode) {
    return mode === 'team_recorded'
        ? t('team_contribution_mode_team_recorded', 'Team ghi nhận')
        : t('team_contribution_mode_member_personal', 'Member tự đóng');
}
useQuickCreate('record', ['1'], () => { if (props.can_record && props.settings.is_ready) openRecordForm(); });
</script>

<template>
    <AuthenticatedLayout
        :title="t('team_contributions', 'Đóng quỹ đội nhóm')"
        :subtitle="team.name"
    >
        <template #actions>
            <button
                v-if="can_record"
                class="btn btn-primary d-inline-flex align-items-center gap-2"
                type="button"
                data-testid="team-contribution-record"
                :disabled="!settings.is_ready"
                @click="openRecordForm"
            >
                <Plus :size="16" />
                {{ t('team_contribution_record', 'Ghi nhận đóng quỹ') }}
            </button>
        </template>

        <div v-if="$page.props.errors?.operation" class="alert alert-warning" role="alert">{{ $page.props.errors.operation }}</div>
        <div v-if="reviewMessage" class="alert alert-warning" role="alert" data-testid="contribution-review-message">{{ reviewMessage }}</div>
        <ContentCard :title="t('team_contribution_readiness', 'Cấu hình nhận đóng quỹ')">
            <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap mb-3">
                <div>
                    <div class="fw-semibold">
                        {{ settings.default_contribution_account_name || t('not_configured', 'Chưa cấu hình') }}
                    </div>
                    <div class="small text-muted">
                        {{ settings.default_contribution_sub_category_name || t('not_configured', 'Chưa cấu hình') }}
                    </div>
                </div>
                <StatusBadge :tone="settings.is_ready ? 'success' : 'warning'">
                    {{ settings.is_ready ? t('ready', 'Sẵn sàng') : t('not_ready', 'Chưa sẵn sàng') }}
                </StatusBadge>
            </div>

            <ContributionSettingsForm
                v-if="can_manage_settings"
                :team-id="team.code"
                :settings="settings"
                :accounts="setting_accounts"
                :sub-categories="setting_income_sub_categories"
            />
        </ContentCard>

        <ContentCard class="mt-3" :title="t('team_contribution_history', 'Lịch sử đóng quỹ')" flush>
            <div v-if="contributions.data.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-contribution-table">
                    <thead>
                        <tr>
                            <th>{{ t('date', 'Ngày') }}</th>
                            <th>{{ t('member', 'Thành viên') }}</th>
                            <th>{{ t('source', 'Nguồn ghi nhận') }}</th>
                            <th>{{ t('account', 'Account') }}</th>
                            <th>{{ t('category', 'Category') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in contributions.data" :key="item.id">
                            <td>{{ item.contributed_at }}</td>
                            <td>
                                <div class="fw-semibold">{{ item.contributor?.name }}</div>
                                <div class="small text-muted">{{ item.contributor?.email }}</div>
                            </td>
                            <td>{{ entryModeLabel(item.entry_mode) }}</td>
                            <td>{{ item.team_account?.name || '-' }}</td>
                            <td>
                                {{ item.team_sub_category?.category_name }}
                                <span v-if="item.team_sub_category?.name"> / {{ item.team_sub_category.name }}</span>
                            </td>
                            <td>
                                <ContributionStatusBadge :status="item.status" />
                                <div v-if="item.rejection_reason" class="small text-danger mt-1">{{ item.rejection_reason }}</div>
                            </td>
                            <td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency" /></td>
                            <td class="text-end">
                                <template v-if="item.can_confirm">
                                    <button
                                        class="btn btn-sm btn-success me-1"
                                        type="button"
                                        :title="t('confirm', 'Xác nhận')"
                                        :data-testid="`team-contribution-confirm-${item.id}`"
                                        @click="confirmContribution(item)"
                                    >
                                        <Check :size="14" />
                                    </button>
                                    <button
                                        class="btn btn-sm btn-outline-danger"
                                        type="button"
                                        :title="t('reject', 'Từ chối')"
                                        :data-testid="`team-contribution-reject-${item.id}`"
                                        @click="openReject(item)"
                                    >
                                        <X :size="14" />
                                    </button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <Pagination :links="contributions.links" />
            </div>
            <EmptyState v-else :title="t('team_contribution_empty_team', 'Chưa có khoản đóng quỹ')" />
        </ContentCard>

        <FormModalShell
            :show="showRecordForm"
            :title="t('team_contribution_record', 'Ghi nhận đóng quỹ')"
            :guard-form="recordForm" :processing="recordForm.processing"
            :submit-text="t('save', 'Lưu')"
            testid="team-contribution-record-modal"
            @close="closeRecordForm"
            @submit="submitRecordedContribution"
        >
            <div v-if="recordForm.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ recordForm.errors.scope_settings_version }}</div>
            <div v-if="recordForm.errors.team || recordForm.errors.team_id" class="alert alert-warning" role="alert">
                {{ recordForm.errors.team || recordForm.errors.team_id }}
            </div>
            <FormField id="team-contribution-member" :label="t('member', 'Thành viên')" :error="recordForm.errors.contributor_user_id" required>
                <AppSelect id="team-contribution-member" v-model="recordForm.contributor_user_id" :options="memberOptions" searchable testid="team-contribution-member-select" />
            </FormField>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="team-contribution-amount" :label="t('amount', 'Số tiền')" :error="recordForm.errors.amount" required>
                        <input id="team-contribution-amount" v-model="recordForm.amount" class="form-control" type="number" min="0.001" step="0.001" data-testid="team-contribution-amount">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="team-contribution-date" :label="t('date', 'Ngày')" :error="recordForm.errors.contributed_at" required>
                        <input id="team-contribution-date" v-model="recordForm.contributed_at" class="form-control" type="date" data-testid="team-contribution-date" @input="resetDateChoice">
                    </FormField>
                </div>
            </div>

            <template v-if="can_override_dimensions">
                <FormField id="team-contribution-account" :label="t('team_receiving_account', 'Account Team nhận')" :error="recordForm.errors.team_account_id">
                    <AppSelect id="team-contribution-account" v-model="recordForm.team_account_id" :options="accountOptions" searchable can-clear />
                </FormField>
                <FormField id="team-contribution-category" :label="t('team_income_category', 'Category thu của Team')" :error="recordForm.errors.team_sub_category_id">
                    <AppSelect id="team-contribution-category" v-model="recordForm.team_sub_category_id" :options="categoryOptions" searchable can-clear />
                </FormField>
            </template>
            <FormField id="team-contribution-note" :label="t('notes', 'Ghi chú')" :error="recordForm.errors.note">
                <textarea id="team-contribution-note" v-model="recordForm.note" class="form-control" rows="3" />
            </FormField>
        </FormModalShell>

        <FormModalShell
            :show="Boolean(rejectingContribution)"
            :title="t('team_contribution_reject', 'Từ chối khoản đóng quỹ')"
            :guard-form="rejectForm" :processing="rejectForm.processing"
            :submit-text="t('reject', 'Từ chối')"
            testid="team-contribution-reject-modal"
            @close="closeReject"
            @submit="rejectContribution"
        >
            <FormField id="team-contribution-rejection-reason" :label="t('reason', 'Lý do')" :error="rejectForm.errors.reason" required>
                <textarea id="team-contribution-rejection-reason" v-model="rejectForm.reason" class="form-control" rows="4" data-testid="team-contribution-rejection-reason" />
            </FormField>
        </FormModalShell>
    </AuthenticatedLayout>
</template>
