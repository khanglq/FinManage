<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ReportTabs from '../../Components/ReportTabs.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({ accounts: Array, filters: Object, accountBasePath: { type: String, default: '' }, reportBasePath: { type: String, default: '/reports' } });
const { t } = useI18nText();
const { can, canAll } = usePermissions();
const accountTypeLabels = computed(() => ({
    cash: t('cash', 'Tiền mặt'),
    bank: t('bank', 'Ngân hàng'),
    credit: t('credit', 'Tín dụng'),
    other: t('other', 'Khác'),
}));
const accountTypeLabel = (type) => accountTypeLabels.value[type] || type || t('account', 'Tài khoản');
const period = computed(() => [props.filters.date_from || '', props.filters.date_to || '']);
const exportUrl = computed(() => {
    const params = new URLSearchParams();
    for (const key of ['date_from', 'date_to']) {
        if (props.filters[key]) params.set(key, props.filters[key]);
    }
    return `${props.reportBasePath}/export/accounts` + (params.size ? '?' + params : '');
});
const copyText = computed(() => props.accounts.map((account) => [
    account.name,
    account.opening_balance,
    account.current_balance,
    account.currency,
    account.visible_movement,
    ...period.value,
    props.filters.status,
].join('\t')).join('\n'));
</script>

<template>
    <AuthenticatedLayout :title="t('reports_accounts', 'Báo cáo tài khoản')" :subtitle="t('reports_accounts_subtitle', 'So sánh số dư đầu kỳ và số dư hiện tại theo từng tài khoản')">
        <template #actions>
            <ExportActions v-if="can('reports.export')" :csv-url="exportUrl" :copy-text="copyText" />
        </template>
        <ReportTabs :base-path="reportBasePath" />
        <form :action="`${reportBasePath}/accounts`" method="get" class="row g-2 align-items-end mb-3">
            <div class="col-auto"><label for="account-from" class="form-label">{{ t('date_from') }}</label>
                <input id="account-from" class="form-control" type="date" name="date_from" :value="filters.date_from"></div>
            <div class="col-auto"><label for="account-to" class="form-label">{{ t('date_to') }}</label>
                <input id="account-to" class="form-control" type="date" name="date_to" :value="filters.date_to"></div>
            <div class="col-auto"><button class="btn btn-primary">{{ t('apply_filters') }}</button></div>
        </form>
        <p class="small text-muted">{{ t('account_report_period') }} · {{ filters.date_from || filters.date_to ? (filters.date_from || '…') + ' – ' + (filters.date_to || '…') : t('account_report_all_time') }} · {{ t('account_report_posted_only') }}</p>
        <ContentCard :title="t('accounts', 'Tài khoản')" :subtitle="t('reports_accounts_card_subtitle', 'Đi vào chi tiết để xem lịch sử giao dịch của từng tài khoản')" flush>
            <DataTableShell :empty="accounts.length === 0">
                <thead>
                    <tr>
                        <th>{{ t('account', 'Tài khoản') }}</th>
                        <th class="text-end">{{ t('opening_balance', 'Số dư đầu kỳ') }}</th>
                        <th class="text-end">{{ t('current_balance', 'Số dư hiện tại') }}</th>
                        <th class="text-end">{{ t('report_visible_movement') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="account in accounts" :key="account.id">
                        <td>
                            <div class="fw-semibold">{{ account.name }}</div>
                            <div class="small text-muted">{{ account.account_number || accountTypeLabel(account.type) }}</div>
                        </td>
                        <td class="text-end"><span v-if="account.opening_balance == null">—</span><MoneyText v-else :amount="account.opening_balance" :currency="account.currency || 'UNKNOWN'" /></td>
                        <td class="text-end"><MoneyText v-if="account.current_balance != null" :amount="account.current_balance" :currency="account.currency || 'UNKNOWN'" /><span v-else>—</span></td>
                        <td class="text-end"><MoneyText v-if="account.visible_movement != null" :amount="account.visible_movement" :currency="account.currency || 'UNKNOWN'" /><span v-else :title="t('account_balance_currency_unavailable')">—</span></td>
                        <td class="text-end">
                            <Link v-if="accountBasePath ? canAll(['accounts.view', 'transactions.view']) : can('accounts.view')" :href="`${accountBasePath}/accounts/${account.id}`" class="btn btn-sm btn-outline-primary">{{ t('details', 'Chi tiết') }}</Link>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_accounts', 'Chưa có tài khoản')" />
                </template>
            </DataTableShell>
        </ContentCard>
    </AuthenticatedLayout>
</template>
