<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { ArrowLeft, CircleHelp, LockKeyhole } from '@lucide/vue';
import GuestLayout from '../../Layouts/GuestLayout.vue';

const props = defineProps({
    status: { type: Number, required: true },
    language: { type: String, default: 'vi' },
    authenticated: { type: Boolean, default: false },
});

const messages = {
    vi: {
        403: ['Không có quyền truy cập', 'Bạn không có quyền mở nội dung này. Hãy liên hệ người quản lý vùng làm việc nếu bạn cần truy cập.'],
        404: ['Không tìm thấy trang', 'Trang có thể đã thay đổi địa chỉ hoặc bạn không có quyền xem nội dung này.'],
        419: ['Phiên làm việc đã hết hạn', 'Vui lòng tải lại trang và thực hiện lại thao tác.'],
        500: ['Có lỗi xảy ra', 'Hệ thống chưa thể xử lý yêu cầu. Vui lòng thử lại sau.'],
        503: ['Hệ thống đang tạm ngưng', 'Vui lòng quay lại sau ít phút.'],
        home: 'Về tài chính cá nhân',
        login: 'Về trang đăng nhập',
    },
    en: {
        403: ['Access unavailable', 'You do not have permission to open this content. Contact the workspace manager if you need access.'],
        404: ['Page not found', 'The address may have changed or you may not have access to this content.'],
        419: ['Your session has expired', 'Please reload the page and try again.'],
        500: ['Something went wrong', 'The system could not process your request. Please try again later.'],
        503: ['The system is temporarily unavailable', 'Please try again in a few minutes.'],
        home: 'Go to personal finance',
        login: 'Go to sign in',
    },
};
const copy = computed(() => messages[props.language] || messages.vi);
const detail = computed(() => copy.value[props.status] || copy.value[500]);
</script>

<template>
    <GuestLayout>
        <Head :title="detail[0]" />
        <div data-testid="http-error-page">
            <div class="error-page-icon mb-3" aria-hidden="true">
                <LockKeyhole v-if="status === 403" :size="26" />
                <CircleHelp v-else :size="26" />
            </div>
            <h1 class="page-title mb-2">{{ detail[0] }}</h1>
            <p class="text-secondary mb-4">{{ detail[1] }}</p>
            <Link :href="authenticated ? '/personal/finance' : '/login'" class="btn btn-primary d-inline-flex align-items-center gap-2" data-testid="http-error-action">
                <ArrowLeft :size="16" />
                {{ authenticated ? copy.home : copy.login }}
            </Link>
        </div>
    </GuestLayout>
</template>

<style scoped>
.error-page-icon {
    display: flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    border-radius: 12px;
    color: var(--fm-primary);
    background: #edf0fa;
}
</style>
