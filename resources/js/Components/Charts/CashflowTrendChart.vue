<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import VChart from './echarts';
import EmptyState from '../Ui/EmptyState.vue';
import { formatMoney } from './chartFormatters';
import { useI18nText } from '../../i18n';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    height: { type: Number, default: 320 },
    currency: { type: String, default: null },
});

const page = usePage();
const { t } = useI18nText();
const currency = computed(() => props.currency || page.props.app?.currency || 'VND');
const decimals = computed(() => page.props.app?.amount_decimals ?? 3);
const hasData = computed(() => props.rows.some((row) => Number(row.income) || Number(row.expense)));
const series = computed(() => [
    { name: t('income', 'Thu'), data: props.rows.map((row) => Number(row.income || 0)) },
    { name: t('expense', 'Chi'), data: props.rows.map((row) => Number(row.expense || 0)) },
]);
const money = (value) => formatMoney(value, currency.value, decimals.value);
const options = computed(() => ({
    color: ['#0ab39c', '#f06548'],
    textStyle: { fontFamily: 'Inter, Segoe UI, sans-serif' },
    legend: { right: 0 },
    grid: { containLabel: true },
    tooltip: { trigger: 'axis', valueFormatter: money },
    xAxis: { type: 'category', data: props.rows.map((row) => row.month), axisLabel: { color: '#878a99' } },
    yAxis: { type: 'value', axisLabel: { formatter: money, color: '#878a99' } },
    series: series.value.map((item) => ({
        ...item,
        type: 'line',
        smooth: true,
        lineStyle: { width: 3 },
        areaStyle: { opacity: 0.14 },
    })),
}));
</script>

<template>
    <div class="chart-container" data-testid="cashflow-trend-chart">
        <VChart v-if="hasData" autoresize :init-options="{ renderer: 'svg' }" :option="options" :style="{ height: height + 'px' }" />
        <EmptyState v-else :title="t('empty_trend', 'Chưa có dữ liệu xu hướng')" :message="t('empty_trend_message', 'Các giao dịch sau khi seed hoặc nhập mới sẽ hiển thị tại đây.')" />
    </div>
</template>
