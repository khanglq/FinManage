<script setup>
import { useI18nText } from '../../i18n';

defineProps({ rows: { type: Array, required: true } });
const { t } = useI18nText();
</script>

<template>
    <section data-testid="scope-creation-review" aria-live="polite">
        <h2 class="h5">{{ t('scope_creation_review_title') }}</h2>
        <p class="text-muted">{{ t('scope_creation_review_help') }}</p>
        <dl class="row mb-0">
            <template v-for="row in rows" :key="row.label">
                <dt class="col-sm-4">{{ row.label }}</dt>
                <dd class="col-sm-8 text-break">{{ row.value || '—' }}</dd>
            </template>
        </dl>
    </section>
</template>
