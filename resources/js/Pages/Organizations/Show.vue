<script setup>
import { Link } from '@inertiajs/vue3';
import {
    BarChart3,
    FolderKanban,
    GitBranch,
    Layers3,
    Plus,
} from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    organization: { type: Object, required: true },
    summary: { type: Object, required: true },
    projects: { type: Array, default: () => [] },
    shortcuts: { type: Object, required: true },
});

const { t } = useI18nText();
const { can } = usePermissions();
</script>

<template>
    <AuthenticatedLayout :title="t('organization_overview', 'Organization overview')" :subtitle="organization.name">
        <template #actions>
            <div class="d-flex flex-wrap gap-2">
                <Link v-if="organization.status === 'active' && can('projects.create')" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-2" data-testid="organization-create-project-link" :href="`/projects?create=1&organization_code=${encodeURIComponent(organization.code)}`">
                    <Plus :size="16" />
                    {{ t('add_project', 'Add project') }}
                </Link>
                <Link v-if="organization.status === 'active' && can('categories.update')" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-2" :href="shortcuts.category_mappings" data-testid="organization-mapping-link">
                    <GitBranch :size="16" />
                    {{ t('open_category_mapping', 'Open category mapping') }}
                </Link>
                <Link v-if="can('reports.rollup.view')" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-2" :href="shortcuts.roll_up_report" data-testid="organization-rollup-link">
                    <BarChart3 :size="16" />
                    {{ t('open_rollup_report', 'Open roll-up report') }}
                </Link>
            </div>
        </template>

        <div data-testid="organization-workspace">
            <div class="row g-3 mb-3">
                <div class="col-md-4">
                    <MetricCard :label="t('projects', 'Projects')" :value="summary.project_total" :money="false" tone="info" :icon="FolderKanban" />
                </div>
                <div class="col-md-4">
                    <MetricCard :label="t('active_projects', 'Active projects')" :value="summary.active_project_total" :money="false" tone="success" :icon="FolderKanban" />
                </div>
                <div class="col-md-4">
                    <MetricCard :label="t('category_mapping_total', 'Category mappings')" :value="summary.category_mapping_total" :money="false" tone="neutral" :icon="GitBranch" />
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-8">
                    <ContentCard :title="t('organization_projects', 'Organization projects')" :subtitle="t('organization_projects_subtitle', 'Projects that roll up into this organization scope')" flush>
                        <div v-if="projects.length" class="table-responsive">
                            <table class="table table-hover align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>{{ t('project', 'Project') }}</th>
                                        <th>{{ t('code', 'Code') }}</th>
                                        <th>{{ t('status', 'Status') }}</th>
                                        <th class="text-end">{{ t('actions', 'Actions') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="project in projects" :key="project.id">
                                        <td>
                                            <Link v-if="project.entry_url" :href="project.entry_url" class="fw-semibold">{{ project.name }}</Link>
                                            <span v-else class="fw-semibold">{{ project.name }}</span>
                                        </td>
                                        <td>{{ project.code || t('no_code', 'No code') }}</td>
                                        <td><StatusBadge>{{ t('status_' + project.status, project.status) }}</StatusBadge></td>
                                        <td class="text-end">
                                            <Link v-if="project.entry_url" class="btn btn-sm btn-outline-primary" :href="project.entry_url">{{ t('view_details', 'View details') }}</Link>
                                            <span v-else>—</span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <EmptyState v-else :title="t('empty_organization_projects', 'No projects in this organization yet')" />
                    </ContentCard>
                </div>

                <div class="col-xl-4">
                    <ContentCard :title="t('organization_direct_finance', 'Direct organization finance')">
                        <div class="d-flex gap-3 align-items-start">
                            <span class="scope-badge scope-badge-organization">
                                <Layers3 :size="14" />
                            </span>
                            <Link v-if="summary.direct_finance_enabled && can('transactions.view')" :href="shortcuts.transactions" data-testid="organization-direct-finance-link">{{ t('organization_open_direct_finance', 'Open direct organization transactions') }}</Link>
                            <p v-else class="mb-0 text-muted">{{ t('organization_direct_finance_no_access', 'Direct organization transactions are unavailable for your current access.') }}</p>
                        </div>
                    </ContentCard>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
