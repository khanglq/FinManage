<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { MailPlus, Pencil, Trash2, Users } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ProjectReadOnlyNotice from '../../Components/Projects/ProjectReadOnlyNotice.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import { useI18nText } from '../../i18n';
import { builtinRoleLabel } from '../../i18n/builtinRoleLabel';
import { formatScopeInstant } from '../../composables/scopeDate.js';

const props = defineProps({
    project: { type: Object, required: true },
    roles: { type: Array, default: () => [] },
    members: { type: Array, default: () => [] },
    invitations: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const page = usePage();
const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectWritable = useProjectWritable(() => props.project);
const editingMember = ref(null);
const showFormModal = ref(false);
const pendingDelete = ref(null);
const pendingRevoke = ref(null);
const form = useForm({
    email: '',
    role_id: null,
});
const roleOptions = computed(() => props.roles.map((role) => ({
    value: role.id,
    label: builtinRoleLabel(role.name, role.display_name, t),
})));
const managerCount = computed(() => props.members.filter((member) => member.is_project_manager).length);

function resetEditor() {
    editingMember.value = null;
    form.reset();
    form.clearErrors();
}

function openCreate() {
    resetEditor();
    form.role_id = roleOptions.value[0]?.value || null;
    showFormModal.value = true;
}

function edit(member) {
    editingMember.value = member;
    form.email = member.email;
    form.role_id = member.role_id;
    form.clearErrors();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingMember.value) {
        form.patch(`${basePath.value}/members/${editingMember.value.id}`, options);
        return;
    }

    form.post(`${basePath.value}/members`, options);
}

function requestDelete(member) {
    pendingDelete.value = member;
}

function confirmDelete() {
    const member = pendingDelete.value;
    pendingDelete.value = null;

    if (member) {
        router.delete(`${basePath.value}/members/${member.id}`, { preserveScroll: true });
    }
}

function resendInvitation(invitation) {
    router.post(`${basePath.value}/invitations/${invitation.id}/resend`, { version: invitation.management_version }, { preserveScroll: true });
}

function confirmRevokeInvitation() {
    const invitation = pendingRevoke.value;
    pendingRevoke.value = null;
    if (invitation) {
        router.post(`${basePath.value}/invitations/${invitation.id}/revoke`, { version: invitation.management_version }, { preserveScroll: true });
    }
}
useQuickCreate('invite', ['1'], () => { if (projectWritable.value) openCreate(); });
</script>

<template>
    <AuthenticatedLayout :title="t('project_members', 'Thành viên project')" :subtitle="project.name">
        <ProjectReadOnlyNotice :project="project" />
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('members', 'Thành viên')" :value="members.length" tone="info" :icon="Users" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('project_managers', 'Quản lý project')" :value="managerCount" tone="success" :icon="Users" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('project_roles', 'Vai trò project')" :value="roles.length" tone="neutral" :icon="Users" :money="false" />
            </div>
        </div>

        <ContentCard :title="t('members', 'Thành viên')" :subtitle="t('project_members_subtitle', 'Quản lý các thành viên đã chấp nhận lời mời tham gia dự án')" flush>
            <DataTableShell :empty="members.length === 0" data-testid="project-member-table">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <AppButton v-if="projectWritable" type="button" data-testid="project-member-add-action" :disabled="roles.length === 0" @click="openCreate">
                                <MailPlus :size="15" />
                                {{ t('invite_member', 'Mời thành viên') }}
                            </AppButton>
                        </template>
                    </TableToolbar>
                </template>
                <thead>
                    <tr>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('email', 'Email') }}</th>
                        <th>{{ t('roles', 'Vai trò') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="member in members" :key="member.id" :data-testid="`project-member-row-${member.id}`">
                        <td class="fw-semibold">{{ member.name }}</td>
                        <td>{{ member.email }}</td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                <StatusBadge v-for="role in member.roles" :key="role.id" :tone="role.is_project_manager ? 'success' : 'info'">
                                    {{ builtinRoleLabel(role.name, role.display_name, t) }}
                                </StatusBadge>
                            </div>
                        </td>
                        <td>
                            <StatusBadge :tone="member.status === 'active' ? 'success' : 'neutral'">{{ t('status_' + member.status, member.status) }}</StatusBadge>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <IconButton v-if="projectWritable" variant="outline-primary" :title="t('edit', 'Sửa')" :data-testid="`project-member-edit-${member.id}`" @click="edit(member)">
                                    <Pencil :size="15" />
                                </IconButton>
                                <IconButton v-if="projectWritable" variant="outline-danger" :title="t('remove', 'Xóa')" :data-testid="`project-member-delete-${member.id}`" @click="requestDelete(member)">
                                    <Trash2 :size="15" />
                                </IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_project_members', 'Chưa có thành viên project')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <ContentCard class="mt-3" :title="t('project_invitations', 'Lời mời tham gia dự án')" flush>
            <div v-if="page.props.errors?.invitation || (!showFormModal && page.props.errors?.role_id)" class="alert alert-danger m-3" role="alert">{{ page.props.errors.invitation || page.props.errors.role_id }}</div>
            <div v-if="invitations.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="project-invitation-table">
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
                        <tr v-for="invitation in invitations" :key="invitation.id" :data-testid="`project-invitation-row-${invitation.id}`">
                            <td>{{ invitation.email }}</td>
                            <td>{{ builtinRoleLabel(invitation.role_key, invitation.role_name, t) }}</td>
                            <td>
                                <StatusBadge :tone="invitation.status === 'pending' ? 'warning' : invitation.status === 'accepted' ? 'success' : 'neutral'">
                                    {{ t('status_' + invitation.status, invitation.status) }}
                                </StatusBadge>
                            </td>
                            <td>{{ formatScopeInstant(invitation.expires_at, page.props.activeScope, page.props.app?.language === 'en' ? 'en-US' : 'vi-VN') }}</td>
                            <td class="text-end">
                                <div v-if="projectWritable && invitation.status === 'pending'" class="d-inline-flex flex-wrap gap-1">
                                    <button type="button" class="btn btn-sm btn-outline-primary" :data-testid="`project-invitation-resend-${invitation.id}`" @click="resendInvitation(invitation)">{{ t('project_invitation_resend_action', 'Gửi lại') }}</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger" :data-testid="`project-invitation-revoke-${invitation.id}`" @click="pendingRevoke = invitation">{{ t('project_invitation_revoke_action', 'Thu hồi') }}</button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_project_invitations', 'Chưa có lời mời tham gia dự án')" />
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="editingMember ? t('edit_member_role', 'Sửa vai trò thành viên') : t('invite_member', 'Mời thành viên')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingMember ? t('update', 'Cập nhật') : t('send_invitation', 'Gửi lời mời')"
            testid="project-member-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="project-member-email" :label="t('email', 'Email')" :error="form.errors.email" required>
                <input id="project-member-email" v-model="form.email" class="form-control" type="email" :disabled="Boolean(editingMember)" placeholder="name@example.com">
            </FormField>
            <FormField id="project-member-role" :label="t('role_display_name', 'Tên vai trò')" :error="form.errors.role_id" required>
                <AppSelect id="project-member-role" v-model="form.role_id" :options="roleOptions" :placeholder="t('select_role', 'Chọn vai trò')" searchable testid="project-member-role-select" />
            </FormField>
            <div v-if="form.errors.member" class="alert alert-danger mb-0">{{ form.errors.member }}</div>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingDelete)"
            :message="pendingDelete ? t('confirm_remove_member', 'Xóa thành viên :name khỏi project?').replace(':name', pendingDelete.name) : ''"
            :confirm-text="t('remove', 'Xóa')"
            tone="danger"
            @cancel="pendingDelete = null"
            @confirm="confirmDelete"
        />
        <ConfirmDialog
            :show="Boolean(pendingRevoke)"
            :message="pendingRevoke ? t('project_invitation_revoke_confirm', 'Thu hồi lời mời gửi tới &quot;:email&quot;?').replace(':email', pendingRevoke.email) : ''"
            :confirm-text="t('project_invitation_revoke_action', 'Thu hồi')"
            tone="danger"
            @cancel="pendingRevoke = null"
            @confirm="confirmRevokeInvitation"
        />
    </AuthenticatedLayout>
</template>
