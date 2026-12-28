<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ rows: Array, filters: Object, report_path: String, hub_path: String, budgets_path: String, can_export: { type: Boolean, default: true }, budgets_label: { type: String, default: 'personal_budgets' } });
const { t } = useI18nText();
const form = useForm({ period: props.filters.period || '' });
function applyFilters() { form.get(props.report_path, { preserveState: true, preserveScroll: true }); }
const exportUrl = computed(() => `${props.report_path}/export${props.filters.period ? `?period=${encodeURIComponent(props.filters.period)}` : ''}`);
const issueKeys = { missing_snapshot: 'budget_resolve_snapshot', currency_mismatch: 'budget_resolve_mismatch', budget_currency_missing: 'budget_resolve_currency' };
</script>

<template>
    <AuthenticatedLayout :title="t('budget_report_title')">
        <p><Link :href="hub_path">{{ t('reports_all') }}</Link> · <Link :href="budgets_path">{{ t(budgets_label) }}</Link></p>
        <ContentCard :title="t('filters')" class="mb-3">
            <p class="text-muted">{{ t('budget_report_help') }}</p>
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="budget-report-period" :label="t('month')" :error="form.errors.period"><input id="budget-report-period" v-model="form.period" class="form-control" type="month"></FormField></div>
                <div class="col-md-auto d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters') }}</button><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></div>
            </form>
        </ContentCard>
        <ContentCard :title="t('budget_report_title')" flush>
            <div v-if="rows.length" class="table-responsive"><table class="table align-middle mb-0" data-testid="budget-report">
                <thead><tr><th>{{ t('month') }}</th><th>{{ t('sub_category') }}</th><th>{{ t('status') }}</th><th class="text-end">{{ t('budget_amount') }}</th><th class="text-end">{{ t('used') }}</th><th class="text-end">{{ t('remaining') }}</th><th class="text-end">{{ t('budget_over_amount') }}</th><th>{{ t('budget_report_issue') }}</th></tr></thead>
                <tbody><tr v-for="row in rows" :key="row.id"><td>{{ row.period_start.slice(0, 7) }}</td><td>{{ row.sub_category?.category?.name }} / {{ row.sub_category?.name }}</td><td>{{ t(row.is_active ? 'status_active' : 'status_inactive') }}</td>
                    <td class="text-end"><MoneyText v-if="row.currency" :amount="row.amount" :currency="row.currency" /><span v-else>{{ row.amount }} ({{ t('currency_unknown') }})</span></td>
                    <td v-for="field in ['used','remaining','over_budget']" :key="field" class="text-end"><MoneyText v-if="row.progress_available" :amount="row[field]" :currency="row.currency" /><span v-else>—</span></td>
                    <td>{{ issueKeys[row.progress_issue] ? t(issueKeys[row.progress_issue]) : '' }}</td></tr></tbody>
            </table></div><EmptyState v-else :title="t('empty_report')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
