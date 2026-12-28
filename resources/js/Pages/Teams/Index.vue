<script setup>
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { Plus, Users } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import ScopeCurrencyField from '../../Components/Scope/ScopeCurrencyField.vue';
import BusinessTimezoneField from '../../Components/Form/BusinessTimezoneField.vue';
import ScopeCreationReview from '../../Components/Scope/ScopeCreationReview.vue';
import { resolveCreationChoices } from '../../scopes/scopeCreationReview';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    teams: { type: Array, default: () => [] },
    timezone_options: { type: Array, default: () => [] },
    default_timezone: { type: String, default: '' },
});

const { t } = useI18nText();
const page = usePage();
const showFormModal = ref(false);
const reviewing = ref(false);
const reviewChoices = ref({});
const form = useForm({
    name: '',
    code: '',
    description: '',
    business_timezone: '', currency: '',
    creation_request_id: '',
});
const rows = computed(() => [
    { label: t('team_name'), value: form.name },
    { label: t('team_code'), value: form.code || t('scope_creation_generated_code') },
    { label: t('description'), value: form.description },
    { label: t('data_owner'), value: page.props.auth?.user?.name },
    { label: t('business_timezone'), value: reviewChoices.value.business_timezone },
    { label: t('scope_currency_label'), value: reviewChoices.value.currency },
]);

function openCreate() {
    form.reset();
    form.clearErrors();
    form.creation_request_id = crypto.randomUUID();
    reviewing.value = false;
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    reviewing.value = false;
    form.reset();
    form.clearErrors();
}

function submit() {
    if (form.processing) return;
    if (!reviewing.value) {
        reviewChoices.value = resolveCreationChoices(form, props.default_timezone, page.props.scopeCurrencyOptions?.default);
        reviewing.value = true;
        return;
    }
    form.transform(data => ({ ...data, ...reviewChoices.value })).post('/teams', {
        preserveScroll: true,
        onSuccess: closeModal,
        onError: () => { reviewing.value = false; },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('teams', 'Đội nhóm')" :subtitle="t('teams_subtitle', 'Quản lý tài chính và thành viên theo từng đội nhóm')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-create-action" @click="openCreate">
                <Plus :size="16" />
                {{ t('create_team', 'Tạo đội nhóm') }}
            </button>
        </template>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('team_total', 'Tổng đội nhóm')" :value="teams.length" :icon="Users" :money="false" tone="info" />
            </div>
        </div>

        <ContentCard :title="t('team_list', 'Danh sách đội nhóm')" flush>
            <div v-if="teams.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-list">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('code', 'Mã') }}</th>
                            <th>{{ t('members', 'Thành viên') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="team in teams" :key="team.id">
                            <td>
                                <div class="fw-semibold">{{ team.name }}</div>
                                <div class="small text-muted">{{ team.description }}</div>
                            </td>
                            <td>{{ team.code || '—' }}</td>
                            <td>{{ team.member_count }}</td>
                            <td><StatusBadge :tone="team.status === 'active' ? 'success' : 'neutral'">{{ t('status_' + team.status, team.status) }}</StatusBadge></td>
                            <td class="text-end">
                                <Link v-if="team.entry_url" class="btn btn-sm btn-outline-primary" :href="team.entry_url">
                                    {{ t('open', 'Mở') }}
                                </Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_teams', 'Chưa có đội nhóm')" />
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="t('create_team', 'Tạo đội nhóm')"
            :guard-form="form" :processing="form.processing"
            :submit-text="t(reviewing ? 'scope_creation_confirm_action' : 'scope_creation_review_action')"
            :back-text="reviewing ? t('scope_creation_back_action') : ''"
            testid="team-form-modal"
            @close="closeModal"
            @submit="submit"
            @back="reviewing = false"
        >
            <div v-if="form.errors.creation_request_id" class="alert alert-warning" role="alert">{{ form.errors.creation_request_id }}</div>
            <ScopeCreationReview v-if="reviewing" :rows="rows" />
            <template v-else>
            <FormField id="team-name" :label="t('team_name', 'Tên đội nhóm')" :error="form.errors.name" required>
                <input id="team-name" v-model="form.name" class="form-control" data-testid="team-name" required>
            </FormField>
            <FormField id="team-code" :label="t('team_code', 'Mã đội nhóm')" :error="form.errors.code">
                <input id="team-code" v-model="form.code" class="form-control" data-testid="team-code">
            </FormField>
            <FormField id="team-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="team-description" v-model="form.description" class="form-control" rows="3" data-testid="team-description" />
            </FormField>
            <BusinessTimezoneField id="team-timezone" v-model="form.business_timezone" :options="timezone_options" :suggested="default_timezone" :error="form.errors.business_timezone" :currency-error="form.errors.currency">
                <ScopeCurrencyField id="team-currency" v-model="form.currency" :error="form.errors.currency" />
            </BusinessTimezoneField>
            </template>
        </FormModalShell>
    </AuthenticatedLayout>
</template>
