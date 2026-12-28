<script setup>
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, ShieldCheck, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ProjectReadOnlyNotice from '../../Components/Projects/ProjectReadOnlyNotice.vue';
import CategoryScopeTree from '../../Components/Auth/CategoryScopeTree.vue';
import PermissionMatrix from '../../Components/Auth/PermissionMatrix.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import { useI18nText } from '../../i18n';
import { builtinRoleLabel } from '../../i18n/builtinRoleLabel';

const props = defineProps({
    project: { type: Object, required: true },
    roles: { type: Array, default: () => [] },
    permissionGroups: { type: Array, default: () => [] },
    categoryTree: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectWritable = useProjectWritable(() => props.project);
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

// A stored parent grant includes all descendants even when only the parent is persisted.
function expandedScope(nodes) {
    const selected = new Map(nodes.map((node) => [`${node.type}:${node.id}`, { type: node.type, id: Number(node.id) }]));
    props.categoryTree.forEach((category) => {
        const children = category.sub_categories || [];
        if (selected.has(`category:${category.id}`)) {
            children.forEach((node) => selected.set(`sub_category:${node.id}`, { type: 'sub_category', id: Number(node.id) }));
        }
        let changed = true;
        while (changed) {
            changed = false;
            children.forEach((node) => {
                const key = `sub_category:${node.id}`;
                if (node.parent_id && selected.has(`sub_category:${node.parent_id}`) && !selected.has(key)) {
                    selected.set(key, { type: 'sub_category', id: Number(node.id) });
                    changed = true;
                }
            });
        }
    });
    return [...selected.values()];
}

function edit(role) {
    if (role.can_edit === false) return;
    editingId.value = role.id;
    form.name = role.name;
    form.display_name = role.display_name;
    form.description = role.description || '';
    form.permissions = [...role.permissions];
    form.category_scope = expandedScope(role.category_scope);
    form.clearErrors();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingId.value) {
        form.patch(`${basePath.value}/roles/${editingId.value}`, options);
        return;
    }

    form.post(`${basePath.value}/roles`, options);
}

function requestDelete(role) {
    if (role.can_edit === false) return;
    pendingDelete.value = role;
}

function confirmDelete() {
    const role = pendingDelete.value;
    pendingDelete.value = null;

    if (role) {
        router.delete(`${basePath.value}/roles/${role.id}`, { preserveScroll: true });
    }
}
</script>

<template>
    <AuthenticatedLayout :title="t('project_roles', 'Vai trò project')" :subtitle="project.name">
        <ProjectReadOnlyNotice :project="project" />
        <ContentCard :title="t('roles', 'Vai trò')" :subtitle="t('project_roles_subtitle', 'Quản lý permission và category scope riêng trong project')" flush>
            <DataTableShell :empty="roles.length === 0" data-testid="project-role-table">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <AppButton v-if="projectWritable" type="button" data-testid="project-role-add-action" @click="openCreate">
                                <Plus :size="15" />
                                {{ t('add_role', 'Thêm vai trò') }}
                            </AppButton>
                        </template>
                    </TableToolbar>
                </template>
                <thead>
                    <tr>
                        <th>{{ t('role_display_name', 'Tên vai trò') }}</th>
                        <th>{{ t('role_permissions', 'Quyền') }}</th>
                        <th>{{ t('role_category_scope', 'Category scope') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="role in roles" :key="role.id" :data-testid="`project-role-row-${role.id}`">
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <ShieldCheck :size="17" />
                                <div>
                                    <div class="fw-semibold">{{ builtinRoleLabel(role.name, role.display_name, t) }}</div>
                                    <div class="small text-muted">{{ role.name }}</div>
                                </div>
                            </div>
                        </td>
                        <td>{{ role.permissions.length }}</td>
                        <td>{{ role.category_scope.length }}</td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <IconButton v-if="projectWritable" variant="outline-primary" :disabled="role.can_edit === false" :title="role.can_edit === false ? t('project_role_read_only', 'Vai trò đang dùng hoặc có hạng mục ngoài phạm vi của bạn') : t('edit_role', 'Sửa vai trò')" :data-testid="`project-role-edit-${role.id}`" @click="edit(role)">
                                    <Pencil :size="15" />
                                </IconButton>
                                <IconButton v-if="projectWritable" variant="outline-danger" :disabled="role.can_edit === false" :title="role.can_edit === false ? t('project_role_read_only', 'Vai trò đang dùng hoặc có hạng mục ngoài phạm vi của bạn') : t('delete_role', 'Xóa vai trò')" :data-testid="`project-role-delete-${role.id}`" @click="requestDelete(role)">
                                    <Trash2 :size="15" />
                                </IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('no_roles', 'Chưa có vai trò.')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="editingId ? t('edit_role', 'Sửa vai trò') : t('add_role', 'Thêm vai trò')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('save_role', 'Lưu vai trò') : t('create_role', 'Tạo vai trò')"
            size="xl"
            testid="project-role-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="project-role-name" :label="t('role_name', 'Mã vai trò')" :error="form.errors.name" required>
                        <input id="project-role-name" v-model="form.name" class="form-control" :placeholder="t('role_name', 'Mã vai trò')">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="project-role-display-name" :label="t('role_display_name', 'Tên vai trò')" :error="form.errors.display_name" required>
                        <input id="project-role-display-name" v-model="form.display_name" class="form-control" :placeholder="t('role_display_name', 'Tên vai trò')">
                    </FormField>
                </div>
            </div>
            <FormField id="project-role-description" :label="t('role_description', 'Mô tả vai trò')" :error="form.errors.description">
                <textarea id="project-role-description" v-model="form.description" class="form-control" rows="2" :placeholder="t('role_description', 'Mô tả vai trò')" />
            </FormField>
            <div v-if="form.errors.role" class="alert alert-danger mb-0">{{ form.errors.role }}</div>
            <div class="row g-3">
                <div class="col-lg-7">
                    <h3 class="form-section-title">{{ t('permission_matrix', 'Permission matrix') }}</h3>
                    <p class="text-muted small">{{ t('project_report_permissions_help') }}</p>
                    <PermissionMatrix v-model="form.permissions" :groups="permissionGroups" />
                    <div v-if="form.errors.permissions" class="invalid-feedback d-block">{{ form.errors.permissions }}</div>
                </div>
                <div class="col-lg-5">
                    <h3 class="form-section-title">{{ t('category_scope', 'Category scope') }}</h3>
                    <CategoryScopeTree v-model="form.category_scope" :categories="categoryTree" />
                    <div v-if="form.errors.category_scope" class="invalid-feedback d-block">{{ form.errors.category_scope }}</div>
                </div>
            </div>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingDelete)"
            :message="pendingDelete ? t('confirm_delete_role', 'Xóa vai trò :name?').replace(':name', pendingDelete.display_name) : ''"
            :confirm-text="t('delete_role', 'Xóa vai trò')"
            tone="danger"
            @cancel="pendingDelete = null"
            @confirm="confirmDelete"
        />
    </AuthenticatedLayout>
</template>
