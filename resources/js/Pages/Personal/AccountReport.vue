<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ rows: Array, filters: Object, report_path: String, hub_path: String, can_export: { type: Boolean, default: true }, restricted_scope: { type: Boolean, default: false } });
const { t } = useI18nText();
const form = useForm({ date_from: props.filters.date_from || '', date_to: props.filters.date_to || '' });
function applyFilters() { form.get(props.report_path, { preserveState: true, preserveScroll: true }); }
const exportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    return `${props.report_path}/export${query.size ? `?${query}` : ''}`;
});
</script>

<template>
    <AuthenticatedLayout :title="t('reports_hub_accounts')">
        <p><Link :href="hub_path">{{ t('reports_all') }}</Link></p>
        <ContentCard :title="t('filters')" class="mb-3">
            <p class="text-muted">{{ t('account_report_period_help') }}</p>
            <p v-if="restricted_scope" class="text-muted">{{ t('account_report_scope_help') }}</p>
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="account-report-from" :label="t('date_from')" :error="form.errors.date_from"><input id="account-report-from" v-model="form.date_from" class="form-control" type="date"></FormField></div>
                <div class="col-md-3"><FormField id="account-report-to" :label="t('date_to')" :error="form.errors.date_to"><input id="account-report-to" v-model="form.date_to" class="form-control" type="date"></FormField></div>
                <div class="col-md-auto d-flex gap-2"><button class="btn btn-primary" type="submit">{{ t('apply_filters') }}</button><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></div>
            </form>
        </ContentCard>
        <ContentCard :title="t('reports_hub_accounts')" flush>
            <div v-if="rows.length" class="table-responsive"><table class="table align-middle mb-0" data-testid="account-report">
                <thead><tr><th>{{ t('account') }}</th><th>{{ t('currency') }}</th><th class="text-end">{{ t('income') }}</th><th class="text-end">{{ t('expense') }}</th><th class="text-end">{{ t('net_total') }}</th><th class="text-end">{{ t('upcoming_income') }}</th><th class="text-end">{{ t('upcoming_expense') }}</th><th class="text-end">{{ t('transactions') }}</th></tr></thead>
                <tbody><tr v-for="row in rows" :key="`${row.id}-${row.currency}`"><td>{{ row.name }} <span v-if="row.archived" class="text-muted">({{ t('status_archived') }})</span></td><td>{{ row.currency === 'UNKNOWN' ? t('currency_unknown') : row.currency }}</td>
                    <td v-for="field in ['income_total','expense_total','net_total','upcoming_income_total','upcoming_expense_total']" :key="field" class="text-end"><MoneyText v-if="row[field] !== null" :amount="row[field]" :currency="row.currency" /><span v-else>—</span></td>
                    <td class="text-end">{{ row.transaction_count }}</td></tr></tbody>
            </table></div><EmptyState v-else :title="t('empty_report')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
