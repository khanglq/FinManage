<script setup>
import {computed} from 'vue';
import AppSelect from './AppSelect.vue';
import {useForm, usePage} from '@inertiajs/vue3';
import {scopeBusinessToday} from '../../composables/scopeDate';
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
const scope = usePage().props.activeScope;
const localToday = scopeBusinessToday(scope);
const form = useForm({account_id: String(props.transaction.account_id ?? props.transaction.account?.id ?? ''), payment_date: localToday, date_resolutions: {},
    scope_settings_version: ['personal', 'project', 'organization', 'team'].includes(scope?.kind) ? Number(scope.settingsVersion ?? 0) : null});
const dateResolutionEndpoint = computed(() => {
    if (scope?.kind === 'personal') return '/personal/finance/date-resolution';
    if (scope?.kind === 'project' && scope.code) return `/projects/${encodeURIComponent(scope.code)}/date-resolution`;
    if (scope?.kind === 'organization' && scope.code) return `/organizations/${encodeURIComponent(scope.code)}/date-resolution`;
    if (scope?.kind === 'team' && scope.code) return `/teams/${encodeURIComponent(scope.code)}/date-resolution`;
    return '';
});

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
        <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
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
