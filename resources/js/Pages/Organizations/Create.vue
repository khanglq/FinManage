<script setup>
import { computed, ref } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import ScopeCurrencyField from '../../Components/Scope/ScopeCurrencyField.vue';
import BusinessTimezoneField from '../../Components/Form/BusinessTimezoneField.vue';
import ScopeCreationReview from '../../Components/Scope/ScopeCreationReview.vue';
import { resolveCreationChoices } from '../../scopes/scopeCreationReview';
import { useDirtyForm } from '../../composables/useDirtyForm';
import { useI18nText } from '../../i18n';

const { t } = useI18nText();
const props = defineProps({ timezone_options: { type: Array, default: () => [] }, default_timezone: { type: String, default: '' } });
const page = usePage();
const reviewing = ref(false);
const reviewChoices = ref({});
const form = useForm({ name: '', code: '', description: '', address: '', email: '', phone: '', website: '', tax_id: '', business_timezone: '', currency: '', creation_request_id: crypto.randomUUID() });
const rememberFocus = useDirtyForm(form);
const rows = computed(() => [
    { label: t('organization_name'), value: form.name }, { label: t('organization_code'), value: form.code },
    { label: t('description'), value: form.description }, { label: t('organization_address'), value: form.address },
    { label: t('organization_email'), value: form.email }, { label: t('organization_phone'), value: form.phone },
    { label: t('organization_website'), value: form.website }, { label: t('organization_tax_id'), value: form.tax_id },
    { label: t('data_owner'), value: page.props.auth?.user?.name },
    { label: t('business_timezone'), value: reviewChoices.value.business_timezone },
    { label: t('scope_currency_label'), value: reviewChoices.value.currency },
]);
function submit() {
    if (form.processing) return;
    if (!reviewing.value) {
        reviewChoices.value = resolveCreationChoices(form, props.default_timezone, page.props.scopeCurrencyOptions?.default);
        reviewing.value = true;
        return;
    }
    form.transform(data => ({ ...data, ...reviewChoices.value })).post('/organizations', {
        onError: () => { reviewing.value = false; },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('create_organization_workspace', 'Tạo tổ chức')">
        <ContentCard :title="t('organization_information', 'Thông tin tổ chức')" :subtitle="t('organization_creation_help', 'Tạo không gian tài chính riêng cho tổ chức của bạn.')">
            <form class="d-grid gap-3" data-testid="organization-create-form" @focusin="rememberFocus" @submit.prevent="submit">
                <div v-if="form.errors.creation_request_id" class="alert alert-warning" role="alert">{{ form.errors.creation_request_id }}</div>
                <ScopeCreationReview v-if="reviewing" :rows="rows" />
                <template v-else>
                <FormField id="organization-name" :label="t('organization_name', 'Tên tổ chức')" :error="form.errors.name" required>
                    <input id="organization-name" v-model="form.name" class="form-control" maxlength="255" required>
                </FormField>
                <FormField id="organization-code" :label="t('organization_code', 'Mã tổ chức')" :error="form.errors.code" required>
                    <input id="organization-code" v-model="form.code" class="form-control" maxlength="64" autocomplete="off" required>
                </FormField>
                <FormField id="organization-description" :label="t('description', 'Mô tả')" :error="form.errors.description" required>
                    <textarea id="organization-description" v-model="form.description" class="form-control" maxlength="2000" rows="3" required />
                </FormField>
                <FormField id="organization-address" :label="t('organization_address', 'Địa chỉ')" :error="form.errors.address">
                    <input id="organization-address" v-model="form.address" class="form-control" maxlength="500" autocomplete="street-address">
                </FormField>
                <FormField id="organization-email" :label="t('organization_email', 'Email')" :error="form.errors.email">
                    <input id="organization-email" v-model="form.email" class="form-control" type="email" maxlength="255" autocomplete="email">
                </FormField>
                <FormField id="organization-phone" :label="t('organization_phone', 'Số điện thoại')" :error="form.errors.phone">
                    <input id="organization-phone" v-model="form.phone" class="form-control" type="tel" maxlength="50" autocomplete="tel">
                </FormField>
                <FormField id="organization-website" :label="t('organization_website', 'Website')" :error="form.errors.website">
                    <input id="organization-website" v-model="form.website" class="form-control" type="url" maxlength="2048" autocomplete="url">
                </FormField>
                <FormField id="organization-tax-id" :label="t('organization_tax_id', 'Mã số thuế')" :error="form.errors.tax_id">
                    <input id="organization-tax-id" v-model="form.tax_id" class="form-control" maxlength="64">
                </FormField>
                <BusinessTimezoneField id="organization-timezone" v-model="form.business_timezone" :options="timezone_options" :suggested="default_timezone" :error="form.errors.business_timezone" :currency-error="form.errors.currency">
                    <ScopeCurrencyField id="organization-currency" v-model="form.currency" :error="form.errors.currency" />
                </BusinessTimezoneField>
                </template>
                <div class="d-flex gap-2">
                    <button v-if="reviewing" class="btn btn-outline-secondary" type="button" :disabled="form.processing" data-testid="scope-review-back" @click="reviewing = false">{{ t('scope_creation_back_action') }}</button>
                    <button class="btn btn-primary" type="submit" :disabled="form.processing" data-testid="scope-review-submit">{{ t(reviewing ? 'scope_creation_confirm_action' : 'scope_creation_review_action') }}</button>
                </div>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
