<script setup>
import TransactionsIndex from '../Transactions/Index.vue';

defineProps({
    title_key: String,
    report_key: String,
    items: Object,
    summary: Object,
    unknown_currency_count: { type: Number, default: 0 },
    summary_by_currency: Object,
    filters: Object,
    accounts: Array,
    sub_categories: Array,
    reportBasePath: { type: String, default: '/reports' },
    transactionBasePath: { type: String, default: '/transactions' },
});
</script>

<template>
    <TransactionsIndex
        :title-key="title_key"
        :report-key="report_key"
        :items="items"
        :summary="summary"
        :summary_by_currency="summary_by_currency"
        :unknown_currency_count="unknown_currency_count"
        :filters="filters"
        :accounts="accounts"
        :sub-categories="sub_categories"
        :report-base-path="reportBasePath"
        :transaction-base-path="transactionBasePath"
        :type-options="filters.type ? [filters.type] : ['income', 'expense', 'upcoming_income', 'upcoming_expense']"
        :allow-create="false"
        show-report-tabs
    />
</template>
