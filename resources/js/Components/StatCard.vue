<script setup>
import MoneyText from './MoneyText.vue';

defineProps({
    label: { type: String, required: true },
    value: { type: [Number, String], required: true },
    tone: { type: String, default: 'neutral' },
    asMoney: { type: Boolean, default: true },
});
</script>

<template>
    <div class="stat-card p-3 h-100">
        <div class="small-label mb-2">{{ label }}</div>
        <div class="fs-4 fw-bold">
            <MoneyText v-if="asMoney" :amount="value" :signed="tone !== 'neutral'" />
            <span v-else>{{ value }}</span>
        </div>
    </div>
</template>
