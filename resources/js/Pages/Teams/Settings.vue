<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ContributionSettingsForm from '../../Components/Teams/ContributionSettingsForm.vue';
import { useI18nText } from '../../i18n';

defineProps({
    team: { type: Object, required: true },
    settings: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    subCategories: { type: Array, default: () => [] },
});
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('team_settings', 'Cài đặt nhóm')" :subtitle="team.name">
        <ContentCard :title="t('team_contribution_readiness', 'Cài đặt đóng quỹ')">
            <ContributionSettingsForm v-if="team.status === 'active'" :team-id="team.code" :settings="settings" :accounts="accounts" :sub-categories="subCategories" />
            <div v-else class="alert alert-info" role="status">{{ t('team_contribution_team_inactive', 'Đội nhóm không còn hoạt động.') }}</div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
