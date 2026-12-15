<script setup>
import MoneyText from '../MoneyText.vue';

defineProps({
    label: { type: String, required: true },
    value: { type: [Number, String], required: true },
    helper: { type: String, default: '' },
    tone: { type: String, default: 'neutral' },
    icon: { type: [Object, Function], default: null },
    money: { type: Boolean, default: true },
    signed: { type: Boolean, default: false },
    currency: { type: String, default: null },
});
</script>

<template>
    <div class="metric-card" :class="`metric-${tone}`">
        <div class="metric-icon" v-if="icon">
            <component :is="icon" :size="20" />
        </div>
        <div class="metric-content">
            <div class="metric-label">{{ label }}</div>
            <div class="metric-value">
                <MoneyText v-if="money" :amount="value" :signed="signed" :currency="currency" />
                <span v-else>{{ value }}</span>
            </div>
            <div v-if="helper" class="metric-helper">{{ helper }}</div>
        </div>
    </div>
</template>
