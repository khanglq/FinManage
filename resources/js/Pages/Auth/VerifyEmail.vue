<script setup>
import { Link, useForm } from '@inertiajs/vue3';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ email: { type: String, required: true }, token: { type: String, default: null } });
const form = useForm({});
const { t } = useI18nText();
function submit() { form.post(props.token ? `/email/verify/${props.token}` : '/email/verification-notification'); }
</script>

<template>
    <GuestLayout>
        <Head :title="t('verify_email_title', 'Xác minh email')" />
        <h1 class="page-title">{{ t('verify_email_title', 'Xác minh email') }}</h1>
        <p>{{ t('verify_email_description', 'Xác minh quyền sử dụng email trước khi nhận lời mời:') }} <strong>{{ email }}</strong></p>
        <p v-if="form.errors.email" class="text-danger" role="alert">{{ form.errors.email }}</p>
        <button class="btn btn-primary w-100" :disabled="form.processing" type="button" @click="submit">
            {{ token ? t('verify_email_confirm', 'Xác nhận email') : t('verify_email_resend', 'Gửi lại email xác minh') }}
        </button>
        <Link v-if="!token" class="btn btn-link w-100 mt-2" href="/personal/finance">{{ t('continue_to_personal', 'Tiếp tục vào Personal') }}</Link>
    </GuestLayout>
</template>
