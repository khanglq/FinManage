<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import { useI18nText } from '../../i18n';

defineProps({ project: { type: Object, required: true }, rows: { type: Array, default: () => [] }, mapped_count: { type: Number, default: 0 }, as_of: { type: String, required: true } });
const { t } = useI18nText();
</script>

<template>
    <AuthenticatedLayout :title="t('project_mapping_status')" :subtitle="project.name">
        <ContentCard :title="t('project_mapping_status')">
            <p>{{ t('project_mapping_as_of') }}: {{ as_of }} · {{ t('project_mapping_current_count') }}: {{ mapped_count }} / {{ rows.length }}</p>
            <p class="text-muted">{{ t('project_mapping_scope_help') }}</p>
            <p v-if="rows.length === 0" data-testid="project-mapping-empty">{{ t('project_mapping_empty') }}</p>
            <div v-else class="table-responsive">
                <table class="table align-middle" data-testid="project-mapping-table">
                    <thead><tr><th>{{ t('category') }}</th><th>{{ t('sub_category') }}</th><th>{{ t('status') }}</th></tr></thead>
                    <tbody><tr v-for="row in rows" :key="row.id"><td>{{ row.category }}</td><td>{{ row.name }}</td><td>{{ row.mapped ? t('project_mapping_mapped') : t('project_mapping_unmapped') }}</td></tr></tbody>
                </table>
            </div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
