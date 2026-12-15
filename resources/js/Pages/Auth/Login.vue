<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { onMounted } from 'vue';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';
import { broadcastSessionEnded } from '../../navigation/authHistory';

const { t } = useI18nText();
const page = usePage();
onMounted(() => { if (page.props.flash?.authHistoryInvalidate) broadcastSessionEnded(); });

const form = useForm({
    email: '',
    password: '',
    remember: false,
});

function submit() {
    form.post('/login');
}
</script>

<template>
    <GuestLayout>
        <Head :title="t('login', 'Đăng nhập')" />
        <h1 class="page-title mb-1">FinManage</h1>
        <p class="text-secondary mb-4">{{ t('login_subtitle', 'Đăng nhập để quản lý dòng tiền.') }}</p>

        <form class="d-grid gap-3" @submit.prevent="submit">
            <div>
                <label class="form-label" for="email">{{ t('email', 'Email') }}</label>
                <input id="email" v-model="form.email" class="form-control" type="email" autocomplete="email" autofocus>
                <div v-if="form.errors.email" class="text-danger small mt-1">{{ form.errors.email }}</div>
            </div>
            <div>
                <label class="form-label" for="password">{{ t('password', 'Mật khẩu') }}</label>
                <input id="password" v-model="form.password" class="form-control" type="password" autocomplete="current-password">
                <div v-if="form.errors.password" class="text-danger small mt-1">{{ form.errors.password }}</div>
            </div>
            <label class="form-check">
                <input v-model="form.remember" class="form-check-input" type="checkbox">
                <span class="form-check-label">{{ t('remember_me', 'Ghi nhớ đăng nhập') }}</span>
            </label>
            <button class="btn btn-primary" type="submit" :disabled="form.processing">{{ t('login', 'Đăng nhập') }}</button>
        </form>
        <p class="mt-3 mb-0"><Link href="/forgot-password">{{ t('recovery_title', 'Quên mật khẩu') }}</Link></p>
        <p class="mt-3 mb-0"><Link href="/register">{{ t('create_account', 'Tạo tài khoản') }}</Link></p>
    </GuestLayout>
</template>
