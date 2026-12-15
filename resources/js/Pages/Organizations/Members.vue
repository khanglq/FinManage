<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ organization: Object, members: Array, roles: Array, invitations: Array, canMembers: Boolean, canInvitations: Boolean });
const { t } = useI18nText();
const base = `/organizations/${encodeURIComponent(props.organization.code)}`;
const invite = useForm({ email: '', role_id: '' });
const changes = ref({});
const pending = ref(null);
const failure = ref('');
function submitInvite() {
    invite.post(`${base}/invitations`, { preserveScroll: true, onSuccess: () => invite.reset() });
}
function changeRole(member) {
    failure.value = '';
    router.patch(`${base}/members/${member.id}`, { role_id: changes.value[member.id], version: member.version }, {
        preserveScroll: true, onError: (errors) => { failure.value = Object.values(errors)[0] || ''; },
    });
}
function confirmAction() {
    const action = pending.value;
    pending.value = null;
    failure.value = '';
    const options = { preserveScroll: true, onError: (errors) => { failure.value = Object.values(errors)[0] || ''; } };
    if (action.kind === 'member') router.delete(`${base}/members/${action.item.id}`, { ...options, data: { version: action.item.version } });
    if (action.kind === 'revoke') router.delete(`${base}/invitations/${action.item.id}`, { ...options, data: { version: action.item.version } });
}
function resend(item) {
    failure.value = '';
    router.post(`${base}/invitations/${item.id}/resend`, { version: item.version }, { preserveScroll: true, onError: (errors) => { failure.value = Object.values(errors)[0] || ''; } });
}
</script>

<template>
    <AuthenticatedLayout :title="t('organization_members', 'Thành viên tổ chức')" :subtitle="organization.name">
        <div v-if="failure" class="alert alert-danger" role="alert">{{ failure }}</div>
        <ContentCard v-if="canMembers" :title="t('organization_members', 'Thành viên tổ chức')">
            <div v-if="!members.length" class="text-muted">{{ t('no_members', 'Chưa có thành viên.') }}</div>
            <div v-for="member in members" :key="member.id" class="border-bottom py-3 d-flex flex-wrap align-items-center gap-2" :data-testid="`organization-member-${member.id}`">
                <div class="flex-grow-1"><strong>{{ member.name }}</strong><div class="text-muted small">{{ member.email }}</div><div class="text-muted small">{{ member.is_owner ? t('scope_role_organization_owner', 'Chủ tổ chức') : member.roles.map(role => role.display_name).join(', ') }}</div></div>
                <template v-if="member.can_edit">
                    <select v-model="changes[member.id]" class="form-select w-auto" :aria-label="t('role', 'Vai trò')" :data-testid="`organization-member-role-${member.id}`">
                        <option :value="undefined">{{ t('choose_role', 'Chọn vai trò') }}</option>
                        <option v-for="role in roles" :key="role.id" :value="role.id">{{ role.display_name }}</option>
                    </select>
                    <button type="button" class="btn btn-outline-primary" :disabled="!changes[member.id]" @click="changeRole(member)">{{ t('save', 'Lưu') }}</button>
                    <button type="button" class="btn btn-outline-danger" :data-testid="`organization-member-remove-${member.id}`" @click="pending = { kind: 'member', item: member }">{{ t('remove', 'Xóa') }}</button>
                </template>
                <span v-else class="text-muted small">{{ t('organization_member_protected', 'Không thể thay đổi') }}</span>
            </div>
        </ContentCard>
        <ContentCard v-if="canInvitations" :title="t('organization_invitations', 'Lời mời tham gia tổ chức')" class="mt-3">
            <form class="row g-2 align-items-end mb-3" data-testid="organization-invitation-form" @submit.prevent="submitInvite">
                <div class="col-md-5"><label class="form-label" for="org-invite-email">{{ t('email', 'Email') }}</label><input id="org-invite-email" v-model="invite.email" type="email" class="form-control" required><div v-if="invite.errors.email" class="text-danger small">{{ invite.errors.email }}</div></div>
                <div class="col-md-4"><label class="form-label" for="org-invite-role">{{ t('role', 'Vai trò') }}</label><select id="org-invite-role" v-model="invite.role_id" class="form-select" required><option value="">{{ t('choose_role', 'Chọn vai trò') }}</option><option v-for="role in roles" :key="role.id" :value="role.id">{{ role.display_name }}</option></select><div v-if="invite.errors.role_id" class="text-danger small">{{ invite.errors.role_id }}</div></div>
                <div class="col-md-3"><button type="submit" class="btn btn-primary" :disabled="invite.processing">{{ t('send_invitation', 'Gửi lời mời') }}</button></div>
            </form>
            <div v-if="!invitations.length" class="text-muted">{{ t('no_invitations', 'Chưa có lời mời.') }}</div>
            <div v-for="item in invitations" :key="item.id" class="border-bottom py-3 d-flex flex-wrap align-items-center gap-2" :data-testid="`organization-invitation-${item.id}`">
                <div class="flex-grow-1"><strong>{{ item.email }}</strong><div class="text-muted small">{{ item.role }} · {{ t(`invitation_status_${item.status}`, item.status) }}</div></div>
                <template v-if="item.can_manage"><button type="button" class="btn btn-outline-primary" @click="resend(item)">{{ t('project_invitation_resend_action', 'Gửi lại') }}</button><button type="button" class="btn btn-outline-danger" @click="pending = { kind: 'revoke', item }">{{ t('project_invitation_revoke_action', 'Thu hồi') }}</button></template>
            </div>
        </ContentCard>
        <ConfirmDialog :show="Boolean(pending)" :message="pending?.kind === 'member' ? t('organization_remove_member_confirm', 'Xóa thành viên khỏi tổ chức?') : t('organization_revoke_invitation_confirm', 'Thu hồi lời mời này?')" :confirm-text="t('confirm', 'Xác nhận')" tone="danger" @cancel="pending = null" @confirm="confirmAction" />
    </AuthenticatedLayout>
</template>
