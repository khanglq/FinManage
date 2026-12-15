<script setup>
import { Link } from '@inertiajs/vue3';
import { BarChart3, CalendarClock, Landmark, TrendingDown, TrendingUp } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ReportTabs from '../../Components/ReportTabs.vue';
import { useI18nText } from '../../i18n';

defineProps({
    reports: { type: Array, default: () => [] },
    reportBasePath: { type: String, default: '/reports' },
});

const iconMap = {
    transactions: BarChart3,
    income: TrendingUp,
    expense: TrendingDown,
    'upcoming-income': CalendarClock,
    'upcoming-expense': CalendarClock,
    'income-vs-expense': BarChart3,
    monthly: BarChart3,
    accounts: Landmark,
    'organization-rollup': BarChart3,
};
const { t } = useI18nText();

function reportTitle(report) {
    return t(report.title_key);
}
</script>

<template>
    <AuthenticatedLayout :title="t('reports_all')" :subtitle="t('reports_hub_subtitle')">
        <ReportTabs :base-path="reportBasePath" />

        <section class="report-hub-grid" data-testid="reports-hub">
            <Link
                v-for="report in reports"
                :key="report.key"
                :href="report.href"
                class="report-hub-item"
            >
                <span class="report-hub-icon">
                    <component :is="iconMap[report.key] || BarChart3" :size="22" />
                </span>
                <span>
                    <strong>{{ reportTitle(report) }}</strong>
                </span>
            </Link>
        </section>
    </AuthenticatedLayout>
</template>
