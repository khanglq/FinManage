<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import ScopeBadge from '../Scope/ScopeBadge.vue';
import { useI18nText } from '../../i18n';
import { scopeRoleLabel } from '../../i18n/scopeRoleLabel';

defineProps({
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    breadcrumbs: { type: Array, default: () => [] },
});

const page = usePage();
const { t } = useI18nText();
const activeScope = computed(() => page.props.activeScope || { kind: 'none', name: '', parent: null, roleLabel: null });
const showScopeContext = computed(() => activeScope.value.kind && activeScope.value.kind !== 'none');
const scopeMeta = computed(() => {
    const items = [];

    if (activeScope.value.parent?.name) {
        items.push({ key: 'parent', label: t('parent_scope', 'Parent'), value: activeScope.value.parent.name });
    }

    if (activeScope.value.kind !== 'personal' && activeScope.value.roleLabel) {
        items.push({ key: 'role', label: t('role', 'Role'), value: scopeRoleLabel(activeScope.value.roleLabel, t) });
    }

    if (activeScope.value.kind === 'admin') {
        items.push({ key: 'system', label: t('context', 'Context'), value: t('system_context', 'System context') });
    }

    return items;
});
</script>

<template>
    <div class="page-title-box" data-testid="page-header">
        <div>
            <nav v-if="breadcrumbs.length" :aria-label="t('breadcrumb_navigation', 'Breadcrumb')" class="mb-1">
                <ol class="breadcrumb mb-0">
                    <li
                        v-for="breadcrumb in breadcrumbs"
                        :key="breadcrumb.label"
                        class="breadcrumb-item"
                        :class="{ active: !breadcrumb.href }"
                    >
                        <Link v-if="breadcrumb.href" :href="breadcrumb.href">{{ breadcrumb.label }}</Link>
                        <span v-else>{{ breadcrumb.label }}</span>
                    </li>
                </ol>
            </nav>
            <div v-if="showScopeContext" class="page-scope-context" data-testid="page-scope-context">
                <ScopeBadge :kind="activeScope.kind" />
                <span class="page-scope-name">{{ activeScope.name }}</span>
                <span v-for="item in scopeMeta" :key="item.key" class="page-scope-meta">
                    <span>{{ item.label }}:</span>
                    <strong>{{ item.value }}</strong>
                </span>
            </div>
            <h1 class="page-title mb-0">{{ title }}</h1>
            <p v-if="subtitle" class="page-subtitle mb-0">{{ subtitle }}</p>
        </div>
        <div v-if="$slots.actions" class="page-actions">
            <slot name="actions" />
        </div>
    </div>
</template>
