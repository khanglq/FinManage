<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm } from '@inertiajs/vue3';
import { FolderPlus, Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ProjectReadOnlyNotice from '../../Components/Projects/ProjectReadOnlyNotice.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import SubCategoryTreeNode from '../../Components/Categories/SubCategoryTreeNode.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    project: { type: Object, required: true },
    categories: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const { can } = usePermissions();

const editingCategoryId = ref(null);
const editingSubCategoryId = ref(null);
const showCategoryModal = ref(false);
const showSubCategoryModal = ref(false);
const pendingConfirmation = ref(null);
const categoryForm = useForm({
    name: '',
    type: 'expense',
    description: '',
    color: '#2563eb',
    icon: '',
    is_active: true,
});
const subForm = useForm({
    category_id: '',
    parent_id: '',
    name: '',
    description: '',
    color: '#2563eb',
    icon: '',
    is_active: true,
});

const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectWritable = useProjectWritable(() => props.project);
const incomeCategories = computed(() => props.categories.filter((category) => category.type === 'income'));
const expenseCategories = computed(() => props.categories.filter((category) => category.type === 'expense'));
const categoryTypeOptions = computed(() => [
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
]);
const parentCategoryOptions = computed(() => [
    { value: '', label: t('select_category', 'Chọn hạng mục') },
    ...props.categories.map((category) => ({
        value: String(category.id),
        label: `${category.type === 'income' ? t('income', 'Thu') : t('expense', 'Chi')} / ${category.name}`,
    })),
]);
const parentSubCategoryOptions = computed(() => {
    const selectedCategory = props.categories.find((category) => String(category.id) === String(subForm.category_id));
    const editingNode = selectedCategory?.sub_categories.find((node) => Number(node.id) === Number(editingSubCategoryId.value));

    return [
        { value: '', label: t('no_parent_sub_category') },
        ...(selectedCategory?.sub_categories || [])
            .filter((node) => Number(node.depth || 1) < 3)
            .filter((node) => !editingNode || (
                Number(node.id) !== Number(editingNode.id)
                && !String(node.path || '').startsWith(`${String(editingNode.path || '').replace(/\/$/, '')}/`)
            ))
            .map((node) => ({ value: String(node.id), label: node.name })),
    ];
});

function rootSubCategories(category) {
    return category.sub_categories.filter((node) => !node.parent_id);
}

function resetCategory() {
    editingCategoryId.value = null;
    categoryForm.reset();
    categoryForm.clearErrors();
}

function resetSubCategory() {
    editingSubCategoryId.value = null;
    subForm.reset();
    subForm.clearErrors();
}

function openCategoryCreate() {
    resetCategory();
    showCategoryModal.value = true;
}

function openSubCategoryCreate(category = null, parent = null) {
    resetSubCategory();
    subForm.category_id = category?.id ? String(category.id) : '';
    subForm.parent_id = parent?.id ? String(parent.id) : '';
    showSubCategoryModal.value = true;
}

function closeCategoryModal() {
    showCategoryModal.value = false;
    resetCategory();
}

function closeSubCategoryModal() {
    showSubCategoryModal.value = false;
    resetSubCategory();
}

function submitCategory() {
    const options = { preserveScroll: true, onSuccess: closeCategoryModal };

    if (editingCategoryId.value) {
        categoryForm.put(`${basePath.value}/categories/${editingCategoryId.value}`, options);
        return;
    }

    categoryForm.post(`${basePath.value}/categories`, options);
}

function submitSubCategory() {
    const options = { preserveScroll: true, onSuccess: closeSubCategoryModal };

    if (editingSubCategoryId.value) {
        subForm.put(`${basePath.value}/sub-categories/${editingSubCategoryId.value}`, options);
        return;
    }

    subForm.post(`${basePath.value}/sub-categories`, options);
}

function editCategory(category) {
    editingCategoryId.value = category.id;
    categoryForm.name = category.name;
    categoryForm.type = category.type;
    categoryForm.description = category.description || '';
    categoryForm.color = category.color || '#2563eb';
    categoryForm.icon = category.icon || '';
    categoryForm.is_active = category.is_active;
    showCategoryModal.value = true;
}

function editSubCategory(subCategory) {
    editingSubCategoryId.value = subCategory.id;
    subForm.category_id = subCategory.category_id ? String(subCategory.category_id) : '';
    subForm.parent_id = subCategory.parent_id ? String(subCategory.parent_id) : '';
    subForm.name = subCategory.name;
    subForm.description = subCategory.description || '';
    subForm.color = subCategory.color || '#2563eb';
    subForm.icon = subCategory.icon || '';
    subForm.is_active = subCategory.is_active;
    showSubCategoryModal.value = true;
}

function destroyCategory(category) {
    pendingConfirmation.value = {
        message: t('confirm_hide_category', 'Ẩn hạng mục ":name"?').replace(':name', category.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${basePath.value}/categories/${category.id}`, { preserveScroll: true }),
    };
}

function destroySubCategory(subCategory) {
    pendingConfirmation.value = {
        message: t('confirm_hide_sub_category', 'Ẩn phân loại ":name"? Dữ liệu lịch sử vẫn được giữ lại.').replace(':name', subCategory.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${basePath.value}/sub-categories/${subCategory.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => { if (projectWritable.value && can('categories.create')) openCategoryCreate(); });
</script>

<template>
    <AuthenticatedLayout :title="t('project_categories', 'Hạng mục project')" :subtitle="project.name">
        <ProjectReadOnlyNotice :project="project" />
        <template #actions>
            <TableToolbar>
                <template #primary>
                    <AppButton v-if="projectWritable && can('categories.create')" type="button" data-testid="project-category-add-action" @click="openCategoryCreate">
                        <Plus :size="15" />
                        {{ t('add_category', 'Thêm hạng mục') }}
                    </AppButton>
                </template>
                <AppButton v-if="projectWritable && can('categories.create')" variant="outline-primary" type="button" data-testid="project-sub-category-add-action" @click="openSubCategoryCreate()">
                    <FolderPlus :size="15" />
                    {{ t('add_sub_category', 'Thêm phân loại') }}
                </AppButton>
            </TableToolbar>
        </template>

        <div class="row g-3">
            <div class="col-lg-6">
                <ContentCard :title="t('income_categories', 'Hạng mục thu')" :subtitle="t('project_income_categories_subtitle', 'Category thu riêng của project')">
                    <div class="compact-list">
                        <div v-for="category in incomeCategories" :key="category.id" class="compact-list-item" :data-testid="`project-category-row-${category.id}`">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <span class="color-swatch flex-shrink-0" :style="{ backgroundColor: category.color || '#0ab39c' }" />
                                    <div class="min-w-0">
                                        <div class="fw-semibold text-break">{{ category.name }}</div>
                                        <StatusBadge tone="success">{{ t('sub_category_count', ':count phân loại').replace(':count', category.sub_categories.length) }}</StatusBadge>
                                    </div>
                                </div>
                                <div class="d-flex align-items-start flex-shrink-0 gap-1">
                                    <IconButton v-if="projectWritable && can('categories.create')" variant="outline-secondary" :title="t('add_sub_category', 'Thêm phân loại')" @click="openSubCategoryCreate(category)">
                                        <FolderPlus :size="15" />
                                    </IconButton>
                                    <IconButton v-if="projectWritable && can('categories.update')" variant="outline-primary" :title="t('edit_category', 'Sửa hạng mục')" :data-testid="`project-category-edit-${category.id}`" @click="editCategory(category)">
                                        <Pencil :size="15" />
                                    </IconButton>
                                    <IconButton v-if="projectWritable && can('categories.delete')" variant="outline-danger" :title="t('hide_category', 'Ẩn hạng mục')" :data-testid="`project-category-delete-${category.id}`" @click="destroyCategory(category)">
                                        <Trash2 :size="15" />
                                    </IconButton>
                                </div>
                            </div>
                            <div class="d-grid gap-2">
                                <SubCategoryTreeNode
                                    v-for="sub in rootSubCategories(category)"
                                    :key="sub.id"
                                    :node="sub"
                                    :nodes="category.sub_categories"
                                    :read-only="!projectWritable"
                                    :color="category.color || '#0ab39c'"
                                    @add="openSubCategoryCreate(category, $event)"
                                    @edit="editSubCategory"
                                    @delete="destroySubCategory"
                                />
                            </div>
                        </div>
                        <EmptyState v-if="incomeCategories.length === 0" :title="t('empty_income_categories', 'Chưa có hạng mục thu')" />
                    </div>
                </ContentCard>
            </div>
            <div class="col-lg-6">
                <ContentCard :title="t('expense_categories', 'Hạng mục chi')" :subtitle="t('project_expense_categories_subtitle', 'Category chi riêng của project')">
                    <div class="compact-list">
                        <div v-for="category in expenseCategories" :key="category.id" class="compact-list-item" :data-testid="`project-category-row-${category.id}`">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <div class="d-flex align-items-center gap-2 min-w-0">
                                    <span class="color-swatch flex-shrink-0" :style="{ backgroundColor: category.color || '#f06548' }" />
                                    <div class="min-w-0">
                                        <div class="fw-semibold text-break">{{ category.name }}</div>
                                        <StatusBadge tone="danger">{{ t('sub_category_count', ':count phân loại').replace(':count', category.sub_categories.length) }}</StatusBadge>
                                    </div>
                                </div>
                                <div class="d-flex align-items-start flex-shrink-0 gap-1">
                                    <IconButton v-if="projectWritable && can('categories.create')" variant="outline-secondary" :title="t('add_sub_category', 'Thêm phân loại')" @click="openSubCategoryCreate(category)">
                                        <FolderPlus :size="15" />
                                    </IconButton>
                                    <IconButton v-if="projectWritable && can('categories.update')" variant="outline-primary" :title="t('edit_category', 'Sửa hạng mục')" :data-testid="`project-category-edit-${category.id}`" @click="editCategory(category)">
                                        <Pencil :size="15" />
                                    </IconButton>
                                    <IconButton v-if="projectWritable && can('categories.delete')" variant="outline-danger" :title="t('hide_category', 'Ẩn hạng mục')" :data-testid="`project-category-delete-${category.id}`" @click="destroyCategory(category)">
                                        <Trash2 :size="15" />
                                    </IconButton>
                                </div>
                            </div>
                            <div class="d-grid gap-2">
                                <SubCategoryTreeNode
                                    v-for="sub in rootSubCategories(category)"
                                    :key="sub.id"
                                    :node="sub"
                                    :nodes="category.sub_categories"
                                    :read-only="!projectWritable"
                                    :color="category.color || '#f06548'"
                                    @add="openSubCategoryCreate(category, $event)"
                                    @edit="editSubCategory"
                                    @delete="destroySubCategory"
                                />
                            </div>
                        </div>
                        <EmptyState v-if="expenseCategories.length === 0" :title="t('empty_expense_categories', 'Chưa có hạng mục chi')" />
                    </div>
                </ContentCard>
            </div>
        </div>

        <FormModalShell
            :show="showCategoryModal"
            :title="editingCategoryId ? t('edit_category', 'Sửa hạng mục') : t('add_category', 'Thêm hạng mục')"
            :guard-form="categoryForm" :processing="categoryForm.processing"
            :submit-text="editingCategoryId ? t('update', 'Cập nhật') : t('save_category', 'Lưu hạng mục')"
            testid="project-category-form-modal"
            @close="closeCategoryModal"
            @submit="submitCategory"
        >
            <FormField id="project-category-name" :label="t('category_name', 'Tên hạng mục')" :error="categoryForm.errors.name" required>
                <input id="project-category-name" v-model="categoryForm.name" class="form-control" :placeholder="t('category_name', 'Tên hạng mục')">
            </FormField>
            <FormField id="project-category-type" :label="t('category_type', 'Loại hạng mục')" :error="categoryForm.errors.type" required>
                <AppSelect id="project-category-type" v-model="categoryForm.type" :options="categoryTypeOptions" :placeholder="t('category_type', 'Loại hạng mục')" testid="project-category-type-select" />
            </FormField>
            <div class="row g-3">
                <div class="col-md-5">
                    <FormField id="project-category-color" :label="t('color', 'Màu')" :error="categoryForm.errors.color">
                        <input id="project-category-color" v-model="categoryForm.color" class="form-control form-control-color" type="color">
                    </FormField>
                </div>
                <div class="col-md-7">
                    <FormField id="project-category-icon" :label="t('icon_name', 'Tên biểu tượng')" :error="categoryForm.errors.icon">
                        <input id="project-category-icon" v-model="categoryForm.icon" class="form-control" :placeholder="t('icon_name', 'Tên biểu tượng')">
                    </FormField>
                </div>
            </div>
            <FormField id="project-category-description" :label="t('description', 'Mô tả')" :error="categoryForm.errors.description">
                <textarea id="project-category-description" v-model="categoryForm.description" class="form-control" rows="2" :placeholder="t('description', 'Mô tả')" />
            </FormField>
            <label class="form-check">
                <input v-model="categoryForm.is_active" class="form-check-input" type="checkbox">
                <span class="form-check-label">{{ t('active', 'Đang hoạt động') }}</span>
            </label>
        </FormModalShell>

        <FormModalShell
            :show="showSubCategoryModal"
            :title="editingSubCategoryId ? t('edit_sub_category', 'Sửa phân loại con') : t('add_sub_category_child', 'Thêm phân loại con')"
            :guard-form="subForm" :processing="subForm.processing"
            :submit-text="editingSubCategoryId ? t('update', 'Cập nhật') : t('save_sub_category', 'Lưu phân loại')"
            testid="project-sub-category-form-modal"
            @close="closeSubCategoryModal"
            @submit="submitSubCategory"
        >
            <FormField id="project-sub-category-parent" :label="t('parent_category', 'Hạng mục cha')" :error="subForm.errors.category_id" required>
                <AppSelect id="project-sub-category-parent" v-model="subForm.category_id" :options="parentCategoryOptions" :placeholder="t('select_category', 'Chọn hạng mục')" searchable testid="project-sub-category-parent-select" />
            </FormField>
            <FormField id="project-sub-category-parent-node" :label="t('parent_sub_category')" :error="subForm.errors.parent_id">
                <AppSelect id="project-sub-category-parent-node" v-model="subForm.parent_id" :options="parentSubCategoryOptions" :placeholder="t('no_parent_sub_category')" searchable testid="project-sub-category-parent-node-select" />
            </FormField>
            <FormField id="project-sub-category-name" :label="t('sub_category_name', 'Tên phân loại con')" :error="subForm.errors.name" required>
                <input id="project-sub-category-name" v-model="subForm.name" class="form-control" :placeholder="t('sub_category_name', 'Tên phân loại con')">
            </FormField>
            <div class="row g-3">
                <div class="col-md-5">
                    <FormField id="project-sub-category-color" :label="t('color', 'Màu')" :error="subForm.errors.color">
                        <input id="project-sub-category-color" v-model="subForm.color" class="form-control form-control-color" type="color">
                    </FormField>
                </div>
                <div class="col-md-7">
                    <FormField id="project-sub-category-icon" :label="t('icon_name', 'Tên biểu tượng')" :error="subForm.errors.icon">
                        <input id="project-sub-category-icon" v-model="subForm.icon" class="form-control" :placeholder="t('icon_name', 'Tên biểu tượng')">
                    </FormField>
                </div>
            </div>
            <FormField id="project-sub-category-description" :label="t('description', 'Mô tả')" :error="subForm.errors.description">
                <textarea id="project-sub-category-description" v-model="subForm.description" class="form-control" rows="2" :placeholder="t('description', 'Mô tả')" />
            </FormField>
            <label class="form-check">
                <input v-model="subForm.is_active" class="form-check-input" type="checkbox">
                <span class="form-check-label">{{ t('active', 'Đang hoạt động') }}</span>
            </label>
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
