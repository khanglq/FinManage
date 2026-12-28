<script setup>
import { computed } from 'vue';
import { router } from '@inertiajs/vue3';
import {
    Building2,
    ChevronDown,
    FolderKanban,
    Plus,
    ShieldCheck,
    UserRound,
    UsersRound,
} from '@lucide/vue';
import ScopeBadge from './ScopeBadge.vue';
import { useI18nText } from '../../i18n';
import { scopeRoleLabel } from '../../i18n/scopeRoleLabel';
import { requestGuardedAction } from '../../navigation/dirtyNavigation';

const props = defineProps({
    payload: { type: Object, default: null },
});
const { t } = useI18nText();
function navigate(event, href) {
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    requestGuardedAction(() => router.visit(href));
}

const active = computed(() => props.payload?.active || {
    kind: 'none',
    name: 'FinManage',
    parent: null,
});

const groups = computed(() => props.payload?.groups || {});
const createActions = computed(() => props.payload?.createActions || {});
const scopeStatusKeys = {
    active: 'status_active',
    paused: 'status_paused',
    completed: 'status_completed',
    archived: 'status_archived',
};

const groupDefinitions = computed(() => [
    { key: 'personal', labelKey: 'scope_group_personal', icon: UserRound, items: groups.value.personal || [] },
    { key: 'organizations', labelKey: 'scope_group_organizations', icon: Building2, items: groups.value.organizations || [] },
    { key: 'projects', labelKey: 'scope_group_projects', icon: FolderKanban, items: groups.value.projects || [] },
    { key: 'teams', labelKey: 'scope_group_teams', icon: UsersRound, items: groups.value.teams || [] },
    { key: 'admin', labelKey: 'scope_group_admin', icon: ShieldCheck, items: groups.value.admin || [] },
].filter((group) => group.items.length > 0));

const createActionDefinitions = computed(() => [
    { key: 'organization', labelKey: 'create_organization_workspace', icon: Building2, href: createActions.value.organization },
    { key: 'project', labelKey: 'create_project_workspace', icon: FolderKanban, href: createActions.value.project },
    { key: 'team', labelKey: 'create_team_workspace', icon: UsersRound, href: createActions.value.team },
].filter((action) => action.href));

const activeSubtitle = computed(() => {
    if (active.value?.parent?.name) {
        return `${t('parent_scope', 'Parent')}: ${active.value.parent.name}`;
    }

    if (active.value?.roleLabel) {
        return `${t('role', 'Role')}: ${scopeRoleLabel(active.value.roleLabel, t)}`;
    }

    if (active.value?.kind === 'admin') {
        return t('system_context', 'System context');
    }

    if (active.value?.kind === 'personal') {
        return t('personal_workspace_context', 'Private owner workspace');
    }

    return t('current_workspace');
});
</script>

<template>
    <div class="dropdown scope-switcher" data-testid="scope-switcher">
        <button
            class="scope-switcher-trigger"
            type="button"
            data-bs-toggle="dropdown"
            aria-expanded="false"
            data-testid="scope-switcher-trigger"
            :title="t('change_workspace', 'Chuyển vùng làm việc')"
        >
            <ScopeBadge :kind="active.kind" />
            <span class="scope-switcher-copy">
                <strong>{{ active.name || 'FinManage' }}</strong>
                <small>{{ activeSubtitle }}</small>
            </span>
            <ChevronDown :size="16" class="scope-switcher-chevron" />
        </button>

        <div class="dropdown-menu scope-switcher-menu shadow-sm">
            <div class="scope-switcher-active">
                <ScopeBadge :kind="active.kind" />
                <div>
                    <strong>{{ active.name || 'FinManage' }}</strong>
                    <span>{{ activeSubtitle }}</span>
                </div>
            </div>

            <template v-for="group in groupDefinitions" :key="group.key">
                <div class="scope-switcher-group-label">
                    <component :is="group.icon" :size="14" />
                    <span>{{ t(group.labelKey) }}</span>
                </div>
                <a
                    v-for="item in group.items"
                    :key="`${item.kind}-${item.id || 'self'}`"
                    class="dropdown-item scope-switcher-item"
                    :class="{ active: item.isActive }"
                    :href="item.href"
                    @click="navigate($event, item.href)"
                    :data-testid="`scope-switcher-${item.kind}-${item.id || 'self'}`"
                >
                    <span class="scope-switcher-item-main">
                        <span>{{ item.name }}</span>
                        <small v-if="item.parentName">{{ item.parentName }}</small>
                    </span>
                    <span v-if="item.badge" class="scope-switcher-item-badge">{{ scopeStatusKeys[item.badge] ? t(scopeStatusKeys[item.badge]) : item.badge }}</span>
                </a>
            </template>

            <div v-if="createActionDefinitions.length" class="scope-switcher-create">
                <div class="scope-switcher-group-label">
                    <Plus :size="14" />
                    <span>{{ t('create_workspace', 'Create workspace') }}</span>
                </div>
                <a
                    v-for="action in createActionDefinitions"
                    :key="action.key"
                    class="dropdown-item scope-switcher-item"
                    :href="action.href"
                    @click="navigate($event, action.href)"
                    :data-testid="`scope-switcher-create-${action.key}`"
                >
                    <span class="scope-switcher-item-main">
                        <span>{{ t(action.labelKey, action.labelKey) }}</span>
                    </span>
                    <component :is="action.icon" :size="16" class="text-muted" />
                </a>
            </div>
        </div>
    </div>
</template>
