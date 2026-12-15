<script setup>
import MoneyText from './MoneyText.vue';
import { useI18nText } from '../i18n';

defineProps({ entries: { type: Array, default: () => [] }, currency: { type: String, default: null } });
const { t } = useI18nText();
</script>

<template>
    <details class="mt-2" data-testid="goal-progress-history">
        <summary class="small">{{ t('goal_progress_history', 'Lịch sử góp mục tiêu') }}</summary>
        <ul v-if="entries.length" class="list-unstyled small mt-2 mb-0">
            <li v-for="entry in entries" :key="entry.id" class="d-flex justify-content-between gap-3">
                <span>{{ String(entry.recorded_on).slice(0, 10) }}</span>
                <MoneyText :amount="entry.amount" :currency="currency" />
            </li>
        </ul>
        <p v-else class="small text-muted mt-2 mb-0">{{ t('goal_progress_history_empty', 'Chưa có lịch sử góp.') }}</p>
    </details>
</template>
