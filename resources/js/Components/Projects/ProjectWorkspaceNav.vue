<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AppSelect from '../Form/AppSelect.vue';
import StatusBadge from '../Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    project: { type: Object, required: true },
});

const page = usePage();
const { t } = useI18nText();
const permissionSet = computed(() => new Set(page.props.auth?.project_permissions || []));
const projects = computed(() => page.props.projects?.accessible || []);
const selectedProjectId = computed({
    get: () => String(props.project.code),
    set: (projectCode) => router.visit(`/projects/${encodeURIComponent(projectCode)}`),
});
const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const tabs = computed(() => [
    { key: 'overview', label: t('project_overview', 'Tổng quan'), href: basePath.value, permission: 'dashboard.view', exact: true },
    { key: 'transactions', label: t('transactions', 'Giao dịch'), href: `${basePath.value}/transactions`, permission: 'transactions.view' },
    { key: 'accounts', label: t('accounts', 'Tài khoản'), href: `${basePath.value}/accounts`, permission: 'accounts.view' },
    { key: 'budgets', label: t('budgets', 'Ngân sách'), href: `${basePath.value}/budgets`, permission: 'budgets.view' },
    { key: 'goals', label: t('goals', 'Mục tiêu'), href: `${basePath.value}/goals`, permission: 'goals.view' },
    { key: 'categories', label: t('categories', 'Hạng mục'), href: `${basePath.value}/categories`, permission: 'categories.view' },
    { key: 'members', label: t('members', 'Thành viên'), href: `${basePath.value}/members`, permission: 'projects.members.manage' },
    { key: 'roles', label: t('roles', 'Vai trò'), href: `${basePath.value}/roles`, permission: 'projects.roles.manage' },
    { key: 'reports', label: t('reports', 'Báo cáo'), href: `${basePath.value}/reports/hub`, activePrefix: `${basePath.value}/reports`, permission: 'reports.categories.view' },
].filter((tab) => permissionSet.value.has(tab.permission)));
const projectOptions = computed(() => projects.value.map((project) => ({
    value: String(project.code),
    label: project.code ? `${project.name} (${project.code})` : project.name,
})));
const statusLabel = computed(() => ({
    active: t('project_status_active', 'Đang chạy'),
    paused: t('project_status_paused', 'Tạm dừng'),
    completed: t('project_status_completed', 'Hoàn tất'),
    archived: t('project_status_archived', 'Đã lưu trữ'),
}[props.project.status] || props.project.status));
const statusTone = computed(() => ({
    active: 'success',
    paused: 'warning',
    completed: 'info',
    archived: 'neutral',
}[props.project.status] || 'neutral'));

function isActive(tab) {
    const path = page.url.split('?')[0];

    const prefix = tab.activePrefix || tab.href;
    return tab.exact ? path === prefix : path === prefix || path.startsWith(`${prefix}/`);
}
</script>

<template>
    <section class="project-workspace-band" data-testid="project-workspace">
        <div class="project-workspace-heading">
            <div class="project-workspace-identity">
                <span class="project-workspace-swatch" :style="{ backgroundColor: project.color || '#64748b' }" aria-hidden="true" />
                <div>
                    <strong>{{ project.name }}</strong>
                    <span v-if="project.code" class="text-muted">{{ project.code }}</span>
                </div>
                <StatusBadge :tone="statusTone">{{ statusLabel }}</StatusBadge>
            </div>
            <div v-if="projects.length > 1" class="project-switcher-field" data-testid="project-switcher-field">
                <span class="project-switcher-label">{{ t('switch_project', 'Chuyển project') }}</span>
                <AppSelect
                    id="project-switcher"
                    v-model="selectedProjectId"
                    class="project-switcher-select"
                    :options="projectOptions"
                    :placeholder="t('switch_project', 'Chuyển project')"
                    testid="project-switcher"
                />
            </div>
        </div>
        <nav class="project-workspace-tabs" :aria-label="t('project_workspace_navigation', 'Điều hướng dự án')">
            <Link
                v-for="tab in tabs"
                :key="tab.key"
                :href="tab.href"
                class="project-workspace-tab"
                :class="{ active: isActive(tab) }"
                :data-testid="`project-tab-${tab.key}`"
            >
                {{ tab.label }}
            </Link>
        </nav>
    </section>
</template>

<style scoped>
.project-workspace-band {
    border-bottom: 1px solid var(--bs-border-color);
    margin-bottom: 1rem;
    padding-bottom: 0.75rem;
}

.project-workspace-heading,
.project-workspace-identity,
.project-workspace-tabs {
    align-items: center;
    display: flex;
}

.project-workspace-heading {
    gap: 1rem;
    justify-content: space-between;
    margin-bottom: 0.75rem;
}

.project-workspace-identity {
    gap: 0.625rem;
    min-width: 0;
}

.project-workspace-identity div {
    display: grid;
    min-width: 0;
}

.project-workspace-identity strong,
.project-workspace-identity span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.project-switcher-field {
    align-items: flex-start;
    display: grid;
    flex: 0 1 20rem;
    gap: 0.25rem;
    min-width: min(100%, 15rem);
}

.project-switcher-label {
    color: var(--bs-secondary-color);
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
}

.project-switcher-select {
    width: 100%;
}

.project-workspace-swatch {
    border: 1px solid rgba(15, 23, 42, 0.16);
    border-radius: 50%;
    flex: 0 0 0.75rem;
    height: 0.75rem;
    width: 0.75rem;
}

.project-workspace-tabs {
    gap: 0.25rem;
    min-height: 2.25rem;
    overflow-x: auto;
}

.project-workspace-tab {
    border-bottom: 2px solid transparent;
    color: var(--bs-secondary-color);
    flex: 0 0 auto;
    font-size: 0.875rem;
    padding: 0.5rem 0.625rem;
    text-decoration: none;
}

.project-workspace-tab.active {
    border-bottom-color: var(--bs-primary);
    color: var(--bs-primary);
    font-weight: 600;
}

@media (max-width: 575.98px) {
    .project-workspace-heading {
        align-items: stretch;
        flex-direction: column;
    }

    .project-switcher-field {
        flex-basis: auto;
        width: 100%;
    }
}
</style>
