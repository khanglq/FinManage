<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18nText } from '../../i18n';

const props = defineProps({
    groups: { type: Array, required: true },
    currentUrl: { type: String, required: true },
    permissions: {
        type: Array,
        default: () => [],
    },
    globalPermissions: {
        type: Array,
        default: () => [],
    },
    canOpenProjects: { type: Boolean, default: false },
    activeProject: { type: Object, default: null },
    activeTeam: { type: Object, default: null },
    projectPermissions: {
        type: Array,
        default: () => [],
    },
});
const emit = defineEmits(['navigate']);
const { t } = useI18nText();
const permissionSet = computed(() => new Set(props.permissions));
const globalPermissionSet = computed(() => new Set(props.globalPermissions));
const projectPermissionSet = computed(() => new Set(props.projectPermissions));
const visibleGroups = computed(() => props.groups
    .map((group) => ({
        ...group,
        items: group.items
            .map(resolveItem)
            .filter(Boolean)
            .filter(canShow),
    }))
    .filter((group) => group.items.length > 0));

function resolveItem(item) {
    if (Object.prototype.hasOwnProperty.call(item, 'teamPath')) {
        if (!props.activeTeam?.id) {
            return null;
        }

        return {
            ...item,
            href: `/teams/${encodeURIComponent(props.activeTeam.code)}${item.teamPath}`,
        };
    }

    if (Object.prototype.hasOwnProperty.call(item, 'projectPath')) {
        if (!props.activeProject?.id) {
            return null;
        }

        return {
            ...item,
            href: `/projects/${encodeURIComponent(props.activeProject.code)}${item.projectPath}`,
            activePrefix: item.projectActivePath ? `/projects/${encodeURIComponent(props.activeProject.code)}${item.projectActivePath}` : item.activePrefix,
        };
    }

    return item;
}

function canShow(item) {
    const itemPermissions = item.permissionScope === 'system' ? globalPermissionSet.value : permissionSet.value;
    if (item.projectAccess) {
        return props.canOpenProjects;
    }

    if (item.projectPermission) {
        return Boolean(props.activeProject?.id) && projectPermissionSet.value.has(item.projectPermission);
    }

    if (item.teamPermission) {
        return Boolean(props.activeTeam?.id) && permissionSet.value.has(item.teamPermission);
    }

    if (item.permissions) {
        return item.permissions.every((permission) => itemPermissions.has(permission));
    }

    if (!item.permission) {
        return true;
    }

    return itemPermissions.has(item.permission);
}

function isActive(item) {
    const currentPath = props.currentUrl.split('?')[0];

    if (item.activeUrls?.includes(currentPath)) {
        return true;
    }

    if (item.activePrefix && (currentPath === item.activePrefix || currentPath.startsWith(`${item.activePrefix}/`))) {
        return true;
    }

    if (item.exact || item.href === '/dashboard') {
        return currentPath === item.href;
    }

    return currentPath === item.href || currentPath.startsWith(`${item.href}/`);
}

function itemLabel(item) {
    const key = item.labelKey || item.key;

    return t(key, item.label || key);
}
</script>

<template>
    <nav class="app-menu-list" data-testid="app-menu">
        <div v-for="group in visibleGroups" :key="group.key" class="menu-group" :data-testid="group.testid || `nav-group-${group.key}`">
            <div class="menu-title">{{ t(group.labelKey || group.key, group.labelKey || group.key) }}</div>
            <div class="menu-links">
                <Link
                    v-for="item in group.items"
                    :key="item.key"
                    :href="item.href"
                    class="menu-link"
                    :class="{ active: isActive(item) }"
                    :data-testid="`nav-link-${item.key}`"
                    @click="emit('navigate')"
                >
                    <component :is="item.icon" :size="18" class="menu-icon" />
                    <span>{{ itemLabel(item) }}</span>
                </Link>
            </div>
        </div>
    </nav>
</template>
