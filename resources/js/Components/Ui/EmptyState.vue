<script setup>
import { useI18nText } from '../../i18n';

defineProps({
    title: { type: String, default: '' },
    message: { type: String, default: '' },
});
const { t } = useI18nText();
</script>

<template>
    <div class="empty-state">
        <div class="empty-state-title">{{ title || t('empty_data', 'Chưa có dữ liệu') }}</div>
        <p v-if="message" class="empty-state-message">{{ message }}</p>
        <slot />
    </div>
</template>
