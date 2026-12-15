<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { formatMoneyAmount } from './moneyDisplay';
import { useI18nText } from '../i18n';

const props = defineProps({
    amount: { type: [Number, String], required: true },
    currency: { type: String, default: null },
    signed: { type: Boolean, default: false },
});

const page = usePage();
const { t } = useI18nText();
const decimals = computed(() => page.props.app?.amount_decimals ?? 3);
const currency = computed(() => props.currency || page.props.app?.currency || 'VND');
const value = computed(() => Number(props.amount || 0));
const formatted = computed(() => {
    const prefix = props.signed && value.value > 0 ? '+' : '';
    const label = currency.value === 'UNKNOWN' ? t('currency_unknown', 'Tiền tệ chưa xác định') : currency.value;
    return `${prefix}${formatMoneyAmount(props.amount, decimals.value)} ${label}`;
});
</script>

<template>
    <span :class="{ 'money-positive': signed && value > 0, 'money-negative': signed && value < 0 }">
        {{ formatted }}
    </span>
</template>
