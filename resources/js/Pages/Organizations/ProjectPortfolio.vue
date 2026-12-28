<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({ organization: { type: Object, required: true }, projects: { type: Array, default: () => [] }, can_view_owners: Boolean });
const { t } = useI18nText();
const { can } = usePermissions();
const search = ref('');
const status = ref('');
const owner = ref('');
const statusOptions = computed(() => [{ value: '', label: t('portfolio_all_statuses') }, ...['active', 'paused', 'completed', 'archived'].map(value => ({ value, label: t(`status_${value}`) }))]);
const ownerOptions = computed(() => [{ value: '', label: t('portfolio_all_owners') }, ...Array.from(new Map(props.projects.filter(item => item.owner).map(item => [item.owner.id, item.owner])).values()).map(item => ({ value: String(item.id), label: item.name }))]);
const filtered = computed(() => {
    const needle = search.value.trim().toLocaleLowerCase();
    return props.projects.filter(item => (!status.value || item.status === status.value)
        && (!owner.value || String(item.owner?.id) === owner.value)
        && (!needle || `${item.name} ${item.code}`.toLocaleLowerCase().includes(needle)));
});
const base = computed(() => `/organizations/${encodeURIComponent(props.organization.code)}`);
</script>

<template>
    <AuthenticatedLayout :title="t('organization_projects')" :subtitle="organization.name">
        <template #actions>
            <div class="d-flex flex-wrap gap-2">
                <Link v-if="organization.status === 'active' && can('projects.create')" class="btn btn-primary" :href="`/projects?create=1&organization_code=${encodeURIComponent(organization.code)}`">{{ t('add_project') }}</Link>
                <Link v-if="can('reports.rollup.view')" class="btn btn-outline-primary" :href="`${base}/roll-up-report`">{{ t('open_rollup_report') }}</Link>
            </div>
        </template>
        <div class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :label="t('projects')" :value="projects.length" :money="false" tone="info" /></div>
            <div class="col-md-4"><MetricCard :label="t('active_projects')" :value="projects.filter(item => item.status === 'active').length" :money="false" tone="success" /></div>
            <div class="col-md-4"><MetricCard :label="t('portfolio_matches')" :value="filtered.length" :money="false" tone="neutral" /></div>
        </div>
        <ContentCard :title="t('organization_projects')" :subtitle="t('portfolio_help')">
            <p class="text-muted" data-testid="portfolio-scope-notice">{{ t('rollup_authorized_scope_notice') }}</p>
            <div class="row g-3 mb-3">
                <div class="col-md-4"><label class="form-label" for="portfolio-search">{{ t('search') }}</label><input id="portfolio-search" v-model="search" class="form-control" data-testid="portfolio-search"></div>
                <div class="col-md-4"><label class="form-label" for="portfolio-status">{{ t('status') }}</label><AppSelect id="portfolio-status" v-model="status" :options="statusOptions" testid="portfolio-status" /></div>
                <div v-if="can_view_owners" class="col-md-4"><label class="form-label" for="portfolio-owner">{{ t('portfolio_owner') }}</label><AppSelect id="portfolio-owner" v-model="owner" :options="ownerOptions" testid="portfolio-owner" /></div>
            </div>
            <div v-if="filtered.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="portfolio-table">
                    <thead><tr><th>{{ t('project') }}</th><th>{{ t('code') }}</th><th>{{ t('status') }}</th><th v-if="can_view_owners">{{ t('portfolio_owner') }}</th><th class="text-end">{{ t('income') }}</th><th class="text-end">{{ t('expense') }}</th><th class="text-end">{{ t('net_total') }}</th><th>{{ t('portfolio_mapping_coverage') }}</th><th class="text-end">{{ t('actions') }}</th></tr></thead>
                    <tbody><tr v-for="project in filtered" :key="project.id">
                        <td><Link v-if="project.entry_url" :href="project.entry_url">{{ project.name }}</Link><span v-else>{{ project.name }}</span></td>
                        <td>{{ project.code }}</td><td><StatusBadge>{{ t(`status_${project.status}`) }}</StatusBadge></td>
                        <td v-if="can_view_owners">{{ project.owner?.name || '—' }}</td>
                        <td class="text-end"><MoneyText v-if="project.finance" :amount="project.finance.income" :currency="project.finance.currency" /><span v-else>—</span></td>
                        <td class="text-end"><MoneyText v-if="project.finance" :amount="project.finance.expense" :currency="project.finance.currency" /><span v-else>—</span></td>
                        <td class="text-end"><MoneyText v-if="project.finance" :amount="project.finance.net" :currency="project.finance.currency" signed /><span v-else>—</span></td>
                        <td><span v-if="project.coverage?.total" :title="`${t('portfolio_coverage_date')}: ${project.coverage.as_of}`">{{ project.coverage.mapped }} / {{ project.coverage.total }}</span><span v-else>—</span></td>
                        <td class="text-end"><Link v-if="project.entry_url" class="btn btn-sm btn-outline-primary" :href="project.entry_url">{{ t('view_details') }}</Link><span v-else>—</span></td>
                    </tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="projects.length ? t('portfolio_no_matches') : t('empty_organization_projects')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
