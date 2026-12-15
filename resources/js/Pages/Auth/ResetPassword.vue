<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';
const props = defineProps({ token: { type: String, required: true }, valid: { type: Boolean, required: true } });
const { t } = useI18nText();
const form = useForm({ password: '', password_confirmation: '' });
function submit() { form.post(`/password/reset/${props.token}`, { onFinish: () => form.reset('password', 'password_confirmation') }); }
</script>

<template>
    <GuestLayout>
        <Head :title="t('recovery_reset_title', 'Đặt lại mật khẩu')" />
        <h1 class="page-title mb-2">{{ t('recovery_reset_title', 'Đặt lại mật khẩu') }}</h1>
        <div v-if="!valid" class="alert alert-warning" role="alert">{{ t('recovery_invalid', 'Liên kết không còn hiệu lực. Vui lòng yêu cầu liên kết mới.') }} <Link href="/forgot-password">{{ t('recovery_request_again', 'Yêu cầu lại') }}</Link></div>
        <form v-else class="d-grid gap-3" data-testid="recovery-reset-form" @submit.prevent="submit">
            <div><label class="form-label" for="recovery-password">{{ t('new_password', 'Mật khẩu mới') }}</label>
                <input id="recovery-password" v-model="form.password" class="form-control" type="password" autocomplete="new-password" minlength="8" required>
                <div v-if="form.errors.password" class="text-danger small" role="alert">{{ form.errors.password }}</div></div>
            <div><label class="form-label" for="recovery-confirmation">{{ t('password_confirmation', 'Xác nhận mật khẩu') }}</label>
                <input id="recovery-confirmation" v-model="form.password_confirmation" class="form-control" type="password" autocomplete="new-password" minlength="8" required></div>
            <button class="btn btn-primary" type="submit" :disabled="form.processing">{{ t('recovery_reset_title', 'Đặt lại mật khẩu') }}</button>
        </form>
        <p class="mt-3 mb-0"><Link href="/login">{{ t('back_to_login', 'Quay lại đăng nhập') }}</Link></p>
    </GuestLayout>
</template>
