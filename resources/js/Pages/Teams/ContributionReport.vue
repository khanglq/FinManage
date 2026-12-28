<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ rows: Array, filters: Object, report_path: String, hub_path: String, can_export: Boolean });
const { t } = useI18nText();
const form = useForm({ contribution_date_from: props.filters.contribution_date_from || '', contribution_date_to: props.filters.contribution_date_to || '', contribution_status: props.filters.contribution_status || '' });
function applyFilters() { form.get(props.report_path, { preserveState: true, preserveScroll: true }); }
const exportUrl = computed(() => `${props.report_path}/detail/export?${new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value))}`);
const amountFields = ['total_amount', 'pending_amount', 'confirmed_amount', 'rejected_amount'];
</script>

<template>
    <AuthenticatedLayout :title="t('contribution_report_title')">
        <p><Link :href="hub_path">{{ t('reports_all') }}</Link></p>
        <ContentCard :title="t('filters')" class="mb-3">
            <p class="text-muted">{{ t('contribution_report_help') }}</p>
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="contribution-from" :label="t('date_from')" :error="form.errors.contribution_date_from"><input id="contribution-from" v-model="form.contribution_date_from" type="date" class="form-control"></FormField></div>
                <div class="col-md-3"><FormField id="contribution-to" :label="t('date_to')" :error="form.errors.contribution_date_to"><input id="contribution-to" v-model="form.contribution_date_to" type="date" class="form-control"></FormField></div>
                <div class="col-md-3"><FormField id="contribution-status" :label="t('status')"><select id="contribution-status" v-model="form.contribution_status" class="form-select"><option value="">{{ t('all') }}</option><option value="pending_confirmation">{{ t('team_contribution_status_pending') }}</option><option value="confirmed">{{ t('team_contribution_status_confirmed') }}</option><option value="rejected">{{ t('team_contribution_status_rejected') }}</option></select></FormField></div>
                <div class="col-md-auto d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters') }}</button><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></div>
            </form>
        </ContentCard>
        <ContentCard :title="t('contribution_report_title')" flush>
            <div v-if="rows.length" class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>{{ t('member') }}</th><th>{{ t('month') }}</th><th>{{ t('currency') }}</th><th>{{ t('total') }}</th><th>{{ t('team_contribution_status_pending') }}</th><th>{{ t('team_contribution_status_confirmed') }}</th><th>{{ t('team_contribution_status_rejected') }}</th><th>{{ t('team_contribution_count') }}</th></tr></thead>
                <tbody><tr v-for="(row, index) in rows" :key="index"><td>{{ row.contributor || '—' }}</td><td>{{ row.month }}</td><td>{{ row.currency }}</td><td v-for="field in amountFields" :key="field"><MoneyText v-if="row[field] !== null" :amount="row[field]" :currency="row.currency" /><span v-else>—</span></td><td>{{ row.total_count }}</td></tr></tbody></table></div>
            <EmptyState v-else :title="t('empty_report')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
