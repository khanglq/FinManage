<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import { useDirtyForm } from '../../composables/useDirtyForm';
import { useI18nText } from '../../i18n';

const { t } = useI18nText();
const form = useForm({ name: '', code: '' });
const rememberFocus = useDirtyForm(form);
function submit() { form.post('/organizations'); }
</script>

<template>
    <AuthenticatedLayout :title="t('create_organization_workspace', 'Tạo tổ chức')">
        <ContentCard :title="t('organization_information', 'Thông tin tổ chức')" :subtitle="t('organization_creation_help', 'Tạo không gian tài chính riêng cho tổ chức của bạn.')">
            <form class="d-grid gap-3" data-testid="organization-create-form" @focusin="rememberFocus" @submit.prevent="submit">
                <FormField id="organization-name" :label="t('organization_name', 'Tên tổ chức')" :error="form.errors.name" required>
                    <input id="organization-name" v-model="form.name" class="form-control" maxlength="255" required>
                </FormField>
                <FormField id="organization-code" :label="t('organization_code', 'Mã tổ chức')" :error="form.errors.code" required>
                    <input id="organization-code" v-model="form.code" class="form-control" maxlength="64" autocomplete="off" required>
                </FormField>
                <button class="btn btn-primary justify-self-start" type="submit" :disabled="form.processing">{{ t('create_organization_workspace', 'Tạo tổ chức') }}</button>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
