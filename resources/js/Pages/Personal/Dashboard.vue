<script setup>
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import FinanceCalendar from '../../Components/Calendar/FinanceCalendar.vue';
import ScheduledPaymentDialog from '../../Components/Form/ScheduledPaymentDialog.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    summary: Object,
    summary_by_currency: { type: Object, default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    unknown_account_currency_count: { type: Number, default: 0 },
    recent_transactions: { type: Array, default: () => [] },
    calendar_events: { type: Array, default: () => [] },
    calendar_payment_accounts: { type: Array, default: () => [] },
    calendar_only: { type: Boolean, default: false },
});
const { t } = useI18nText();
const selectedEvent = ref(null);
const payment = ref(null);
const typeLabels = computed(() => ({
    income: t('income', 'Thu'), expense: t('expense', 'Chi'),
    upcoming_income: t('upcoming_income', 'Thu dự kiến'), upcoming_expense: t('upcoming_expense', 'Chi dự kiến'),
}));
</script>

<template>
    <AuthenticatedLayout :title="calendar_only ? t('personal_calendar_upcoming') : t('personal_finance', 'Tài chính cá nhân')" :subtitle="calendar_only ? t('personal_calendar_upcoming_subtitle') : t('personal_finance_subtitle', 'Theo dõi thu chi riêng của bạn')">
        <template v-if="!calendar_only">
        <div v-if="unknown_currency_count || unknown_account_currency_count" class="alert alert-warning" role="status" data-testid="personal-dashboard-unknown-currency">
            {{ t('personal_dashboard_currency_incomplete', 'Một số tài khoản hoặc giao dịch chưa xác định tiền tệ. Các khoản này không được cộng và số dư tạm ẩn.') }}
        </div>
        <div v-for="(amounts, currency) in summary_by_currency" :key="currency" class="row g-3 mb-3" data-testid="personal-dashboard-kpis" :data-currency="currency">
            <div class="col-md-3">
                <MetricCard :label="t('opening_balance', 'Số dư đầu kỳ')" :value="amounts.opening_balance" :currency="currency" tone="info" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('total_income', 'Tổng thu')" :value="amounts.income_total" :currency="currency" tone="success" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('total_expense', 'Tổng chi')" :value="amounts.expense_total" :currency="currency" tone="danger" />
            </div>
            <div class="col-md-3">
                <MetricCard :label="t('balance', 'Số dư')" :value="amounts.balance ?? '—'" :money="amounts.balance !== null" :currency="currency" tone="primary" />
            </div>
        </div>

        <div class="row g-3">
            <div class="col-lg-4">
                <ContentCard :title="t('personal_tools', 'Công cụ cá nhân')">
                    <div class="d-grid gap-2">
                        <Link class="btn btn-primary" href="/personal/finance/transactions">{{ t('transactions', 'Giao dịch') }}</Link>
                        <Link class="btn btn-outline-primary" href="/personal/finance/accounts">{{ t('accounts', 'Tài khoản') }}</Link>
                        <Link class="btn btn-outline-primary" href="/personal/finance/categories">{{ t('categories', 'Hạng mục') }}</Link>
                        <Link class="btn btn-outline-primary" href="/personal/finance/budgets">{{ t('budgets', 'Ngân sách') }}</Link>
                        <Link class="btn btn-outline-primary" href="/personal/finance/goals">{{ t('goals', 'Mục tiêu') }}</Link>
                    </div>
                </ContentCard>
            </div>
            <div class="col-lg-8">
                <ContentCard :title="t('recent_transactions', 'Giao dịch gần đây')" flush data-testid="personal-dashboard-recent">
                    <div v-if="recent_transactions.length" class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th>{{ t('date', 'Ngày') }}</th>
                                    <th>{{ t('name', 'Tên') }}</th>
                                    <th>{{ t('category', 'Hạng mục') }}</th>
                                    <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in recent_transactions" :key="item.id">
                                    <td>{{ String((item.type?.startsWith('upcoming_') ? item.due_date : item.transaction_date) || '').slice(0, 10) || '—' }}</td>
                                    <td>{{ item.name }}</td>
                                    <td>{{ item.sub_category?.category?.name }} / {{ item.sub_category?.name }}</td>
                                    <td class="text-end"><MoneyText :amount="item.amount" :currency="item.currency_snapshot || 'UNKNOWN'" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <EmptyState v-else :title="t('empty_personal_transactions', 'Chưa có giao dịch cá nhân')" />
                </ContentCard>
            </div>
        </div>
        </template>
        <div v-if="calendar_only" class="d-flex flex-wrap justify-content-end gap-2 mb-3">
            <Link class="btn btn-outline-primary" href="/personal/finance/transactions">{{ t('open_personal_transactions') }}</Link>
            <Link class="btn btn-outline-primary" href="/personal/finance/transactions?create=upcoming_income" data-testid="personal-calendar-create-income">{{ t('add_upcoming_income') }}</Link>
            <Link class="btn btn-primary" href="/personal/finance/transactions?create=upcoming_expense" data-testid="personal-calendar-create-expense">{{ t('add_upcoming_expense') }}</Link>
        </div>
        <div class="row g-3 mt-1" data-testid="personal-dashboard-calendar-row">
            <div class="col-12">
                <ContentCard :title="t('month_calendar', 'Lịch tháng')" data-testid="personal-dashboard-calendar">
                    <FinanceCalendar :events="calendar_events" compact @event-click="selectedEvent = $event" />
                    <div v-if="selectedEvent" class="border rounded p-3 mt-3" data-testid="personal-calendar-detail" aria-live="polite">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <strong>{{ selectedEvent.title }}</strong>
                            <StatusBadge tone="info">{{ typeLabels[selectedEvent.type] || selectedEvent.type }}</StatusBadge>
                        </div>
                        <div class="text-muted small mt-1">{{ selectedEvent.start }}</div>
                        <div class="mt-2"><MoneyText :amount="selectedEvent.amount" :currency="selectedEvent.currency" /></div>
                        <div class="small mt-2">{{ t('account', 'Tài khoản') }}: {{ selectedEvent.account || '—' }}</div>
                        <div class="small">{{ t('category', 'Hạng mục') }}: {{ selectedEvent.category || '—' }} / {{ selectedEvent.sub_category || '—' }}</div>
                        <button v-if="['upcoming', 'pending'].includes(selectedEvent.status) && selectedEvent.type?.startsWith('upcoming_')" class="btn btn-outline-primary btn-sm mt-3" type="button" data-testid="personal-calendar-pay" @click="payment = selectedEvent">
                            {{ t('mark_paid', 'Đánh dấu đã thanh toán') }}
                        </button>
                    </div>
                </ContentCard>
            </div>
        </div>
        <ScheduledPaymentDialog v-if="payment" :transaction="payment" :accounts="calendar_payment_accounts" :url="`/personal/finance/transactions/${payment.id}/pay`" @close="payment = null; selectedEvent = null" />
    </AuthenticatedLayout>
</template>
