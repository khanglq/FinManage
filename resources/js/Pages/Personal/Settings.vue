<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ScopeTimezoneSettings from '../../Components/Scope/ScopeTimezoneSettings.vue';
import { useI18nText } from '../../i18n';
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('personal_finance_settings')">
        <ContentCard :title="t('personal_finance_settings')"><ScopeTimezoneSettings /></ContentCard>
    </AuthenticatedLayout>
</template>
