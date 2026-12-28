<script setup>
import { computed } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';
const props = defineProps({ rows: Array, filters: Object, report_path: String, hub_path: String, settlements_path: String, can_export: Boolean, unavailable: Boolean, as_of: String, timezone: String });
const { t } = useI18nText();
const page = usePage();
const form = useForm({ date_from: props.filters.date_from || '', date_to: props.filters.date_to || '' });
function applyFilters() { form.get(props.report_path, { preserveState: true, preserveScroll: true }); }
const exportUrl = computed(() => `${props.report_path}/export?${new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value))}`);
const statuses = { open: 'settlement_report_open', pending_confirmation: 'team_contribution_status_pending', partial: 'settlement_report_partial', paid: 'settlement_report_paid', overdue: 'settlement_report_overdue' };
const asOfText = computed(() => {
    try { return `${new Date(props.as_of).toLocaleString(page.props.app?.language === 'en' ? 'en-US' : 'vi-VN', { timeZone: props.timezone || 'UTC' })} (${props.timezone || 'UTC'})`; }
    catch { return props.as_of; }
});
</script>

<template>
    <AuthenticatedLayout :title="t('settlement_report_title')">
        <p><Link :href="hub_path">{{ t('reports_all') }}</Link> · <Link :href="settlements_path">{{ t('team_settlements') }}</Link></p>
        <ContentCard :title="t('filters')" class="mb-3">
            <p class="text-muted">{{ t('settlement_report_help') }}</p>
            <p class="text-muted">{{ t('report_as_of') }}: {{ asOfText }}</p>
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="settlement-from" :label="t('date_from')" :error="form.errors.date_from"><input id="settlement-from" v-model="form.date_from" type="date" class="form-control"></FormField></div>
                <div class="col-md-3"><FormField id="settlement-to" :label="t('date_to')" :error="form.errors.date_to"><input id="settlement-to" v-model="form.date_to" type="date" class="form-control"></FormField></div>
                <div class="col-md-auto d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters') }}</button><a v-if="can_export && !unavailable" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></div>
            </form>
        </ContentCard>
        <ContentCard :title="t('settlement_report_title')" flush>
            <div v-if="unavailable" class="alert alert-warning m-3">{{ t('team_report_debt_currency_unavailable') }}</div>
            <div v-else-if="rows.length" class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>{{ t('member') }}</th><th>{{ t('date_from') }}</th><th>{{ t('date_to') }}</th><th>{{ t('status') }}</th><th>{{ t('team_settlement_due') }}</th><th>{{ t('team_settlement_paid') }}</th><th>{{ t('team_settlement_remaining') }}</th></tr></thead>
                <tbody><tr v-for="row in rows" :key="row.id"><td>{{ row.member || '—' }}</td><td>{{ row.period_start }}</td><td>{{ row.period_end }}</td><td>{{ statuses[row.status] ? t(statuses[row.status]) : row.status }}</td><td v-for="field in ['due','paid','remaining']" :key="field"><MoneyText :amount="row[field]" :currency="row.currency" /></td></tr></tbody></table></div>
            <EmptyState v-else :title="t('empty_report')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
