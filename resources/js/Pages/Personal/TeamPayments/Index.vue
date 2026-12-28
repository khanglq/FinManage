<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday } from '../../../composables/scopeDate.js';
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import MoneyText from '../../../Components/MoneyText.vue';
import { useI18nText } from '../../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    obligations: { type: Array, default: () => [] },
    personal_accounts: { type: Array, default: () => [] },
    personal_expense_sub_categories: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const paying = ref(null);
const form = useForm({ idempotency_key: '', amount: '', personal_account_id: '', personal_sub_category_id: '', paid_at: '', date_resolutions: {}, note: '', exchange_rate: '', scope_settings_version: null, linked_settings_version: null });
const accountOptions = computed(() => props.personal_accounts.map(item => ({ value: String(item.id), label: `${item.name} (${item.currency})` })));
const categoryOptions = computed(() => props.personal_expense_sub_categories.map(item => ({ value: String(item.id), label: `${item.category?.name || ''} / ${item.name}` })));
function openPayment(obligation) {
    form.reset();
    form.clearErrors();
    form.idempotency_key = crypto.randomUUID();
    form.amount = obligation.amount_available;
    form.paid_at = scopeBusinessToday(scopePage.props.activeScope);
    form.scope_settings_version = scopePage.props.activeScope?.settingsVersion;
    form.linked_settings_version = obligation.team?.settings_version;
    paying.value = obligation;
}
function submit() {
    form.post(`/personal/finance/team-payments/${paying.value.id}/payments`, {
        preserveScroll: true,
        onSuccess: () => { paying.value = null; },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('personal_team_obligations', 'Nghĩa vụ Team của tôi')">
        <ContentCard :title="t('personal_team_obligations', 'Nghĩa vụ Team của tôi')" flush>
            <div v-if="obligations.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="personal-team-obligations">
                    <thead><tr><th>{{ t('team', 'Đội nhóm') }}</th><th>{{ t('period', 'Kỳ') }}</th><th>{{ t('amount_due', 'Phải trả') }}</th><th>{{ t('personal_team_adjustment', 'Điều chỉnh') }}</th><th>{{ t('amount_paid', 'Đã xác nhận') }}</th><th>{{ t('personal_team_pending', 'Đang chờ') }}</th><th>{{ t('personal_team_available', 'Có thể gửi') }}</th><th>{{ t('actions', 'Thao tác') }}</th></tr></thead>
                    <tbody><tr v-for="obligation in obligations" :key="obligation.id">
                        <td>{{ obligation.team?.name }}</td><td>{{ obligation.period_start }} - {{ obligation.period_end }}</td>
                        <td><MoneyText :amount="obligation.amount_due" :currency="obligation.currency" /></td>
                        <td><MoneyText :amount="obligation.amount_adjustment" :currency="obligation.currency" /></td>
                        <td><MoneyText :amount="obligation.amount_paid" :currency="obligation.currency" /></td>
                        <td><MoneyText :amount="obligation.amount_pending" :currency="obligation.currency" /></td>
                        <td><MoneyText :amount="obligation.amount_available" :currency="obligation.currency" />
                            <div v-if="obligation.personal_amount_available !== null && obligation.personal_currency !== obligation.currency" class="small text-muted">{{ t('settlement_personal_remaining') }}: <MoneyText :amount="obligation.personal_amount_available" :currency="obligation.personal_currency" /></div>
                        </td>
                        <td><button class="btn btn-sm btn-primary" type="button" :disabled="obligation.amount_available.startsWith('-') || /^0+(\.0+)?$/.test(obligation.amount_available)" :data-testid="`personal-team-pay-${obligation.id}`" @click="openPayment(obligation)">{{ t('submit_payment', 'Gửi thanh toán') }}</button></td>
                    </tr></tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('personal_team_obligations_empty', 'Bạn chưa có nghĩa vụ Team')" />
        </ContentCard>
        <FormModalShell :show="Boolean(paying)" :title="t('pay_settlement', 'Thanh toán khoản quyết toán')" :guard-form="form" :processing="form.processing" :submit-text="t('submit_payment', 'Gửi thanh toán')" testid="personal-team-payment-modal" @close="paying = null" @submit="submit">
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <div v-if="form.errors.team_id || form.errors.team" class="alert alert-warning" role="alert">{{ form.errors.team_id || form.errors.team }}</div>
            <div v-if="form.errors.team_account_id || form.errors.team_sub_category_id" class="alert alert-warning" role="alert">{{ form.errors.team_account_id || form.errors.team_sub_category_id }}</div>
            <div v-if="form.errors.settlement" class="alert alert-warning" role="alert">{{ form.errors.settlement }}</div>
            <FormField id="personal-team-amount" :label="`${t('amount', 'Số tiền')} (${paying?.currency || ''})`" :error="form.errors.amount" required><input id="personal-team-amount" v-model="form.amount" type="number" step="0.001" class="form-control"></FormField>
            <FormField v-if="paying?.requires_manual_rate" id="personal-team-exchange-rate" :label="t('settlement_exchange_rate')" :error="form.errors.exchange_rate || form.errors.rate" required>
                <p class="small text-muted">{{ t('settlement_exchange_rate_help') }} (1 {{ paying.personal_currency }} = ? {{ paying.currency }})</p>
                <input id="personal-team-exchange-rate" v-model="form.exchange_rate" type="text" inputmode="decimal" class="form-control" data-testid="personal-team-exchange-rate">
            </FormField>
            <FormField id="personal-team-account" :label="t('personal_payment_account', 'Tài khoản cá nhân thanh toán')" :error="form.errors.personal_account_id" required><AppSelect id="personal-team-account" v-model="form.personal_account_id" :options="accountOptions" searchable testid="personal-team-account-select" /></FormField>
            <FormField id="personal-team-category" :label="t('personal_expense_category', 'Phân loại chi cá nhân')" :error="form.errors.personal_sub_category_id" required><AppSelect id="personal-team-category" v-model="form.personal_sub_category_id" :options="categoryOptions" searchable testid="personal-team-category-select" /></FormField>
            <FormField id="personal-team-paid-at" :label="t('date', 'Ngày')" :error="form.errors.paid_at" required><input id="personal-team-paid-at" v-model="form.paid_at" type="date" class="form-control"></FormField>
        </FormModalShell>
    </AuthenticatedLayout>
</template>
