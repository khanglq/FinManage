<script setup>
import { usePage } from '@inertiajs/vue3';
import FormField from '../Form/FormField.vue';
import { useI18nText } from '../../i18n';

defineProps({
    id: { type: String, required: true },
    error: { type: String, default: '' },
    current: { type: String, default: '' },
    editing: { type: Boolean, default: false },
});
const currency = defineModel({ type: String, default: '' });
const page = usePage();
const { t } = useI18nText();
</script>

<template>
    <FormField v-if="page.props.scopeCurrencyOptions" :id="id" :label="t('scope_currency_label')" :error="error">
        <select :id="id" v-model="currency" class="form-select">
            <option v-if="!editing" value="">{{ t('scope_currency_default') }} ({{ page.props.scopeCurrencyOptions.default }})</option>
            <option v-else-if="!page.props.scopeCurrencyOptions.enabled.includes(current)" :value="current" disabled>{{ current || t('currency_unknown') }}</option>
            <option v-for="code in page.props.scopeCurrencyOptions.enabled" :key="code" :value="code">{{ code }}</option>
        </select>
    </FormField>
</template>
