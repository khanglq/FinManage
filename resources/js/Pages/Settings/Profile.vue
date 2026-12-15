<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import { useDirtyForm } from '../../composables/useDirtyForm';
import { useI18nText } from '../../i18n';

const props = defineProps({ profile: { type: Object, required: true } });
const { t } = useI18nText();
const form = useForm({ name: props.profile.name || '', email: props.profile.email || '', phone: props.profile.phone || '', password: '', current_password: '' });
const rememberFocus = useDirtyForm(form);
function submit() {
    form.patch('/settings/profile', { preserveScroll: true, onSuccess: () => {
        form.reset('password', 'current_password');
        form.email = props.profile.email || '';
    } });
}
</script>

<template>
    <AuthenticatedLayout :title="t('profile', 'Hồ sơ')">
        <ContentCard :title="t('profile', 'Hồ sơ')">
            <form class="d-grid gap-3" data-testid="personal-profile-form" @focusin="rememberFocus" @submit.prevent="submit">
                <FormField id="self-profile-name" :label="t('full_name', 'Họ tên')" :error="form.errors.name"><input id="self-profile-name" v-model="form.name" class="form-control" autocomplete="name"></FormField>
                <FormField id="self-profile-email" :label="t('email', 'Email')" :error="form.errors.email"><input id="self-profile-email" v-model="form.email" class="form-control" type="email" autocomplete="email"></FormField>
                <FormField id="self-profile-phone" :label="t('phone', 'Điện thoại')" :error="form.errors.phone"><input id="self-profile-phone" v-model="form.phone" class="form-control" autocomplete="tel"></FormField>
                <FormField id="self-profile-password" :label="t('new_password', 'Mật khẩu mới')" :error="form.errors.password"><input id="self-profile-password" v-model="form.password" class="form-control" type="password" autocomplete="new-password"></FormField>
                <FormField v-if="form.password || form.email.trim().toLowerCase() !== (profile.email || '').trim().toLowerCase()" id="self-profile-current-password" :label="t('current_password', 'Mật khẩu hiện tại')" :error="form.errors.current_password"><input id="self-profile-current-password" v-model="form.current_password" class="form-control" type="password" autocomplete="current-password"></FormField>
                <button class="btn btn-primary justify-self-start" :disabled="form.processing" type="submit">{{ t('update_profile', 'Cập nhật hồ sơ') }}</button>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
