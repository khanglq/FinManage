<script setup>
import { useQuickCreate } from '../../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { FolderPlus, Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../../Components/Form/AppSelect.vue';
import FormField from '../../../Components/Form/FormField.vue';
import FormModalShell from '../../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../../Components/Ui/ContentCard.vue';
import EmptyState from '../../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../../i18n';

const props = defineProps({ categories: { type: Array, default: () => [] } });
const { t } = useI18nText();
const showCategoryModal = ref(false);
const showSubCategoryModal = ref(false);
const editingCategoryId = ref(null);
const editingSubCategoryId = ref(null);
const pendingConfirmation = ref(null);
const categoryForm = useForm({
    name: '',
    type: 'expense',
    description: '',
    color: '#405189',
    icon: '',
    is_active: true,
});
const subForm = useForm({
    category_id: '',
    parent_id: '',
    name: '',
    description: '',
    color: '#878a99',
    icon: '',
    is_active: true,
});

const incomeCategories = computed(() => props.categories.filter((category) => category.type === 'income'));
const expenseCategories = computed(() => props.categories.filter((category) => category.type === 'expense'));
const categoryTypeOptions = computed(() => [
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
]);
const parentCategoryOptions = computed(() => props.categories.map((category) => ({
    value: String(category.id),
    label: `${category.type === 'income' ? t('income', 'Thu') : t('expense', 'Chi')} / ${category.name}`,
})));
const parentSubCategoryOptions = computed(() => {
    const selectedCategory = props.categories.find((category) => String(category.id) === String(subForm.category_id));

    return [
        { value: '', label: t('no_parent_sub_category', 'Không có phân loại cha') },
        ...(selectedCategory?.sub_categories || [])
            .filter((node) => Number(node.depth || 1) < 3)
            .map((node) => ({ value: String(node.id), label: node.name })),
    ];
});

function resetCategory() {
    editingCategoryId.value = null;
    categoryForm.reset();
    categoryForm.type = 'expense';
    categoryForm.color = '#405189';
    categoryForm.is_active = true;
    categoryForm.clearErrors();
}

function resetSubCategory() {
    editingSubCategoryId.value = null;
    subForm.reset();
    subForm.color = '#878a99';
    subForm.is_active = true;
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

function submitCategory() {
    const options = { preserveScroll: true, onSuccess: () => { showCategoryModal.value = false; resetCategory(); } };

    if (editingCategoryId.value) {
        categoryForm.put(`/personal/finance/categories/${editingCategoryId.value}`, options);
        return;
    }

    categoryForm.post('/personal/finance/categories', options);
}

function submitSubCategory() {
    const options = { preserveScroll: true, onSuccess: () => { showSubCategoryModal.value = false; resetSubCategory(); } };

    if (editingSubCategoryId.value) {
        subForm.put(`/personal/finance/sub-categories/${editingSubCategoryId.value}`, options);
        return;
    }

    subForm.post('/personal/finance/sub-categories', options);
}

function editCategory(category) {
    editingCategoryId.value = category.id;
    categoryForm.name = category.name;
    categoryForm.type = category.type;
    categoryForm.description = category.description || '';
    categoryForm.color = category.color || '#405189';
    categoryForm.icon = category.icon || '';
    categoryForm.is_active = category.is_active;
    showCategoryModal.value = true;
}

function editSubCategory(subCategory) {
    editingSubCategoryId.value = subCategory.id;
    subForm.category_id = String(subCategory.category_id);
    subForm.parent_id = subCategory.parent_id ? String(subCategory.parent_id) : '';
    subForm.name = subCategory.name;
    subForm.description = subCategory.description || '';
    subForm.color = subCategory.color || '#878a99';
    subForm.icon = subCategory.icon || '';
    subForm.is_active = subCategory.is_active;
    showSubCategoryModal.value = true;
}

function destroyCategory(category) {
    pendingConfirmation.value = {
        message: t('confirm_hide_category', 'Ẩn hạng mục ":name"?').replace(':name', category.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`/personal/finance/categories/${category.id}`, { preserveScroll: true }),
    };
}

function destroySubCategory(subCategory) {
    pendingConfirmation.value = {
        message: t('confirm_hide_sub_category', 'Ẩn phân loại ":name"?').replace(':name', subCategory.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`/personal/finance/sub-categories/${subCategory.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => openCategoryCreate());
</script>

<template>
    <AuthenticatedLayout :title="t('personal_categories', 'Hạng mục cá nhân')" :subtitle="t('personal_categories_subtitle', 'Phân loại thu chi chỉ thuộc về bạn')">
        <template #actions>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="personal-category-add" @click="openCategoryCreate">
                    <Plus :size="16" />
                    {{ t('add_category', 'Thêm hạng mục') }}
                </button>
                <button class="btn btn-outline-primary d-inline-flex align-items-center gap-2" type="button" data-testid="personal-sub-category-add" @click="openSubCategoryCreate()">
                    <FolderPlus :size="16" />
                    {{ t('add_sub_category', 'Thêm phân loại') }}
                </button>
            </div>
        </template>

        <div class="row g-3">
            <div v-for="group in [{ title: t('income_categories', 'Hạng mục thu'), items: incomeCategories }, { title: t('expense_categories', 'Hạng mục chi'), items: expenseCategories }]" :key="group.title" class="col-lg-6">
                <ContentCard :title="group.title">
                    <div v-if="group.items.length" class="compact-list">
                        <div v-for="category in group.items" :key="category.id" class="compact-list-item">
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <div class="min-w-0 text-break">
                                    <div class="fw-semibold">{{ category.name }}</div>
                                    <div class="small text-muted">{{ category.sub_categories.length }} {{ t('sub_categories', 'phân loại') }}</div>
                                </div>
                                <div class="d-flex align-items-start flex-shrink-0 gap-1">
                                    <button class="btn btn-sm btn-outline-secondary" type="button" @click="openSubCategoryCreate(category)">
                                        <FolderPlus :size="15" />
                                    </button>
                                    <button class="btn btn-sm btn-outline-primary" type="button" @click="editCategory(category)">
                                        <Pencil :size="15" />
                                    </button>
                                    <button class="btn btn-sm btn-outline-danger" type="button" @click="destroyCategory(category)">
                                        <Trash2 :size="15" />
                                    </button>
                                </div>
                            </div>
                            <div class="d-grid gap-1 mt-2">
                                <div v-for="sub in category.sub_categories" :key="sub.id" class="d-flex justify-content-between align-items-center rounded border px-2 py-1">
                                    <span>{{ sub.name }}</span>
                                    <span class="d-inline-flex gap-1">
                                        <button class="btn btn-sm btn-outline-primary" type="button" @click="editSubCategory(sub)">
                                            <Pencil :size="14" />
                                        </button>
                                        <button class="btn btn-sm btn-outline-danger" type="button" @click="destroySubCategory(sub)">
                                            <Trash2 :size="14" />
                                        </button>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <EmptyState v-else :title="t('empty_categories', 'Chưa có hạng mục')" />
                </ContentCard>
            </div>
        </div>

        <FormModalShell :show="showCategoryModal" :title="editingCategoryId ? t('edit_category', 'Sửa hạng mục') : t('add_category', 'Thêm hạng mục')" :guard-form="categoryForm" :processing="categoryForm.processing" :submit-text="t('save', 'Lưu')" testid="personal-category-form-modal" @close="showCategoryModal = false" @submit="submitCategory">
            <FormField id="personal-category-name" :label="t('category_name', 'Tên hạng mục')" :error="categoryForm.errors.name" required>
                <input id="personal-category-name" v-model="categoryForm.name" class="form-control" data-testid="personal-category-name">
            </FormField>
            <FormField id="personal-category-type" :label="t('category_type', 'Loại hạng mục')" :error="categoryForm.errors.type" required>
                <AppSelect id="personal-category-type" v-model="categoryForm.type" :options="categoryTypeOptions" testid="personal-category-type-select" />
            </FormField>
        </FormModalShell>

        <FormModalShell :show="showSubCategoryModal" :title="editingSubCategoryId ? t('edit_sub_category', 'Sửa phân loại') : t('add_sub_category', 'Thêm phân loại')" :guard-form="subForm" :processing="subForm.processing" :submit-text="t('save', 'Lưu')" testid="personal-sub-category-form-modal" @close="showSubCategoryModal = false" @submit="submitSubCategory">
            <FormField id="personal-sub-category-parent" :label="t('parent_category', 'Hạng mục cha')" :error="subForm.errors.category_id" required>
                <AppSelect id="personal-sub-category-parent" v-model="subForm.category_id" :options="parentCategoryOptions" searchable testid="personal-sub-category-parent-select" />
            </FormField>
            <FormField id="personal-sub-category-parent-node" :label="t('parent_sub_category', 'Phân loại cha')" :error="subForm.errors.parent_id">
                <AppSelect id="personal-sub-category-parent-node" v-model="subForm.parent_id" :options="parentSubCategoryOptions" searchable testid="personal-sub-category-parent-node-select" />
            </FormField>
            <FormField id="personal-sub-category-name" :label="t('sub_category_name', 'Tên phân loại')" :error="subForm.errors.name" required>
                <input id="personal-sub-category-name" v-model="subForm.name" class="form-control" data-testid="personal-sub-category-name">
            </FormField>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
