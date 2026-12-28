<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ scope: { type: Object, required: true }, currency_options: { type: Object, default: null } });
const { t } = useI18nText();
const destination = ref('');
const rate = ref('');
const preview = ref(null);
const error = ref('');
const busy = ref(false);
const result = ref(null);
const runKey = ref(null);
const endpoint = `/scope-settings/${props.scope.id}/currency`;
const choices = computed(() => (props.currency_options?.enabled || []).filter(code => code !== props.scope.currency_code));
const canConfirm = computed(() => preview.value && preview.value.exceptions.length === 0 && !busy.value);
const countKeys = ['accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history'];
const knownExceptions = new Set(['conversion_not_ready', 'linked_financial_operations', 'open_team_obligations', 'account_currency_mismatch', 'transaction_currency_mismatch', 'budget_currency_mismatch', 'team_obligation_unreconciled', 'goal_deposit_history_inconsistent', 'goal_legacy_deposit_unverified']);
const otherCount = computed(() => Object.entries(preview.value?.counts || {})
    .filter(([key]) => !countKeys.includes(key)).reduce((sum, [, count]) => sum + count, 0));
const errorMessage = exception => Object.values(exception.response?.data?.errors || {}).flat()[0]
    || exception.response?.data?.message || t('scope_currency_unknown_result');
function cancel() { preview.value = null; runKey.value = null; error.value = ''; }
watch([destination, rate], cancel);
async function inspect() {
    busy.value = true; cancel();
    try {
        preview.value = (await axios.post(`${endpoint}/preview`, { currency: destination.value, rate: rate.value })).data;
        runKey.value = crypto.randomUUID();
    } catch (exception) { error.value = errorMessage(exception); }
    finally { busy.value = false; }
}
async function confirm() {
    if (!canConfirm.value) return;
    busy.value = true; error.value = '';
    try { result.value = (await axios.post(`${endpoint}/confirm`, { preview_id: preview.value.preview_id, run_key: runKey.value })).data; }
    catch (exception) {
        error.value = errorMessage(exception);
        if (exception.response?.status === 409) { preview.value = null; runKey.value = null; }
    }
    finally { busy.value = false; }
}
</script>

<template>
    <AuthenticatedLayout :title="t('scope_currency_change')" :subtitle="scope.name">
        <ContentCard :title="t('scope_currency_change')">
            <p>{{ t('scope_currency_current') }}: <strong>{{ result?.currency || scope.currency_code }}</strong></p>
            <p>{{ t('scope_currency_warning') }}</p>
            <div v-if="result" class="alert alert-success" role="status">{{ t('scope_currency_success') }}</div>
            <template v-else>
                <div class="mb-3">
                    <label class="form-label" for="scope-currency-target">{{ t('scope_currency_target') }}</label>
                    <select id="scope-currency-target" v-model="destination" class="form-select" data-testid="currency-change-target">
                        <option value="" disabled>{{ t('scope_currency_target') }}</option>
                        <option v-for="code in choices" :key="code" :value="code">{{ code }}</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="scope-currency-rate">{{ t('scope_currency_rate') }}</label>
                    <input id="scope-currency-rate" v-model.trim="rate" class="form-control" inputmode="decimal"
                        aria-describedby="scope-currency-rate-help" data-testid="currency-change-rate">
                    <div id="scope-currency-rate-help" class="form-text">{{ t('scope_currency_rate_help') }}
                        <span v-if="destination">(1 {{ scope.currency_code }} → {{ destination }})</span>
                    </div>
                </div>
                <button class="btn btn-primary" type="button" :disabled="busy || !destination || !rate" data-testid="currency-change-preview" @click="inspect">{{ t('scope_currency_preview') }}</button>
                <div v-if="error" class="alert alert-warning mt-3" role="alert">{{ error }}</div>
                <section v-if="preview" class="mt-4" aria-live="polite">
                    <h2 class="h5">{{ t('scope_currency_preview') }}</h2>
                    <p>1 {{ preview.from }} = {{ preview.rate }} {{ preview.to }}</p>
                    <h3 class="h6">{{ t('scope_timezone_data_counts') }}</h3>
                    <ul>
                        <li v-for="key in countKeys" :key="key">{{ t(`scope_timezone_count_${key}`) }}: {{ preview.counts[key] }}</li>
                        <li v-if="!preview.restricted_counts_hidden">{{ t('scope_currency_other_data') }}: {{ otherCount }}</li>
                        <li v-else>{{ t('scope_currency_restricted_counts') }}</li>
                    </ul>
                    <div v-if="preview.exceptions.length" class="alert alert-warning" role="status">
                        <p class="mb-1">{{ t('scope_currency_blocked') }}</p>
                        <ul class="mb-0"><li v-for="reason in preview.exceptions" :key="reason">{{ t(knownExceptions.has(reason) ? `scope_currency_exception_${reason}` : 'scope_currency_exception_unknown') }}</li></ul>
                        <p v-if="preview.problem_settlement_ids?.length" class="mb-0 mt-2">{{ t('scope_currency_problem_settlements') }}: {{ preview.problem_settlement_ids.map(id => `#${id}`).join(', ') }}</p>
                    </div>
                    <h3 v-if="preview.sample_accounts.length && !preview.exceptions.length" class="h6">{{ t('scope_currency_examples') }}</h3>
                    <ul v-if="preview.sample_accounts.length && !preview.exceptions.length">
                        <li v-for="account in preview.sample_accounts" :key="account.id">
                            <MoneyText :amount="account.before" :currency="preview.from" /> → <MoneyText :amount="account.after" :currency="preview.to" />
                            <span class="text-muted"> · {{ t('scope_currency_rounding_example') }}: <MoneyText :amount="account.rounding_delta" :currency="preview.to" /></span>
                        </li>
                    </ul>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="cancel">{{ t('cancel') }}</button>
                        <button class="btn btn-primary" type="button" :disabled="!canConfirm" data-testid="currency-change-confirm" @click="confirm">{{ t('scope_currency_confirm') }}</button>
                    </div>
                </section>
            </template>
        </ContentCard>
    </AuthenticatedLayout>
</template>
