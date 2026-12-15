<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { ArrowRight, CheckCircle2, CircleDashed, Info, ShieldCheck } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ScopeBadge from '../../Components/Scope/ScopeBadge.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    module: { type: Object, required: true },
});

const page = usePage();
const { t } = useI18nText();

const activeScope = computed(() => page.props.activeScope || {
    kind: props.module.scopeKind,
    name: '',
    roleLabel: null,
    parent: null,
});

const statusTone = computed(() => {
    if (props.module.status === 'not_enabled') {
        return 'warning';
    }

    if (props.module.status === 'available_elsewhere') {
        return 'info';
    }

    return 'neutral';
});

const statusIcon = computed(() => {
    if (props.module.status === 'available_elsewhere') {
        return CheckCircle2;
    }

    if (props.module.status === 'not_enabled') {
        return Info;
    }

    return CircleDashed;
});

const facts = computed(() => [
    {
        label: t('active_scope', 'Active scope'),
        value: activeScope.value.name || t(`scope_type_${props.module.scopeKind}`, props.module.scopeKind),
    },
    {
        label: t('scope_type', 'Scope type'),
        value: t(`scope_type_${props.module.scopeKind}`, props.module.scopeKind),
    },
    {
        label: t('module_state', 'Module state'),
        value: props.module.statusLabel,
    },
    {
        label: t('data_owner', 'Data owner'),
        value: props.module.scopeKind === 'admin'
            ? t('system_context', 'System context')
            : (activeScope.value.name || t(`scope_type_${props.module.scopeKind}`, props.module.scopeKind)),
    },
]);
</script>

<template>
    <AuthenticatedLayout :title="module.title" :subtitle="module.subtitle">
        <template #actions>
            <Link
                class="btn btn-primary btn-sm d-inline-flex align-items-center gap-2"
                :href="module.primaryAction.href"
                data-testid="workspace-module-primary-action"
            >
                {{ module.primaryAction.label }}
                <ArrowRight :size="16" />
            </Link>
        </template>

        <div class="workspace-module-state" data-testid="workspace-module-state">
            <ContentCard :title="module.title" :subtitle="module.subtitle">
                <div class="module-state-summary">
                    <div class="module-state-icon" :class="`module-state-icon-${statusTone}`">
                        <component :is="statusIcon" :size="22" />
                    </div>
                    <div class="module-state-copy">
                        <div class="module-state-heading">
                            <ScopeBadge :kind="module.scopeKind" />
                            <StatusBadge :tone="statusTone">{{ module.statusLabel }}</StatusBadge>
                        </div>
                        <p class="mb-0">{{ module.message }}</p>
                    </div>
                </div>

                <div class="module-state-facts" data-testid="workspace-module-facts">
                    <div v-for="fact in facts" :key="fact.label" class="module-state-fact">
                        <span>{{ fact.label }}</span>
                        <strong>{{ fact.value }}</strong>
                    </div>
                </div>

                <div v-if="module.secondaryActions?.length" class="module-state-actions">
                    <Link
                        v-for="action in module.secondaryActions"
                        :key="action.href"
                        class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-2"
                        :href="action.href"
                    >
                        <ShieldCheck :size="15" />
                        {{ action.label }}
                    </Link>
                </div>
            </ContentCard>
        </div>
    </AuthenticatedLayout>
</template>
