<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';

const { t } = useI18nText();
const form = useForm({ name: '', email: '', password: '', password_confirmation: '' });

function submit() {
    form.post('/register', { onFinish: () => form.reset('password', 'password_confirmation') });
}
</script>

<template>
    <GuestLayout>
        <Head :title="t('register', 'Đăng ký')" />
        <h1 class="page-title mb-1">{{ t('register', 'Đăng ký') }}</h1>
        <p class="text-secondary mb-4">{{ t('register_subtitle', 'Tạo tài khoản để quản lý tài chính cá nhân.') }}</p>
        <form class="d-grid gap-3" data-testid="registration-form" @submit.prevent="submit">
            <div>
                <label class="form-label" for="register-name">{{ t('full_name', 'Họ tên') }}</label>
                <input id="register-name" v-model="form.name" class="form-control" name="name" autocomplete="name" required>
                <div v-if="form.errors.name" class="text-danger small mt-1">{{ form.errors.name }}</div>
            </div>
            <div>
                <label class="form-label" for="register-email">{{ t('email', 'Email') }}</label>
                <input id="register-email" v-model="form.email" class="form-control" name="email" type="email" autocomplete="email" required>
                <div v-if="form.errors.email" class="text-danger small mt-1">{{ form.errors.email }}</div>
            </div>
            <div>
                <label class="form-label" for="register-password">{{ t('password', 'Mật khẩu') }}</label>
                <input id="register-password" v-model="form.password" class="form-control" name="password" type="password" autocomplete="new-password" required>
                <div v-if="form.errors.password" class="text-danger small mt-1">{{ form.errors.password }}</div>
            </div>
            <div>
                <label class="form-label" for="register-confirmation">{{ t('password_confirmation', 'Xác nhận mật khẩu') }}</label>
                <input id="register-confirmation" v-model="form.password_confirmation" class="form-control" name="password_confirmation" type="password" autocomplete="new-password" required>
            </div>
            <button class="btn btn-primary" type="submit" :disabled="form.processing">{{ t('register', 'Đăng ký') }}</button>
        </form>
        <p class="mt-3 mb-0"><Link href="/login">{{ t('already_have_account', 'Đã có tài khoản? Đăng nhập') }}</Link></p>
    </GuestLayout>
</template>
