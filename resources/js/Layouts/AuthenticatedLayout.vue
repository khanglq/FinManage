<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import AppFooter from '../Components/Layout/AppFooter.vue';
import AppSidebar from '../Components/Layout/AppSidebar.vue';
import AppTopbar from '../Components/Layout/AppTopbar.vue';
import FlashMessages from '../Components/Layout/FlashMessages.vue';
import PageHeader from '../Components/Layout/PageHeader.vue';
import DirtyNavigationDialog from '../Components/Scope/DirtyNavigationDialog.vue';
import { installDirtyNavigationGuard } from '../navigation/dirtyNavigation';
import { useI18nText } from '../i18n';

const props = defineProps({
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    breadcrumbs: { type: Array, default: () => [] },
    hideHeader: { type: Boolean, default: false },
});

const page = usePage();
const sidebarOpen = ref(false);
const { t } = useI18nText();
let removeDirtyGuard;
onMounted(() => { removeDirtyGuard = installDirtyNavigationGuard(() => t('unsaved_changes_message', 'Bạn có thay đổi chưa lưu. Nếu rời đi, dữ liệu đang nhập sẽ bị bỏ.')); });
onBeforeUnmount(() => removeDirtyGuard?.());

const routeTitles = {
    '/dashboard': 'dashboard',
    '/transactions': 'transactions',
    '/income': 'income',
    '/expense': 'expense',
    '/upcoming-income': 'upcoming_income',
    '/upcoming-expense': 'upcoming_expense',
    '/accounts': 'accounts',
    '/personal/finance': 'personal_finance',
    '/personal/finance/accounts': 'personal_accounts',
    '/personal/finance/categories': 'personal_categories',
    '/personal/finance/transactions': 'personal_transactions',
    '/personal/finance/contributions': 'personal_team_contributions',
    '/personal/finance/budgets': 'personal_budgets',
    '/personal/finance/goals': 'personal_goals',
    '/personal/finance/calendar': 'personal_calendar_upcoming',
    '/personal/finance/reports': 'personal_reports',
    '/personal/finance/team-payments': 'personal_team_payments',
    '/teams': 'teams',
    '/categories': 'categories_full',
    '/budgets': 'budgets',
    '/goals': 'goals_full',
    '/reports': 'reports_all',
    '/reports/transactions': 'reports_transactions',
    '/reports/monthly': 'reports_monthly',
    '/reports/income-vs-expense': 'reports_income_expense',
    '/reports/accounts': 'reports_accounts',
    '/organizations/default-organization/category-mappings': 'organization_category_mappings',
    '/organizations/default-organization/roll-up-report': 'organization_rollup_report',
    '/admin': 'admin_overview',
    '/admin/users': 'users_manage',
    '/admin/scopes': 'admin_scopes',
    '/admin/invitations': 'admin_invitations',
    '/admin/data-quality': 'admin_data_quality',
    '/admin/audit-log': 'admin_audit_log',
    '/admin/settings': 'system_settings',
    '/settings': 'settings',
    '/settings/profile': 'profile',
    '/settings/users': 'users_manage',
};

const currentPath = computed(() => page.url.split('?')[0]);
const resolvedTitle = computed(() => props.title || t(routeTitles[currentPath.value], 'FinManage'));
const flash = computed(() => page.props.flash || {});

function toggleSidebar() {
    sidebarOpen.value = !sidebarOpen.value;
}

function closeSidebar(restoreFocus = false) {
    sidebarOpen.value = false;
    if (restoreFocus) {
        document.querySelector('[data-testid="mobile-menu-button"]')?.focus();
    }
}
</script>

<template>
    <Head :title="resolvedTitle" />
    <div id="layout-wrapper" class="layout-wrapper" data-testid="app-shell">
        <DirtyNavigationDialog />
        <AppTopbar :title="resolvedTitle" @toggle-sidebar="toggleSidebar" />
        <AppSidebar :open="sidebarOpen" @close="closeSidebar($event === true)" />
        <div
            class="vertical-overlay"
            :class="{ 'is-visible': sidebarOpen }"
            data-testid="sidebar-overlay"
            @click="closeSidebar(true)"
        />

        <main class="main-content">
            <div class="page-content">
                <PageHeader
                    v-if="!hideHeader"
                    :title="resolvedTitle"
                    :subtitle="subtitle"
                    :breadcrumbs="breadcrumbs"
                >
                    <template v-if="$slots.actions" #actions>
                        <slot name="actions" />
                    </template>
                </PageHeader>
                <FlashMessages :flash="flash" />
                <slot />
            </div>
            <AppFooter />
        </main>
    </div>
</template>
