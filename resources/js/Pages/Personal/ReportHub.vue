<script setup>
import { Link } from '@inertiajs/vue3';
import { BarChart3 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import { useI18nText } from '../../i18n';

const { t } = useI18nText();
const reports = [
    ['all', 'reports_hub_transactions'], ['income', 'reports_hub_income'], ['expense', 'reports_hub_expense'],
    ['upcoming-income', 'reports_hub_upcoming_income'], ['upcoming-expense', 'reports_hub_upcoming_expense'],
];
</script>

<template>
    <AuthenticatedLayout :title="t('personal_reports')" :subtitle="t('reports_hub_subtitle')">
        <section class="report-hub-grid" data-testid="personal-reports-hub">
            <Link v-for="[kind, label] in reports" :key="kind" :href="`/personal/finance/reports/transactions/${kind}`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t(label) }}</strong>
            </Link>
            <Link v-for="[kind, label] in [['monthly', 'reports_hub_monthly'], ['income-vs-expense', 'reports_hub_income_vs_expense'], ['categories', 'category_report']]" :key="kind" :href="`/personal/finance/reports/analysis/${kind}`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t(label) }}</strong>
            </Link>
            <Link href="/personal/finance/reports/accounts" class="report-hub-item"><span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('reports_hub_accounts') }}</strong></Link>
            <Link href="/personal/finance/reports/budgets" class="report-hub-item"><span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('budget_report_title') }}</strong></Link>
            <Link href="/personal/finance/reports" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('personal_reports_overview', 'Tổng quan báo cáo') }}</strong>
            </Link>
        </section>
    </AuthenticatedLayout>
</template>
