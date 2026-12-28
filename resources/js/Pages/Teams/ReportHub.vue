<script setup>
import { Link } from '@inertiajs/vue3';
import { BarChart3 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ team: Object, can_view_transactions: Boolean, can_view_accounts: Boolean, can_view_contributions: Boolean, can_view_settlements: Boolean });
const { t } = useI18nText();
const base = `/teams/${encodeURIComponent(props.team.code)}/reports`;
const reports = [['all', 'reports_hub_transactions'], ['income', 'reports_hub_income'], ['expense', 'reports_hub_expense'],
    ['upcoming-income', 'reports_hub_upcoming_income'], ['upcoming-expense', 'reports_hub_upcoming_expense']];
</script>

<template>
    <AuthenticatedLayout :title="t('team_reports')" :subtitle="team.name">
        <section class="report-hub-grid" data-testid="team-reports-hub">
            <Link v-if="can_view_accounts" :href="`${base}/accounts`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('reports_hub_accounts') }}</strong>
            </Link>
            <Link v-if="can_view_contributions" :href="`${base}/contributions`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('contribution_report_title') }}</strong>
            </Link>
            <Link v-if="can_view_settlements" :href="`${base}/settlements`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('settlement_report_title') }}</strong>
            </Link>
            <template v-if="can_view_transactions">
                <Link v-for="[kind, label] in reports" :key="kind" :href="`${base}/transactions/${kind}`" class="report-hub-item">
                    <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t(label) }}</strong>
                </Link>
            </template>
            <Link v-for="[kind, label] in [['monthly', 'reports_hub_monthly'], ['income-vs-expense', 'reports_hub_income_vs_expense'], ['categories', 'category_report']]" :key="kind" :href="`${base}/analysis/${kind}`" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t(label) }}</strong>
            </Link>
            <Link :href="base" class="report-hub-item">
                <span class="report-hub-icon"><BarChart3 :size="22" /></span><strong>{{ t('personal_reports_overview') }}</strong>
            </Link>
        </section>
    </AuthenticatedLayout>
</template>
