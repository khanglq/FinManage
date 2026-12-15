<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useI18nText } from '../i18n';
import { usePermissions } from '../composables/usePermissions';

const page = usePage();
const props = defineProps({ basePath: { type: String, required: true } });
const { t } = useI18nText();
const { can, canAll } = usePermissions();
const tabs = [
    { labelKey: 'all', path: '/transactions', permission: 'reports.transactions.view' },
    { labelKey: 'income', path: '/income', permission: 'reports.transactions.view' },
    { labelKey: 'expense', path: '/expense', permission: 'reports.transactions.view' },
    { labelKey: 'upcoming_income', path: '/upcoming-income', permission: 'reports.transactions.view' },
    { labelKey: 'upcoming_expense', path: '/upcoming-expense', permission: 'reports.transactions.view' },
    { labelKey: 'reports_income_expense', path: '/income-vs-expense', permission: 'reports.income-vs-expense.view' },
    { labelKey: 'reports_monthly_short', path: '/monthly', permission: 'reports.monthly.view' },
    { labelKey: 'accounts', path: '/accounts', permission: 'reports.accounts.view' },
    { labelKey: 'organization_rollup_report_short', path: '/roll-up-report', organizationPath: true, permission: 'reports.rollup.view' },
];
const visibleTabs = computed(() => tabs.filter((tab) => (tab.permissions ? canAll(tab.permissions) : can(tab.permission)))
    .map((tab) => ({ ...tab, href: `${tab.organizationPath ? props.basePath.replace(/\/reports$/, '') : props.basePath}${tab.path}` })));
</script>

<template>
    <nav class="report-tabs" :aria-label="t('reports')">
        <Link
            v-for="tab in visibleTabs"
            :key="tab.href"
            :href="tab.href"
            class="report-tab"
            :class="{ active: page.url.split('?')[0] === tab.href }"
        >
            {{ t(tab.labelKey) }}
        </Link>
    </nav>
</template>
