<script setup>
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, ShieldCheck, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import PermissionMatrix from '../../Components/Auth/PermissionMatrix.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    roles: { type: Array, default: () => [] },
    permissionGroups: { type: Array, default: () => [] },
    categoryTree: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const editingId = ref(null);
const showFormModal = ref(false);
const pendingDelete = ref(null);
const form = useForm({
    name: '',
    display_name: '',
    description: '',
    permissions: [],
    category_scope: [],
});

function resetEditor() {
    editingId.value = null;
    form.reset();
    form.clearErrors();
}

function openCreate() {
    resetEditor();
    showFormModal.value = true;
}

function edit(role) {
    editingId.value = role.id;
    form.name = role.name;
    form.display_name = role.display_name;
    form.description = role.description || '';
    form.permissions = [...role.permissions];
    form.category_scope = role.category_scope.map((node) => ({ ...node }));
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };
    editingId.value
        ? form.patch(`/settings/roles/${editingId.value}`, options)
        : form.post('/settings/roles', options);
}

function requestDelete(role) {
    pendingDelete.value = role;
}

function confirmDelete() {
    const role = pendingDelete.value;
    pendingDelete.value = null;
    if (role) {
        router.delete(`/settings/roles/${role.id}`, { preserveScroll: true });
    }
}
</script>

<template>
    <AuthenticatedLayout :title="t('roles_manage')" :subtitle="t('roles_subtitle')">
        <ContentCard :title="t('roles')" :subtitle="t('roles_card_subtitle')" flush>
            <DataTableShell :empty="roles.length === 0">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <AppButton type="button" data-testid="role-add-action" @click="openCreate">
                                <Plus :size="15" />
                                {{ t('add_role') }}
                            </AppButton>
                        </template>
                    </TableToolbar>
                </template>
                <thead>
                    <tr>
                        <th>{{ t('role_display_name') }}</th>
                        <th>{{ t('role_permissions') }}</th>
                        <th>{{ t('role_category_scope') }}</th>
                        <th class="text-end">{{ t('actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="role in roles" :key="role.id">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <ShieldCheck :size="17" />
                                <div>
                                    <div class="fw-semibold">{{ role.display_name }}</div>
                                    <div class="small text-muted">{{ role.name }}</div>
                                </div>
                                <StatusBadge v-if="role.is_system" tone="neutral">{{ t('role_system') }}</StatusBadge>
                            </div>
                        </td>
                        <td>{{ role.permissions.length }}</td>
                        <td>{{ role.category_scope.length }}</td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <IconButton variant="outline-primary" :title="t('edit_role')" @click="edit(role)">
                                    <Pencil :size="15" />
                                </IconButton>
                                <IconButton v-if="!role.is_system" variant="outline-danger" :title="t('delete_role')" @click="requestDelete(role)">
                                    <Trash2 :size="15" />
                                </IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="editingId ? t('edit_role') : t('add_role')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('save_role') : t('create_role')"
            size="xl"
            testid="role-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="role-name" :label="t('role_name')" :error="form.errors.name" required>
                        <input id="role-name" v-model="form.name" class="form-control" :placeholder="t('role_name')">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="role-display-name" :label="t('role_display_name')" :error="form.errors.display_name" required>
                        <input id="role-display-name" v-model="form.display_name" class="form-control" :placeholder="t('role_display_name')">
                    </FormField>
                </div>
            </div>
            <FormField id="role-description" :label="t('role_description')" :error="form.errors.description">
                <textarea id="role-description" v-model="form.description" class="form-control" rows="2" :placeholder="t('role_description')" />
            </FormField>
            <div v-if="form.errors.role" class="alert alert-danger mb-0">{{ form.errors.role }}</div>
            <div class="row g-3">
                <div class="col-12">
                    <h3 class="form-section-title">{{ t('permission_matrix') }}</h3>
                    <PermissionMatrix v-model="form.permissions" :groups="permissionGroups" />
                    <div v-if="form.errors.permissions" class="invalid-feedback d-block">{{ form.errors.permissions }}</div>
                </div>
            </div>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingDelete)"
            :message="pendingDelete ? t('confirm_delete_role').replace(':name', pendingDelete.display_name) : ''"
            :confirm-text="t('delete_role')"
            tone="danger"
            @cancel="pendingDelete = null"
            @confirm="confirmDelete"
        />
    </AuthenticatedLayout>
</template>
