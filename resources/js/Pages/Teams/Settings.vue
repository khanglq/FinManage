<script setup>
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ContributionSettingsForm from '../../Components/Teams/ContributionSettingsForm.vue';
import ScopeTimezoneSettings from '../../Components/Scope/ScopeTimezoneSettings.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    team: { type: Object, required: true },
    settings: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    subCategories: { type: Array, default: () => [] },
    canManageContributions: { type: Boolean, default: false },
    lifecycle: { type: Object, default: () => ({ canManage: false, blockers: [], version: null }) },
});
const { t } = useI18nText();
const confirming = ref(false);
const form = useForm({ status: props.team.status, version: props.lifecycle.version });
function updateStatus() {
    confirming.value = false;
    form.status = props.team.status === 'active' ? 'archived' : 'active';
    form.patch(`/teams/${encodeURIComponent(props.team.code)}/lifecycle`, {
        preserveScroll: true,
        onSuccess: page => {
            form.defaults({ status: page.props.team.status, version: page.props.lifecycle.version });
            form.reset();
        },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('team_settings', 'Cài đặt nhóm')" :subtitle="team.name">
        <ContentCard :title="t('team_settings', 'Cài đặt nhóm')"><ScopeTimezoneSettings /></ContentCard>
        <ContentCard v-if="canManageContributions" :title="t('team_contribution_readiness', 'Cài đặt đóng quỹ')">
            <ContributionSettingsForm v-if="team.status === 'active'" :team-id="team.code" :settings="settings" :accounts="accounts" :sub-categories="subCategories" />
            <div v-else class="alert alert-info" role="status">{{ t('team_contribution_team_inactive', 'Đội nhóm không còn hoạt động.') }}</div>
        </ContentCard>
        <ContentCard v-if="lifecycle.canManage" :title="t('team_lifecycle_title')">
            <p><StatusBadge :tone="team.status === 'active' ? 'success' : 'neutral'">{{ t('status_' + team.status, team.status) }}</StatusBadge></p>
            <p class="text-muted">{{ t('team_lifecycle_help') }}</p>
            <div v-if="lifecycle.blockers.length" class="alert alert-warning" role="status" data-testid="team-lifecycle-blockers">
                <p class="mb-1">{{ t('team_lifecycle_blocked') }}</p>
                <ul class="mb-0"><li v-for="blocker in lifecycle.blockers" :key="blocker">{{ t('team_lifecycle_block_' + blocker) }}</li></ul>
            </div>
            <div v-if="form.errors.version || form.errors.status" class="alert alert-danger" role="alert">{{ form.errors.version || form.errors.status }}</div>
            <button class="btn btn-outline-secondary" type="button" data-testid="team-lifecycle-toggle"
                :disabled="form.processing || (team.status === 'active' && lifecycle.blockers.length > 0)" @click="confirming = true">
                {{ t(team.status === 'active' ? 'team_lifecycle_archive' : 'team_lifecycle_restore') }}
            </button>
        </ContentCard>
        <ConfirmDialog :show="confirming" :message="t(team.status === 'active' ? 'team_lifecycle_archive_confirm' : 'team_lifecycle_restore_confirm')"
            @cancel="confirming = false" @confirm="updateStatus" />
    </AuthenticatedLayout>
</template>
