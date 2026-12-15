<script setup>
import {computed} from 'vue';
import AppSelect from './AppSelect.vue';
import {useForm} from '@inertiajs/vue3';
import FormModalShell from './FormModalShell.vue';
import FormField from './FormField.vue';
import {useI18nText} from '../../i18n';

const props = defineProps({
    transaction: {type: Object, required: true},
    accounts: {type: Array, required: true},
    url: {type: String, required: true},
});
const emit = defineEmits(['close']);
const {t} = useI18nText();
const today = new Date();
const localToday = [today.getFullYear(), String(today.getMonth() + 1).padStart(2, '0'), String(today.getDate()).padStart(2, '0')].join('-');
const form = useForm({account_id: String(props.transaction.account_id ?? props.transaction.account?.id ?? ''), payment_date: localToday});

const options = computed(() => props.accounts.filter(account => account.is_active !== false).map(account => ({
    value: String(account.id),
    label: [account.name, account.currency].filter(Boolean).join(' · '),
})));

function submit() {
    form.post(props.url, {preserveScroll: true, onSuccess: () => emit('close')});
}
</script>

<template>
    <FormModalShell show :title="t('mark_paid', 'Đánh dấu đã thanh toán')" :submit-text="t('pay', 'Thanh toán')" :processing="form.processing"
        testid="schedule-payment-dialog" @close="emit('close')" @submit="submit">
        <p>{{ transaction.name }}</p>
        <FormField id="schedule-payment-account" :label="t('account', 'Tài khoản')" :error="form.errors.account_id" required>
            <AppSelect id="schedule-payment-account" v-model="form.account_id" :options="options" searchable
                :placeholder="t('select_account', 'Chọn tài khoản')" testid="schedule-payment-account" />
        </FormField>
        <FormField id="schedule-payment-date" :label="t('payment_date', 'Ngày thanh toán thực tế')" :error="form.errors.payment_date" required>
            <input id="schedule-payment-date" v-model="form.payment_date" type="date" class="form-control" :max="localToday" required data-testid="schedule-payment-date">
        </FormField>
        <p v-if="form.errors.transaction" class="text-danger" role="alert">{{ form.errors.transaction }}</p>
    </FormModalShell>
</template>
