<script setup>
import { Link, usePage } from '@inertiajs/vue3';
import GuestLayout from '../../Layouts/GuestLayout.vue';
import { useI18nText } from '../../i18n';
const page = usePage();
const { t } = useI18nText();
</script>

<template>
    <GuestLayout>
        <Head :title="t('invitation_unavailable_title', 'Lời mời không còn hiệu lực')" />
        <h1 class="page-title mb-2">{{ t('invitation_unavailable_title', 'Lời mời không còn hiệu lực') }}</h1>
        <p class="text-secondary">{{ t('invitation_unavailable_help', 'Lời mời có thể đã hết hạn, được sử dụng hoặc bị thu hồi. Hãy liên hệ người mời để yêu cầu lời mời mới.') }}</p>
        <Link v-if="page.props.auth?.user" class="btn btn-primary w-100" href="/personal/finance" data-testid="invitation-unavailable-action">{{ t('continue_to_personal', 'Tiếp tục vào Personal') }}</Link>
        <Link v-else class="btn btn-primary w-100" href="/login" data-testid="invitation-unavailable-action">{{ t('back_to_login', 'Quay lại đăng nhập') }}</Link>
    </GuestLayout>
</template>
