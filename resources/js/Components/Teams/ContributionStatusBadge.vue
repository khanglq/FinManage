<script setup>
import { computed } from 'vue';
import StatusBadge from '../Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    status: { type: String, required: true },
});

const { t } = useI18nText();
const tone = computed(() => ({
    pending_confirmation: 'warning',
    confirmed: 'success',
    rejected: 'danger',
}[props.status] || 'info'));
const label = computed(() => ({
    pending_confirmation: t('team_contribution_status_pending', 'Chờ xác nhận'),
    confirmed: t('team_contribution_status_confirmed', 'Đã xác nhận'),
    rejected: t('team_contribution_status_rejected', 'Đã từ chối'),
}[props.status] || props.status));
</script>

<template>
    <StatusBadge :tone="tone">{{ label }}</StatusBadge>
</template>
