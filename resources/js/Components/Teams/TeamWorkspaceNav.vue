<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppSelect from '../Form/AppSelect.vue';
import StatusBadge from '../Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    team: { type: Object, required: true },
});
const page = usePage();
const { t } = useI18nText();
const permissionSet = computed(() => new Set(page.props.auth?.team_permissions || []));
const teams = computed(() => page.props.teams?.accessible || []);
const selectedTeamId = computed({
    get: () => String(props.team.code),
    set: (teamId) => router.visit(`/teams/${encodeURIComponent(teamId)}`),
});
const basePath = computed(() => `/teams/${encodeURIComponent(props.team.code)}`);
const tabs = computed(() => [
    { key: 'overview', label: t('team_overview', 'Tổng quan'), href: basePath.value, permission: 'teams.view', exact: true },
    { key: 'transactions', label: t('transactions', 'Giao dịch'), href: `${basePath.value}/transactions`, permission: 'transactions.view' },
    { key: 'accounts', label: t('accounts', 'Tài khoản'), href: `${basePath.value}/accounts`, permission: 'accounts.view' },
    { key: 'categories', label: t('categories', 'Hạng mục'), href: `${basePath.value}/categories`, permission: 'categories.view' },
    { key: 'contributions', label: t('team_contributions', 'Đóng quỹ'), href: `${basePath.value}/contributions`, permission: 'teams.contributions.view' },
    { key: 'settlements', label: t('team_settlements', 'Quyết toán'), href: `${basePath.value}/settlements`, permission: 'teams.settlements.view' },
    { key: 'members', label: t('members', 'Thành viên'), href: `${basePath.value}/members`, permission: 'teams.members.manage' },
    { key: 'reports', label: t('reports', 'Báo cáo'), href: `${basePath.value}/reports/hub`, activePrefix: `${basePath.value}/reports`, permission: 'reports.view' },
].filter((tab) => permissionSet.value.has(tab.permission)));
const teamOptions = computed(() => teams.value.map((team) => ({
    value: String(team.code),
    label: team.code ? `${team.name} (${team.code})` : team.name,
})));

function isActive(tab) {
    const path = page.url.split('?')[0];
    const prefix = tab.activePrefix || tab.href;
    return tab.exact ? path === prefix : path === prefix || path.startsWith(`${prefix}/`);
}
</script>

<template>
    <section class="team-workspace-band" data-testid="team-workspace-nav">
        <div class="team-workspace-heading">
            <div class="team-workspace-identity">
                <div>
                    <strong>{{ team.name }}</strong>
                    <span v-if="team.code" class="text-muted">{{ team.code }}</span>
                </div>
                <StatusBadge tone="success">{{ t('status_' + (team.status || 'active'), team.status || 'active') }}</StatusBadge>
            </div>
            <div v-if="teams.length > 1" class="team-switcher-field">
                <span class="team-switcher-label">{{ t('switch_team', 'Chuyển đội nhóm') }}</span>
                <AppSelect id="team-switcher" v-model="selectedTeamId" :options="teamOptions" />
            </div>
        </div>
        <nav class="team-workspace-tabs" :aria-label="t('team_workspace_navigation', 'Điều hướng đội nhóm')">
            <Link v-for="tab in tabs" :key="tab.key" :href="tab.href" class="team-workspace-tab" :class="{ active: isActive(tab) }" :data-testid="`team-tab-${tab.key}`">
                {{ tab.label }}
            </Link>
        </nav>
    </section>
</template>

<style scoped>
.team-workspace-band {
    border-bottom: 1px solid var(--bs-border-color);
    margin-bottom: 1rem;
    padding-bottom: 0.75rem;
}

.team-workspace-heading,
.team-workspace-identity,
.team-workspace-tabs {
    align-items: center;
    display: flex;
}

.team-workspace-heading {
    gap: 1rem;
    justify-content: space-between;
    margin-bottom: 0.75rem;
}

.team-workspace-identity {
    gap: 0.625rem;
    min-width: 0;
}

.team-workspace-identity div {
    display: grid;
    min-width: 0;
}

.team-workspace-identity strong,
.team-workspace-identity span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.team-switcher-field {
    display: grid;
    flex: 0 1 20rem;
    gap: 0.25rem;
    min-width: min(100%, 15rem);
}

.team-switcher-label {
    color: var(--bs-secondary-color);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
}

.team-workspace-tabs {
    gap: 0.25rem;
    min-height: 2.25rem;
    overflow-x: auto;
}

.team-workspace-tab {
    border-bottom: 2px solid transparent;
    color: var(--bs-secondary-color);
    flex: 0 0 auto;
    font-size: 0.875rem;
    padding: 0.5rem 0.625rem;
    text-decoration: none;
}

.team-workspace-tab.active {
    border-bottom-color: var(--bs-primary);
    color: var(--bs-primary);
    font-weight: 600;
}

@media (max-width: 575.98px) {
    .team-workspace-heading {
        align-items: stretch;
        flex-direction: column;
    }

    .team-switcher-field {
        flex-basis: auto;
        width: 100%;
    }
}
</style>
