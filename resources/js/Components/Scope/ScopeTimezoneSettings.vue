<script setup>
import { computed, watch } from 'vue';
import ScopeCurrencyField from './ScopeCurrencyField.vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { useI18nText } from '../../i18n';

const page = usePage();
const { t } = useI18nText();
const scope = computed(() => page.props.activeScope);
const form = useForm({ currency: '', scope_settings_version: 0 });
watch(() => [scope.value?.id, scope.value?.settingsVersion], () => {
    form.currency = scope.value?.currency || '';
    form.scope_settings_version = scope.value?.settingsVersion;
    form.clearErrors();
}, { immediate: true });

function saveCurrency() {
    form.patch(`/scope-settings/${scope.value.id}/currency`, { preserveScroll: true });
}
</script>

<template>
    <details v-if="page.props.activeScope?.id" class="mb-3" data-testid="scope-timezone">
        <summary>{{ t('advanced_options') }}</summary>
        <p v-if="page.props.activeScope.businessTimezone" class="mt-2 mb-1">
            {{ t('business_timezone') }}: <strong>{{ page.props.activeScope.businessTimezone }}</strong>
        </p>
        <p v-else class="text-warning mt-2 mb-1" role="status">{{ t('business_timezone_unknown') }}</p>
        <Link v-if="page.props.activeScope.timezoneChangeAvailable" :href="`/scope-settings/${page.props.activeScope.id}/timezone`">{{ t('scope_timezone_change') }}</Link>
        <template v-if="page.props.scopeCurrencyOptions">
            <form v-if="scope.currencyChangeAvailable && !scope.currencyConversionRequired" class="mt-3" @submit.prevent="saveCurrency">
                <ScopeCurrencyField id="scope-currency" v-model="form.currency" :current="scope.currency || ''" editing
                    :error="form.errors.currency || form.errors.scope_settings_version" />
                <button class="btn btn-outline-primary mt-2" type="submit" data-testid="scope-currency-save"
                    :disabled="form.processing || !form.currency || form.currency === scope.currency">{{ t('scope_currency_change') }}</button>
            </form>
            <template v-else>
                <p class="mt-2 mb-1">{{ t('scope_currency_label') }} <strong>{{ scope.currency || t('currency_unknown') }}</strong></p>
                <p v-if="scope.currencyConversionRequired" class="form-text" data-testid="currency-conversion-required">{{ t('scope_currency_conversion_required') }}</p>
                <Link v-if="scope.currencyChangeAvailable && scope.currencyConversionRequired && scope.currencyConversionAvailable"
                    :href="`/scope-settings/${scope.id}/currency`" data-testid="scope-currency-convert">{{ t('scope_currency_change') }}</Link>
            </template>
        </template>
    </details>
</template>
