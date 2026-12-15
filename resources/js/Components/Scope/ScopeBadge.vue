<script setup>
import { computed } from 'vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    kind: { type: String, default: 'none' },
});
const { t } = useI18nText();

const badge = computed(() => {
    const map = {
        personal: { labelKey: 'scope_type_personal', tone: 'personal' },
        organization: { labelKey: 'scope_type_organization', tone: 'organization' },
        project: { labelKey: 'scope_type_project', tone: 'project' },
        team: { labelKey: 'scope_type_team', tone: 'team' },
        admin: { labelKey: 'scope_type_admin', tone: 'admin' },
    };

    return map[props.kind] || { labelKey: 'scope_type_generic', tone: 'neutral' };
});
</script>

<template>
    <span class="scope-badge" :class="`scope-badge-${badge.tone}`" data-testid="scope-badge">
        {{ t(badge.labelKey) }}
    </span>
</template>
