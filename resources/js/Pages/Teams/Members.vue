<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { MailPlus, RefreshCw, ShieldCheck, Trash2, UserMinus, UserRoundCog } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { formatScopeInstant } from '../../composables/scopeDate.js';

const props = defineProps({
    team: { type: Object, required: true },
    members: { type: Array, default: () => [] },
    invitations: { type: Array, default: () => [] },
    can_manage_invitations: { type: Boolean, default: false },
    assignable_roles: { type: Array, default: () => [] },
});

const { t } = useI18nText();
const { can } = usePermissions();
const page = usePage();
const showInviteModal = ref(false);
const pendingConfirmation = ref(null);
const roleMember = ref(null);
const roleForm = useForm({ old_role_id: '', new_role_id: '', version: '' });
const form = useForm({
    email: '',
    role_key: 'team-member',
});
const roleOptions = computed(() => [
    { value: 'team-member', label: t('team_member_role', 'Thành viên') },
    { value: 'team-treasurer', label: t('team_treasurer_role', 'Thủ quỹ') },
    { value: 'team-admin', label: t('team_admin_role', 'Quản trị viên') },
]);

function openInvite() {
    form.reset();
    form.role_key = 'team-member';
    form.clearErrors();
    showInviteModal.value = true;
}

function closeInvite() {
    showInviteModal.value = false;
    form.reset();
    form.clearErrors();
}

function submitInvite() {
    form.post(`/teams/${encodeURIComponent(props.team.code)}/invitations`, {
        preserveScroll: true,
        onSuccess: closeInvite,
    });
}

function resend(invitation) {
    router.post(`/teams/${encodeURIComponent(props.team.code)}/invitations/${invitation.id}/resend`, { version: invitation.management_version }, { preserveScroll: true });
}

function revoke(invitation) {
    pendingConfirmation.value = {
        message: t('confirm_revoke_team_invitation', 'Thu hồi lời mời gửi tới ":email"?').replace(':email', invitation.email),
        confirmText: t('revoke', 'Thu hồi'),
        action: () => router.delete(`/teams/${encodeURIComponent(props.team.code)}/invitations/${invitation.id}`, { data: { version: invitation.management_version }, preserveScroll: true }),
    };
}

function removeMember(member) {
    pendingConfirmation.value = {
        message: t('confirm_remove_team_member', 'Xóa ":name" khỏi đội nhóm?').replace(':name', member.name || member.email),
        confirmText: t('remove', 'Xóa'),
        action: () => router.delete(`/teams/${encodeURIComponent(props.team.code)}/members/${member.user_id}`, { preserveScroll: true }),
    };
}

function roleName(role) {
    const names = {
        'team-owner': t('scope_role_team_owner', 'Chủ đội nhóm'),
        'team-member': t('team_member_role', 'Thành viên'),
        'team-treasurer': t('team_treasurer_role', 'Thủ quỹ'),
        'team-admin': t('team_admin_role', 'Quản trị viên'),
    };
    return names[role.name] || role.display_name || role.name;
}

function openRoleChange(member) {
    roleForm.reset();
    roleForm.clearErrors();
    roleMember.value = member;
    roleForm.version = member.role_version;
    if (member.editable_role_ids.length === 1) roleForm.old_role_id = member.editable_role_ids[0];
}

function closeRoleChange() {
    roleMember.value = null;
    roleForm.reset();
    roleForm.clearErrors();
}

function submitRoleChange() {
    roleForm.patch(`/teams/${encodeURIComponent(props.team.code)}/members/${roleMember.value.user_id}/role`, {
        preserveScroll: true,
        onSuccess: closeRoleChange,
    });
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('invite', ['1'], () => { if (props.can_manage_invitations) openInvite(); });
</script>

<template>
    <AuthenticatedLayout :title="t('team_members', 'Thành viên đội nhóm')" :subtitle="team.name">
        <template #actions>
            <Link v-if="can('teams.members.manage')" class="btn btn-outline-primary d-inline-flex align-items-center gap-2" :href="`/teams/${encodeURIComponent(team.code)}/category-permissions`" data-testid="team-category-permissions-link">
                <ShieldCheck :size="16" />
                {{ t('team_category_permissions', 'Quyền hạng mục') }}
            </Link>
            <button v-if="can_manage_invitations" class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-invite-action" @click="openInvite">
                <MailPlus :size="16" />
                {{ t('invite_member', 'Mời thành viên') }}
            </button>
        </template>

        <ContentCard :title="t('active_team_members', 'Thành viên')" flush>
            <div v-if="members.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-member-table">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('email', 'Email') }}</th>
                            <th>{{ t('role', 'Vai trò') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="member in members" :key="member.id">
                            <td>{{ member.name }}</td>
                            <td>{{ member.email }}</td>
                            <td>{{ member.roles?.map(roleName).join(', ') || '—' }}</td>
                            <td><StatusBadge :tone="member.status === 'active' ? 'success' : 'neutral'">{{ t('status_' + member.status, member.status) }}</StatusBadge></td>
                            <td class="text-end">
                                <button v-if="member.can_edit_role" class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('edit_member_role', 'Sửa vai trò thành viên')" :aria-label="t('edit_member_role', 'Sửa vai trò thành viên')" :data-testid="`team-edit-member-role-${member.user_id}`" @click="openRoleChange(member)">
                                    <UserRoundCog :size="15" />
                                </button>
                                <button v-if="page.props.activeScope?.writable !== false && can('teams.members.manage') && member.status === 'active' && !member.is_owner" class="btn btn-sm btn-outline-danger" type="button" :title="t('remove', 'Xóa')" @click="removeMember(member)">
                                    <UserMinus :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_team_members', 'Chưa có thành viên')" />
        </ContentCard>

        <ContentCard class="mt-3" :title="t('team_invitations', 'Lời mời tham gia')" flush>
            <div v-if="page.props.errors?.invitation || (!showInviteModal && page.props.errors?.role_key)" class="alert alert-danger m-3" role="alert">{{ page.props.errors.invitation || page.props.errors.role_key }}</div>
            <div v-if="invitations.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-invitation-table">
                    <thead>
                        <tr>
                            <th>{{ t('email', 'Email') }}</th>
                            <th>{{ t('role', 'Vai trò') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th>{{ t('expires_at', 'Hết hạn') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="invitation in invitations" :key="invitation.id">
                            <td>{{ invitation.email }}</td>
                            <td>{{ roleOptions.find((role) => role.value === invitation.role_key)?.label || invitation.role_key }}</td>
                            <td><StatusBadge :tone="invitation.status === 'pending' ? 'warning' : 'neutral'">{{ t('status_' + invitation.status, invitation.status) }}</StatusBadge></td>
                            <td>{{ formatScopeInstant(invitation.expires_at, page.props.activeScope, page.props.app?.language === 'en' ? 'en-US' : 'vi-VN') }}</td>
                            <td class="text-end">
                                <template v-if="invitation.status === 'pending' && can_manage_invitations">
                                    <button class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('resend', 'Gửi lại')" @click="resend(invitation)">
                                        <RefreshCw :size="15" />
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger" type="button" :title="t('revoke', 'Thu hồi')" @click="revoke(invitation)">
                                        <Trash2 :size="15" />
                                    </button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_team_invitations', 'Chưa có lời mời')" />
        </ContentCard>

        <FormModalShell
            :show="showInviteModal"
            :title="t('invite_member', 'Mời thành viên')"
            :guard-form="form" :processing="form.processing"
            :submit-text="t('send_invitation', 'Gửi lời mời')"
            testid="team-invite-modal"
            @close="closeInvite"
            @submit="submitInvite"
        >
            <FormField id="team-invite-email" :label="t('email', 'Email')" :error="form.errors.email" required>
                <input id="team-invite-email" v-model="form.email" class="form-control" type="email" data-testid="team-invite-email">
            </FormField>
            <FormField id="team-invite-role" :label="t('role', 'Vai trò')" :error="form.errors.role_key">
                <AppSelect id="team-invite-role" v-model="form.role_key" :options="roleOptions" testid="team-invite-role-select" />
            </FormField>
        </FormModalShell>

        <FormModalShell :show="Boolean(roleMember)" :title="t('edit_member_role', 'Sửa vai trò thành viên')"
            :guard-form="roleForm" :processing="roleForm.processing" :submit-text="t('save', 'Lưu')"
            testid="team-member-role-modal" @close="closeRoleChange" @submit="submitRoleChange">
            <p>{{ roleMember?.name }} · {{ roleMember?.email }}</p>
            <p class="text-muted small">{{ t('team_change_one_role_help', 'Chỉ vai trò được chọn thay đổi; các vai trò khác được giữ nguyên.') }}</p>
            <div v-if="roleForm.errors.member || roleForm.errors.role || roleForm.errors.role_key" class="alert alert-danger" role="alert">
                {{ roleForm.errors.member || roleForm.errors.role || roleForm.errors.role_key }}
            </div>
            <FormField id="team-member-old-role" :label="t('team_current_role', 'Vai trò cần đổi')" :error="roleForm.errors.old_role_id" required>
                <select id="team-member-old-role" v-model.number="roleForm.old_role_id" class="form-select" required data-testid="team-member-old-role">
                    <option value="">{{ t('choose_role', 'Chọn vai trò') }}</option>
                    <option v-for="role in roleMember?.roles.filter(item => roleMember.editable_role_ids.includes(item.id)) || []" :key="role.id" :value="role.id">{{ roleName(role) }}</option>
                </select>
            </FormField>
            <FormField id="team-member-new-role" :label="t('team_new_role', 'Vai trò mới')" :error="roleForm.errors.new_role_id" required>
                <select id="team-member-new-role" v-model.number="roleForm.new_role_id" class="form-select" required data-testid="team-member-new-role">
                    <option value="">{{ t('choose_role', 'Chọn vai trò') }}</option>
                    <option v-for="role in assignable_roles.filter(item => !roleMember?.roles.some(assigned => assigned.id === item.id))" :key="role.id" :value="role.id">{{ roleName(role) }}</option>
                </select>
            </FormField>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
    </AuthenticatedLayout>
</template>
