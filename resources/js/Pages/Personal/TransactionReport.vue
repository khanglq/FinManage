<script setup>
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import FormField from '../../Components/Form/FormField.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ report_key: String, items: Array, filters: Object, accounts: Array, sub_categories: Array,
    summary_by_currency: [Object, Array], unknown_currency_count: Number,
    base_path: { type: String, default: '/personal/finance/reports/transactions' },
    hub_path: { type: String, default: '/personal/finance/reports/hub' },
    can_export: { type: Boolean, default: true }, can_view_accounts: { type: Boolean, default: true } });
const { t } = useI18nText();
const labels = { all: 'reports_hub_transactions', income: 'reports_hub_income', expense: 'reports_hub_expense',
    'upcoming-income': 'reports_hub_upcoming_income', 'upcoming-expense': 'reports_hub_upcoming_expense' };
const base = computed(() => `${props.base_path}/${props.report_key}`);
const form = useForm({ date_from: props.filters.date_from || '', date_to: props.filters.date_to || '',
    account_id: props.filters.account_id || '', sub_category_id: props.filters.sub_category_id || '',
    type: props.filters.type || '', report_currency: props.filters.report_currency || '',
    report_uncategorized: props.filters.report_uncategorized || '' });
function applyFilters() { form.get(base.value, { preserveState: true, preserveScroll: true }); }
const exportUrl = computed(() => {
    const query = new URLSearchParams(Object.entries(props.filters).filter(([, value]) => value !== null && value !== ''));
    return `${base.value}/export${query.size ? `?${query}` : ''}`;
});
</script>

<template>
    <AuthenticatedLayout :title="t(labels[report_key])">
        <p><Link :href="hub_path">{{ t('reports_all', 'Tất cả báo cáo') }}</Link></p>
        <div v-if="filters.report_currency" class="alert alert-info" role="status">
            <div>{{ t('report_drilldown_context') }}</div>
            <span v-if="filters.type">{{ t('report_drilldown_direction').replace(':type', t(filters.type)) }} · </span>
            <span>{{ t('currency') }}: {{ filters.report_currency }}</span> ·
            <Link :href="`${base_path}/all`">{{ t('report_drilldown_all') }}</Link>
        </div>
        <ContentCard :title="t('filters', 'Bộ lọc')" class="mb-3">
            <form class="row g-3 align-items-end" @submit.prevent="applyFilters">
                <div class="col-md-3"><FormField id="report-from" :label="t('date_from')" :error="form.errors.date_from"><input id="report-from" v-model="form.date_from" class="form-control" type="date"></FormField></div>
                <div class="col-md-3"><FormField id="report-to" :label="t('date_to')" :error="form.errors.date_to"><input id="report-to" v-model="form.date_to" class="form-control" type="date"></FormField></div>
                <div v-if="can_view_accounts" class="col-md-3"><FormField id="report-account" :label="t('account')" :error="form.errors.account_id"><select id="report-account" v-model="form.account_id" class="form-select"><option value="">{{ t('all') }}</option><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select></FormField></div>
                <div class="col-md-3"><FormField id="report-category" :label="t('sub_category')" :error="form.errors.sub_category_id"><select id="report-category" v-model="form.sub_category_id" class="form-select"><option value="">{{ t('all') }}</option><option v-for="c in sub_categories" :key="c.id" :value="c.id">{{ c.display_name || `${c.category?.name || ''} / ${c.name}` }}</option></select></FormField></div>
                <div class="col-12 d-flex gap-2"><button type="submit" class="btn btn-primary">{{ t('apply_filters') }}</button><a v-if="can_export" :href="exportUrl" class="btn btn-outline-primary">{{ t('export_csv') }}</a></div>
            </form>
        </ContentCard>
        <p v-if="unknown_currency_count" class="alert alert-warning">{{ t('rollup_unknown_currency') }} ({{ unknown_currency_count }})</p>
        <div v-for="(totals, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3">
            <div v-if="['all', 'income'].includes(report_key)" class="col-md"><MetricCard :label="t('total_income')" :value="totals.income_total" :currency="currency" /></div>
            <div v-if="['all', 'expense'].includes(report_key)" class="col-md"><MetricCard :label="t('total_expense')" :value="totals.expense_total" :currency="currency" /></div>
            <div v-if="['all', 'upcoming-income'].includes(report_key)" class="col-md"><MetricCard :label="t('upcoming_income')" :value="totals.upcoming_income_total" :currency="currency" /></div>
            <div v-if="['all', 'upcoming-expense'].includes(report_key)" class="col-md"><MetricCard :label="t('upcoming_expense')" :value="totals.upcoming_expense_total" :currency="currency" /></div>
        </div>
        <ContentCard :title="t(labels[report_key])" flush>
            <div v-if="items.length" class="table-responsive"><table class="table align-middle mb-0" data-testid="personal-transaction-report">
                <thead><tr><th>{{ t('date') }}</th><th>{{ t('name') }}</th><th>{{ t('type') }}</th><th v-if="can_view_accounts">{{ t('account') }}</th><th>{{ t('sub_category') }}</th><th class="text-end">{{ t('amount') }}</th></tr></thead>
                <tbody><tr v-for="item in items" :key="item.id"><td>{{ item.date }}</td><td>{{ item.name }}</td><td>{{ t(item.type) }}</td><td v-if="can_view_accounts">{{ item.account }}</td><td>{{ item.category }} / {{ item.sub_category }}</td><td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency" /></td></tr></tbody>
            </table></div><EmptyState v-else :title="t('empty_report')" />
        </ContentCard>
    </AuthenticatedLayout>
</template>
