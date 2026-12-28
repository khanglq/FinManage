<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../../composables/scopeDate.js';
import { computed, ref } from 'vue';
import axios from 'axios';
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../../Components/MoneyText.vue';
import Pagination from '../../../Components/Pagination.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ContributionStatusBadge from '../../../Components/Teams/ContributionStatusBadge.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    contributions: { type: Object, required: true },
    teams: { type: Array, default: () => [] },
    personal_accounts: { type: Array, default: () => [] },
    personal_expense_sub_categories: { type: Array, default: () => [] },
});

const { t } = useI18nText();
const showForm = ref(false);
const teamVersionsAtOpen = ref({});
const form = useForm({
    idempotency_key: '',
    team_id: '',
    personal_account_id: '',
    personal_sub_category_id: '',
    amount: '',
    contributed_at: scopeBusinessToday(scopePage.props.activeScope),
    date_resolutions: {},
    scope_settings_version: scopePage.props.activeScope?.settingsVersion,
    team_settings_version: null,
    description: '',
});
const dateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });

function resetDateChoice() {
    form.date_resolutions = {};
    dateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices() {
    const state = dateChoice.value;
    const date = form.contributed_at;
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!date || !time) return;
    form.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const { data } = await axios.get('/personal/finance/date-resolution', {
            params: { date, time, scope_settings_version: form.scope_settings_version },
        });
        if (dateChoice.value !== state || form.contributed_at !== date || state.time !== time.slice(0, 5)) return;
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
    form.date_resolutions = { contributed_at: { time: `${dateChoice.value.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const teamOptions = computed(() => props.teams.map((team) => ({
    value: String(team.id),
    label: team.is_ready
        ? team.name
        : `${team.name} - ${team.missing_reviewer ? t('team_contribution_no_reviewer_short', 'thiếu người duyệt độc lập') : t('team_contribution_not_ready_short', 'chưa cấu hình')}`,
    disabled: !team.is_ready,
})));
const accountOptions = computed(() => props.personal_accounts.map((item) => ({
    value: String(item.id),
    label: `${item.name} (${item.currency || t('currency_unknown', 'Tiền tệ chưa xác định')})`,
})));
const categoryOptions = computed(() => props.personal_expense_sub_categories.map((item) => ({
    value: String(item.id),
    label: `${item.category?.name || ''} / ${item.name}`,
})));
const hasReadyTeam = computed(() => props.teams.some((team) => team.is_ready));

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

function openCreate() {
    form.reset();
    resetDateChoice();
    form.idempotency_key = newIdempotencyKey();
    form.contributed_at = scopeBusinessToday(scopePage.props.activeScope);
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion;
    teamVersionsAtOpen.value = Object.fromEntries(props.teams.map((team) => [team.id, team.settings_version]));
    form.clearErrors();
    showForm.value = true;
}

function closeForm() {
    showForm.value = false;
    form.reset();
    resetDateChoice();
    form.clearErrors();
}

function submit() {
    form.team_settings_version = teamVersionsAtOpen.value[form.team_id] ?? null;
    form.post('/personal/finance/contributions', {
        preserveScroll: true,
        onSuccess: closeForm,
    });
}

function entryModeLabel(mode) {
    return mode === 'team_recorded'
        ? t('team_contribution_mode_team_recorded', 'Team ghi nhận')
        : t('team_contribution_mode_member_personal', 'Tự đóng từ Personal');
}
</script>

<template>
    <AuthenticatedLayout
        :title="t('personal_team_contributions', 'Đóng quỹ Team')"
        :subtitle="t('personal_team_contributions_subtitle', 'Theo dõi các khoản bạn đóng vào quỹ đội nhóm')"
    >
        <template #actions>
            <button
                class="btn btn-primary d-inline-flex align-items-center gap-2"
                type="button"
                data-testid="personal-contribution-add"
                :disabled="!hasReadyTeam"
                @click="openCreate"
            >
                <Plus :size="16" />
                {{ t('team_contribution_create', 'Đóng quỹ') }}
            </button>
        </template>

        <div v-for="team in teams.filter((item) => item.needs_setup || item.missing_reviewer)" :key="team.id" class="alert alert-warning" role="status">
            <strong>{{ team.name }}:</strong>
            {{ team.needs_setup
                ? t('team_contribution_setup_required', 'Đội nhóm chưa cấu hình tài khoản và hạng mục nhận đóng quỹ. Hãy liên hệ chủ đội nhóm.')
                : t('team_contribution_reviewer_required', 'Đội nhóm cần thêm một thành viên đang hoạt động có quyền duyệt, khác người đóng quỹ. Hãy liên hệ chủ đội nhóm.') }}
        </div>

        <ContentCard :title="t('team_contribution_history', 'Lịch sử đóng quỹ')" flush>
            <div v-if="contributions.data.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="personal-contribution-table">
                    <thead>
                        <tr>
                            <th>{{ t('date', 'Ngày') }}</th>
                            <th>{{ t('team', 'Đội nhóm') }}</th>
                            <th>{{ t('source', 'Nguồn ghi nhận') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="item in contributions.data" :key="item.id">
                            <td>{{ item.contributed_at }}</td>
                            <td>
                                <div class="fw-semibold">{{ item.team?.name }}</div>
                                <div v-if="item.rejection_reason" class="small text-danger">{{ item.rejection_reason }}</div>
                            </td>
                            <td>{{ entryModeLabel(item.entry_mode) }}</td>
                            <td><ContributionStatusBadge :status="item.status" /></td>
                            <td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency" /></td>
                        </tr>
                    </tbody>
                </table>
                <Pagination :links="contributions.links" />
            </div>
            <EmptyState v-else :title="t('team_contribution_empty_personal', 'Chưa có khoản đóng quỹ')" />
        </ContentCard>

        <FormModalShell
            :show="showForm"
            :title="t('team_contribution_create', 'Đóng quỹ')"
            :guard-form="form" :processing="form.processing"
            :submit-text="t('team_contribution_submit', 'Gửi khoản đóng quỹ')"
            testid="personal-contribution-modal"
            @close="closeForm"
            @submit="submit"
        >
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="personal-contribution-team" :label="t('team', 'Đội nhóm')" :error="form.errors.team_id" required>
                <AppSelect id="personal-contribution-team" v-model="form.team_id" :options="teamOptions" searchable testid="personal-contribution-team-select" />
            </FormField>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="personal-contribution-account" :label="t('personal_payment_account', 'Account cá nhân thanh toán')" :error="form.errors.personal_account_id" required>
                        <AppSelect id="personal-contribution-account" v-model="form.personal_account_id" :options="accountOptions" searchable testid="personal-contribution-account-select" />
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="personal-contribution-category" :label="t('personal_expense_category', 'Category chi cá nhân')" :error="form.errors.personal_sub_category_id" required>
                        <AppSelect id="personal-contribution-category" v-model="form.personal_sub_category_id" :options="categoryOptions" searchable testid="personal-contribution-category-select" />
                    </FormField>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="personal-contribution-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" required>
                        <input id="personal-contribution-amount" v-model="form.amount" class="form-control" type="number" min="0.001" step="0.001" data-testid="personal-contribution-amount">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="personal-contribution-date" :label="t('date', 'Ngày')" :error="form.errors.contributed_at" required>
                        <input id="personal-contribution-date" v-model="form.contributed_at" class="form-control" type="date" data-testid="personal-contribution-date" @input="resetDateChoice">
                    </FormField>
                </div>
            </div>

            <FormField id="personal-contribution-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="personal-contribution-description" v-model="form.description" class="form-control" rows="3" />
            </FormField>
        </FormModalShell>
    </AuthenticatedLayout>
</template>
