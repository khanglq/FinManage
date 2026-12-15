<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import VChart from './echarts';
import EmptyState from '../Ui/EmptyState.vue';
import { formatMoney } from './chartFormatters';
import { useI18nText } from '../../i18n';

const props = defineProps({
    accounts: { type: Array, default: () => [] },
});

const page = usePage();
const { t } = useI18nText();
const currency = computed(() => page.props.app?.currency || 'VND');
const decimals = computed(() => page.props.app?.amount_decimals ?? 3);
const visibleAccounts = computed(() => props.accounts.filter((account) => account.current_balance != null && account.currency === currency.value));
const hasData = computed(() => visibleAccounts.value.length > 0);
const series = computed(() => [{
    name: t('balance', 'Số dư'),
    data: visibleAccounts.value.map((account) => Number(account.current_balance)),
}]);
const money = (value) => formatMoney(value, currency.value, decimals.value);
const options = computed(() => ({
    color: ['#405189'],
    textStyle: { fontFamily: 'Inter, Segoe UI, sans-serif' },
    grid: { containLabel: true },
    tooltip: { trigger: 'axis', valueFormatter: money },
    xAxis: { type: 'category', data: visibleAccounts.value.map((account) => account.name), axisLabel: { color: '#878a99' } },
    yAxis: { type: 'value', axisLabel: { formatter: money, color: '#878a99' } },
    series: series.value.map((item) => ({
        ...item,
        type: 'bar',
        barWidth: '48%',
        itemStyle: { borderRadius: 5 },
    })),
}));
</script>

<template>
    <div class="chart-container">
        <VChart v-if="hasData" autoresize :init-options="{ renderer: 'svg' }" :option="options" style="height: 300px" />
        <EmptyState v-else :title="t('balance_not_available', 'Không có số dư được phép xem')" />
    </div>
</template>
