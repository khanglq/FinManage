<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import { useI18nText } from '../../i18n';

defineProps({ users: Array, roles: Array });
const { t } = useI18nText();
const statusOptions = computed(() => [
    { value: 'active', label: t('active_status', 'Hoạt động') },
    { value: 'inactive', label: t('inactive_status', 'Ngừng hoạt động') },
]);

const editingId = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const editingMemberships = ref([]);
const form = useForm({
    name: '',
    email: '',
    phone: '',
    status: 'active',
    password: '',
    roles: [],
});

function resetEditor() {
    editingId.value = null;
    editingMemberships.value = [];
    form.reset();
    form.clearErrors();
}

function openCreate() {
    resetEditor();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingId.value) {
        form.patch(`/settings/users/${editingId.value}`, options);
        return;
    }

    form.post('/settings/users', options);
}

function edit(user) {
    editingId.value = user.id;
    editingMemberships.value = user.workspace_memberships || [];
    form.name = user.name;
    form.email = user.email;
    form.phone = user.phone || '';
    form.status = user.status;
    form.password = '';
    form.roles = user.roles.map((role) => role.id);
    showFormModal.value = true;
}

function destroyUser(user) {
    pendingConfirmation.value = {
        message: t('confirm_hide_user', 'Ẩn người dùng ":name"?').replace(':name', user.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`/settings/users/${user.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
</script>

<template>
    <AuthenticatedLayout :title="t('users_manage', 'Quản lý người dùng')" :subtitle="t('users_subtitle', 'Quản trị tài khoản đăng nhập và vai trò trong hệ thống')">
        <ContentCard :title="t('users', 'Người dùng')" :subtitle="t('users_card_subtitle', 'Quản lý trạng thái đăng nhập và vai trò')" flush>
            <DataTableShell :empty="users.length === 0">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <AppButton type="button" data-testid="user-add-action" @click="openCreate">
                                <Plus :size="15" />
                                {{ t('add_user', 'Thêm người dùng') }}
                            </AppButton>
                        </template>
                    </TableToolbar>
                </template>

                <thead>
                    <tr>
                        <th>{{ t('user', 'Người dùng') }}</th>
                        <th>{{ t('phone', 'Điện thoại') }}</th>
                        <th>{{ t('system_roles', 'Vai trò hệ thống') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="user in users" :key="user.id">
                        <td>
                            <div class="fw-semibold">{{ user.name }}</div>
                            <div class="small text-muted">{{ user.email }}</div>
                        </td>
                        <td>{{ user.phone || '—' }}</td>
                        <td>
                            <span v-for="role in user.system_roles" :key="role.id" class="badge bg-light text-dark me-1">{{ role.display_name || role.name }}</span>
                        </td>
                        <td>
                            <StatusBadge :tone="user.status === 'active' ? 'success' : 'neutral'">
                                {{ user.status === 'active' ? t('active_status', 'Hoạt động') : t('inactive_status', 'Ngừng hoạt động') }}
                            </StatusBadge>
                        </td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <button class="btn btn-sm btn-outline-primary" type="button" :title="t('edit', 'Sửa')" @click="edit(user)">
                                    <Pencil :size="15" />
                                </button>
                                <button class="btn btn-sm btn-outline-danger" type="button" :title="t('hide', 'Ẩn')" @click="destroyUser(user)">
                                    <Trash2 :size="15" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="editingId ? t('edit_user', 'Sửa người dùng') : t('add_user', 'Thêm người dùng')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('create_user', 'Tạo người dùng')"
            testid="user-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="user-name" :label="t('full_name', 'Họ tên')" :error="form.errors.name" required>
                <input id="user-name" v-model="form.name" class="form-control" :placeholder="t('full_name', 'Họ tên')">
            </FormField>
            <FormField id="user-email" :label="t('email')" :error="form.errors.email" required>
                <input id="user-email" v-model="form.email" class="form-control" type="email" :placeholder="t('email')">
            </FormField>
            <FormField id="user-phone" :label="t('phone', 'Số điện thoại')" :error="form.errors.phone">
                <input id="user-phone" v-model="form.phone" class="form-control" :placeholder="t('phone', 'Số điện thoại')">
            </FormField>
            <FormField id="user-status" :label="t('status', 'Trạng thái')" :error="form.errors.status">
                <AppSelect
                    id="user-status"
                    v-model="form.status"
                    :options="statusOptions"
                    :placeholder="t('status', 'Trạng thái')"
                    testid="user-status-select"
                />
            </FormField>
            <FormField id="user-password" :label="t('password', 'Mật khẩu')" :error="form.errors.password" :required="!editingId">
                <input id="user-password" v-model="form.password" class="form-control" type="password" :placeholder="editingId ? t('new_password_keep_blank', 'Mật khẩu mới (để trống nếu giữ nguyên)') : t('password', 'Mật khẩu')">
            </FormField>
            <fieldset>
                <legend class="form-label small mb-2">{{ t('system_roles', 'System roles') }}</legend>
                <label v-for="role in roles" :key="role.id" class="form-check">
                    <input v-model="form.roles" class="form-check-input" type="checkbox" :value="role.id" :aria-label="role.name" :disabled="role.can_assign === false && !form.roles.includes(role.id)">
                    <span class="form-check-label">{{ role.name }}</span>
                    <small v-if="role.can_assign === false" class="d-block text-muted">{{ t('role_delegation_exceeds_permissions', 'You cannot grant permissions outside your own access.') }}</small>
                </label>
                <div v-if="form.errors.roles" class="invalid-feedback d-block">{{ form.errors.roles }}</div>
            </fieldset>
            <section v-if="editingId" aria-labelledby="user-workspace-memberships-label" class="mt-3">
                <h3 id="user-workspace-memberships-label" class="h6">{{ t('workspace_memberships', 'Workspace memberships') }}</h3>
                <p class="text-muted small">{{ t('workspace_memberships_scope_help', 'Only workspaces you can access are shown. Manage their roles in each workspace.') }}</p>
                <p v-if="!editingMemberships.length" class="text-muted small">{{ t('workspace_memberships_empty', 'No visible workspace memberships.') }}</p>
                <ul v-else class="list-group" data-testid="user-workspace-memberships">
                    <li v-for="membership in editingMemberships" :key="membership.scope_id" class="list-group-item">
                        <strong>{{ membership.name }}</strong> <span class="text-muted">({{ membership.code }})</span>
                        <div class="small">{{ t('workspace_type_' + membership.type, membership.type) }} · {{ t('status_' + membership.membership_status, membership.membership_status) }} · {{ t('workspace_status', 'Workspace status') }}: {{ t('status_' + membership.scope_status, membership.scope_status) }}</div>
                        <div v-if="membership.roles.length" class="small">{{ membership.roles.map(role => role.display_name || role.name).join(', ') }}</div>
                        <div v-else class="small text-muted">{{ t('workspace_no_assigned_role', 'No assigned role') }}</div>
                    </li>
                </ul>
            </section>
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
