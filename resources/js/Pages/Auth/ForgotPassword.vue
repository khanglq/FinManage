<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';
const { t } = useI18nText();
const page = usePage();
const form = useForm({ email: '' });
function submit() { form.post('/forgot-password'); }
</script>

<template>
    <GuestLayout>
        <Head :title="t('recovery_title', 'Quên mật khẩu')" />
        <h1 class="page-title mb-2">{{ t('recovery_title', 'Quên mật khẩu') }}</h1>
        <p class="text-secondary">{{ t('recovery_help', 'Nhập email tài khoản để nhận liên kết đặt lại mật khẩu.') }}</p>
        <div v-if="page.props.flash?.success" class="alert alert-success" role="status">{{ page.props.flash.success }}</div>
        <form class="d-grid gap-3" data-testid="recovery-request-form" @submit.prevent="submit">
            <div>
                <label class="form-label" for="recovery-email">{{ t('email', 'Email') }}</label>
                <input id="recovery-email" v-model="form.email" class="form-control" type="email" autocomplete="email" required>
                <div v-if="form.errors.email" class="text-danger small" role="alert">{{ form.errors.email }}</div>
            </div>
            <button class="btn btn-primary" type="submit" :disabled="form.processing">{{ t('recovery_send', 'Gửi liên kết') }}</button>
        </form>
        <p class="mt-3 mb-0"><Link href="/login">{{ t('back_to_login', 'Quay lại đăng nhập') }}</Link></p>
    </GuestLayout>
</template>
