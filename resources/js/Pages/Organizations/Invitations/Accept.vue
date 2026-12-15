<script setup>
import { Link, router, useForm } from '@inertiajs/vue3';
import GuestLayout from '../../../Layouts/GuestLayout.vue';
import InvitationPermissionPreview from '../../../Components/Scope/InvitationPermissionPreview.vue';
import { useI18nText } from '../../../i18n';
import { builtinRoleLabel } from '../../../i18n/builtinRoleLabel';

const props = defineProps({
    token: { type: String, required: true },
    invitation: { type: Object, required: true },
});

const { t } = useI18nText();
const registerForm = useForm({
    name: '',
    phone: '',
    password: '',
    password_confirmation: '',
});

function accept() {
    router.post(`/organization-invitations/${props.token}/accept`);
}

function decline() {
    router.post(`/organization-invitations/${props.token}/decline`);
}

function register() {
    registerForm.post(`/organization-invitations/${props.token}/register`);
}
</script>

<template>
    <GuestLayout>
        <Head :title="t('organization_invitation', 'Lời mời tổ chức')" />
        <div data-testid="organization-invitation-page">
            <h1 class="page-title mb-2">{{ invitation.organization.name }}</h1>
            <p class="text-secondary mb-4">
                {{ t('organization_invitation_for', 'Lời mời dành cho :email').replace(':email', invitation.email) }}
            </p>
            <p v-if="invitation.role" data-testid="organization-invitation-role">
                {{ t('invitation_role', 'Vai trò được mời') }}: <strong>{{ builtinRoleLabel(invitation.role_key, invitation.role, t) }}</strong>
            </p>
            <InvitationPermissionPreview :preview="invitation.permission_preview" />

            <div v-if="!invitation.scope_available" class="alert alert-warning" role="alert" data-testid="organization-invitation-scope-unavailable">{{ t('organization_invitation_scope_unavailable', 'Tổ chức đang tạm ngưng. Hãy liên hệ người quản lý và thử lại sau.') }}</div>
            <div v-else-if="invitation.account_mismatch" class="alert alert-warning" data-testid="invitation-account-mismatch">
                {{ t('invitation_wrong_account', 'Bạn đang đăng nhập bằng tài khoản khác. Hãy đăng xuất và dùng đúng email được mời.') }}
                <Link href="/personal/finance">{{ t('continue_to_personal', 'Tiếp tục vào Personal') }}</Link>
            </div>
            <div v-else-if="invitation.account_unavailable" class="alert alert-warning" data-testid="invitation-account-unavailable">{{ t('invitation_account_unavailable', 'Tài khoản cho email này không khả dụng. Hãy liên hệ người quản trị để khôi phục trước khi nhận lời mời.') }}</div>
            <form v-else-if="invitation.requires_registration" class="d-grid gap-3" data-testid="organization-invitation-register-form" @submit.prevent="register">
                <div v-if="registerForm.errors.email" class="alert alert-danger mb-0" role="alert">{{ registerForm.errors.email }}</div>
                <div class="alert alert-info mb-0">
                    {{ t('organization_invitation_registration_required', 'Email này chưa có tài khoản. Hãy tự thiết lập hồ sơ để tham gia tổ chức.') }}
                </div>
                <div>
                    <label class="form-label" for="invite-register-name">{{ t('full_name', 'Họ tên') }}</label>
                    <input id="invite-register-name" v-model="registerForm.name" class="form-control" data-testid="organization-invitation-register-name">
                    <div v-if="registerForm.errors.name" class="text-danger small mt-1">{{ registerForm.errors.name }}</div>
                </div>
                <div>
                    <label class="form-label" for="invite-register-phone">{{ t('phone', 'Số điện thoại') }}</label>
                    <input id="invite-register-phone" v-model="registerForm.phone" class="form-control" data-testid="organization-invitation-register-phone">
                    <div v-if="registerForm.errors.phone" class="text-danger small mt-1">{{ registerForm.errors.phone }}</div>
                </div>
                <div>
                    <label class="form-label" for="invite-register-password">{{ t('password', 'Mật khẩu') }}</label>
                    <input id="invite-register-password" v-model="registerForm.password" class="form-control" type="password" data-testid="organization-invitation-register-password">
                    <div v-if="registerForm.errors.password" class="text-danger small mt-1">{{ registerForm.errors.password }}</div>
                </div>
                <div>
                    <label class="form-label" for="invite-register-password-confirmation">{{ t('password_confirmation', 'Xác nhận mật khẩu') }}</label>
                    <input id="invite-register-password-confirmation" v-model="registerForm.password_confirmation" class="form-control" type="password" data-testid="organization-invitation-register-password-confirmation">
                </div>
                <button class="btn btn-primary" type="submit" :disabled="registerForm.processing" data-testid="organization-invitation-register">
                    {{ t('register_and_continue', 'Đăng ký và tiếp tục') }}
                </button>
            </form>
            <div v-else-if="!invitation.can_respond" class="alert alert-info">
                {{ t('organization_invitation_login_required', 'Hãy đăng nhập bằng đúng email được mời để phản hồi.') }}
            </div>
            <div v-if="invitation.scope_available && invitation.can_respond && invitation.requires_email_verification" class="alert alert-warning">
                {{ t('invitation_verify_required', 'Hãy xác minh email trước khi phản hồi lời mời.') }}
                <Link href="/email/verify">{{ t('verify_email_title', 'Xác minh email') }}</Link>
            </div>

            <div v-if="invitation.scope_available && !invitation.account_mismatch && !invitation.account_unavailable && !invitation.requires_registration && invitation.can_respond && !invitation.requires_email_verification" class="d-flex gap-2">
                <button class="btn btn-primary flex-grow-1" type="button" data-testid="organization-invitation-accept" @click="accept">
                    {{ t('accept_invitation', 'Chấp nhận') }}
                </button>
                <button class="btn btn-outline-secondary flex-grow-1" type="button" data-testid="organization-invitation-decline" @click="decline">
                    {{ t('decline_invitation', 'Từ chối') }}
                </button>
            </div>
            <Link v-else-if="invitation.scope_available && !invitation.account_mismatch && !invitation.account_unavailable && !invitation.requires_registration && !invitation.can_respond" class="btn btn-primary w-100" href="/login" data-testid="organization-invitation-login">
                {{ t('login', 'Đăng nhập') }}
            </Link>
        </div>
    </GuestLayout>
</template>
