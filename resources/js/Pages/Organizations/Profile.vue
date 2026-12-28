<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import { useDirtyForm } from '../../composables/useDirtyForm';
import { useI18nText } from '../../i18n';

const props = defineProps({
    organization: { type: Object, required: true },
    profile: { type: Object, required: true },
    version: { type: String, required: true },
    profileIncomplete: { type: Boolean, default: false },
    canEdit: { type: Boolean, default: false },
});
const { t } = useI18nText();
const form = useForm({
    description: props.profile.description ?? '', address: props.profile.address ?? '',
    email: props.profile.email ?? '', phone: props.profile.phone ?? '',
    website: props.profile.website ?? '', tax_id: props.profile.tax_id ?? '', version: props.version,
});
const rememberFocus = useDirtyForm(form);
function save() {
    form.patch(`/organizations/${encodeURIComponent(props.organization.code)}/profile`, {
        preserveScroll: true,
        onSuccess: page => {
            const p = page.props.profile;
            form.defaults({ description: p.description ?? '', address: p.address ?? '', email: p.email ?? '',
                phone: p.phone ?? '', website: p.website ?? '', tax_id: p.tax_id ?? '', version: page.props.version });
            form.reset();
        },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('organization_profile', 'Organization profile')" :subtitle="organization.name">
        <ContentCard :title="t('organization_profile', 'Organization profile')">
            <p v-if="profileIncomplete" class="alert alert-warning" role="status">{{ t('organization_profile_incomplete', 'The organization needs a description.') }}</p>
            <div v-if="form.errors.version" class="alert alert-danger" role="alert">{{ form.errors.version }}</div>
            <form class="d-grid gap-3" data-testid="organization-profile-form" @focusin="rememberFocus" @submit.prevent="save">
                <FormField id="profile-description" :label="t('description', 'Description')" :error="form.errors.description" :required="canEdit">
                    <textarea id="profile-description" v-model="form.description" class="form-control" maxlength="2000" rows="3" :required="canEdit" :readonly="!canEdit" />
                </FormField>
                <FormField id="profile-address" :label="t('organization_address', 'Address')" :error="form.errors.address">
                    <input id="profile-address" v-model="form.address" class="form-control" maxlength="500" :readonly="!canEdit">
                </FormField>
                <FormField id="profile-email" :label="t('organization_email', 'Email')" :error="form.errors.email">
                    <input id="profile-email" v-model="form.email" class="form-control" type="email" maxlength="255" :readonly="!canEdit">
                </FormField>
                <FormField id="profile-phone" :label="t('organization_phone', 'Phone number')" :error="form.errors.phone">
                    <input id="profile-phone" v-model="form.phone" class="form-control" type="tel" maxlength="50" :readonly="!canEdit">
                </FormField>
                <FormField id="profile-website" :label="t('organization_website', 'Website')" :error="form.errors.website">
                    <input id="profile-website" v-model="form.website" class="form-control" type="url" maxlength="2048" :readonly="!canEdit">
                </FormField>
                <FormField id="profile-tax-id" :label="t('organization_tax_id', 'Tax ID')" :error="form.errors.tax_id">
                    <input id="profile-tax-id" v-model="form.tax_id" class="form-control" maxlength="64" :readonly="!canEdit">
                </FormField>
                <button v-if="canEdit" type="submit" class="btn btn-primary justify-self-start" :disabled="form.processing || !form.isDirty">{{ t('save', 'Save') }}</button>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
