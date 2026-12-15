<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import VChart from './echarts';
import EmptyState from '../Ui/EmptyState.vue';
import { formatMoney } from './chartFormatters';
import { useI18nText } from '../../i18n';

const props = defineProps({
    rows: { type: Array, default: () => [] },
    title: { type: String, default: '' },
    colors: { type: Array, default: () => ['#405189', '#0ab39c', '#f7b84b', '#f06548', '#299cdb'] },
    currency: { type: String, default: null },
});

const page = usePage();
const { t } = useI18nText();
const currency = computed(() => props.currency || page.props.app?.currency || 'VND');
const decimals = computed(() => page.props.app?.amount_decimals ?? 3);
const hasData = computed(() => props.rows.some((row) => Number(row.amount)));
const series = computed(() => props.rows.map((row) => Number(row.amount || 0)));
const money = (value) => formatMoney(value, currency.value, decimals.value);
const options = computed(() => ({
    color: props.colors,
    textStyle: { fontFamily: 'Inter, Segoe UI, sans-serif' },
    legend: { bottom: 0 },
    tooltip: { trigger: 'item', valueFormatter: money },
    title: {
        text: props.title || t('total', 'Tổng'),
        subtext: money(series.value.reduce((sum, value) => sum + value, 0)),
        left: 'center',
        top: '40%',
    },
    series: [{
        type: 'pie',
        radius: ['44%', '68%'],
        label: { show: false },
        data: props.rows.map((row, index) => ({ name: row.category, value: series.value[index] })),
    }],
}));
</script>

<template>
    <div class="chart-container">
        <VChart v-if="hasData" autoresize :init-options="{ renderer: 'svg' }" :option="options" style="height: 300px" />
        <EmptyState v-else :title="t('empty_category_data', 'Chưa có dữ liệu :name').replace(':name', title.toLowerCase())" />
    </div>
</template>
