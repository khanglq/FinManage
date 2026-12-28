<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { FolderPlus, Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    team: { type: Object, required: true },
    categories: { type: Array, default: () => [] },
    can_manage: { type: Boolean, default: false },
    can_create: { type: Boolean, default: false },
    can_update: { type: Boolean, default: false },
    can_delete: { type: Boolean, default: false },
});
const { t } = useI18nText();
const showCategoryModal = ref(false);
const showSubCategoryModal = ref(false);
const editingCategoryId = ref(null);
const editingSubCategoryId = ref(null);
const pendingConfirmation = ref(null);
const categoryForm = useForm({ name: '', type: 'expense', description: '', color: '#405189', icon: '', is_active: true });
const subForm = useForm({ category_id: '', parent_id: '', name: '', description: '', color: '#878a99', icon: '', is_active: true });
const groups = computed(() => [
    { title: t('income_categories', 'Hạng mục thu'), items: props.categories.filter((category) => category.type === 'income') },
    { title: t('expense_categories', 'Hạng mục chi'), items: props.categories.filter((category) => category.type === 'expense') },
]);
const categoryTypeOptions = computed(() => [
    { value: 'income', label: t('income', 'Thu') },
    { value: 'expense', label: t('expense', 'Chi') },
]);
const categoryOptions = computed(() => props.categories.map((category) => ({
    value: String(category.id),
    label: `${category.type === 'income' ? t('income', 'Thu') : t('expense', 'Chi')} / ${category.name}`,
})));
const parentOptions = computed(() => {
    const category = props.categories.find((item) => String(item.id) === String(subForm.category_id));
    return [
        { value: '', label: t('no_parent_sub_category', 'Không có phân loại cha') },
        ...(category?.sub_categories || []).filter((item) => Number(item.depth || 1) < 3).map((item) => ({ value: String(item.id), label: item.name })),
    ];
});

function openCategory(category = null) {
    editingCategoryId.value = category?.id || null;
    categoryForm.reset();
    Object.assign(categoryForm, category ? {
        name: category.name,
        type: category.type,
        description: category.description || '',
        color: category.color || '#405189',
        icon: category.icon || '',
        is_active: category.is_active,
    } : { type: 'expense', color: '#405189', is_active: true });
    categoryForm.clearErrors();
    showCategoryModal.value = true;
}

function openSubCategory(category = null, subCategory = null) {
    editingSubCategoryId.value = subCategory?.id || null;
    subForm.reset();
    Object.assign(subForm, subCategory ? {
        category_id: String(subCategory.category_id),
        parent_id: subCategory.parent_id ? String(subCategory.parent_id) : '',
        name: subCategory.name,
        description: subCategory.description || '',
        color: subCategory.color || '#878a99',
        icon: subCategory.icon || '',
        is_active: subCategory.is_active,
    } : {
        category_id: category?.id ? String(category.id) : '',
        parent_id: '',
        color: '#878a99',
        is_active: true,
    });
    subForm.clearErrors();
    showSubCategoryModal.value = true;
}

function submitCategory() {
    const base = `/teams/${encodeURIComponent(props.team.code)}/categories`;
    const options = { preserveScroll: true, onSuccess: () => { showCategoryModal.value = false; } };
    editingCategoryId.value ? categoryForm.put(`${base}/${editingCategoryId.value}`, options) : categoryForm.post(base, options);
}

function submitSubCategory() {
    const base = `/teams/${encodeURIComponent(props.team.code)}/sub-categories`;
    const options = { preserveScroll: true, onSuccess: () => { showSubCategoryModal.value = false; } };
    editingSubCategoryId.value ? subForm.put(`${base}/${editingSubCategoryId.value}`, options) : subForm.post(base, options);
}

function confirmDelete(message, action) {
    pendingConfirmation.value = { message, confirmText: t('hide', 'Ẩn'), action };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => { if (props.can_create) openCategory(); });
</script>

<template>
    <AuthenticatedLayout :title="t('team_categories', 'Hạng mục đội nhóm')" :subtitle="team.name">
        <template #actions>
            <div v-if="can_create" class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-category-add" @click="openCategory()">
                    <Plus :size="16" /> {{ t('add_category', 'Thêm hạng mục') }}
                </button>
                <button class="btn btn-outline-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-sub-category-add" @click="openSubCategory()">
                    <FolderPlus :size="16" /> {{ t('add_sub_category', 'Thêm phân loại') }}
                </button>
            </div>
        </template>

        <div class="row g-3">
            <div v-for="group in groups" :key="group.title" class="col-lg-6">
                <ContentCard :title="group.title">
                    <div v-if="group.items.length" class="compact-list">
                        <div v-for="category in group.items" :key="category.id" class="compact-list-item">
                            <div class="d-flex align-items-start justify-content-between gap-2">
                                <div class="min-w-0 text-break">
                                    <div class="fw-semibold">{{ category.name }}</div>
                                    <div class="small text-muted">{{ category.sub_categories.length }} {{ t('sub_categories', 'phân loại') }}</div>
                                </div>
                                <div v-if="can_create || can_update || can_delete" class="d-flex align-items-start flex-shrink-0 gap-1">
                                    <button v-if="can_create" class="btn btn-sm btn-outline-secondary" type="button" :title="t('add_sub_category')" :aria-label="t('add_sub_category')" @click="openSubCategory(category)"><FolderPlus :size="15" /></button>
                                    <button v-if="can_update" class="btn btn-sm btn-outline-primary" type="button" :title="t('edit')" :aria-label="t('edit')" @click="openCategory(category)"><Pencil :size="15" /></button>
                                    <button v-if="can_delete" class="btn btn-sm btn-outline-danger" type="button" :title="t('hide')" :aria-label="t('hide')" @click="confirmDelete(t('confirm_hide_category', 'Ẩn hạng mục :name?').replace(':name', category.name), () => router.delete(`/teams/${encodeURIComponent(team.code)}/categories/${category.id}`))"><Trash2 :size="15" /></button>
                                </div>
                            </div>
                            <div class="d-grid gap-1 mt-2">
                                <div v-for="sub in category.sub_categories" :key="sub.id" class="d-flex justify-content-between align-items-center rounded border px-2 py-1">
                                    <span>{{ sub.name }}</span>
                                    <span v-if="can_update || can_delete" class="d-inline-flex gap-1">
                                        <button v-if="can_update" class="btn btn-sm btn-outline-primary" type="button" :title="t('edit')" :aria-label="t('edit')" @click="openSubCategory(category, sub)"><Pencil :size="14" /></button>
                                        <button v-if="can_delete" class="btn btn-sm btn-outline-danger" type="button" :title="t('hide')" :aria-label="t('hide')" @click="confirmDelete(t('confirm_hide_sub_category', 'Ẩn phân loại :name?').replace(':name', sub.name), () => router.delete(`/teams/${encodeURIComponent(team.code)}/sub-categories/${sub.id}`))"><Trash2 :size="14" /></button>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <EmptyState v-else :title="t('empty_categories', 'Chưa có hạng mục')" />
                </ContentCard>
            </div>
        </div>

        <FormModalShell :show="showCategoryModal" :title="editingCategoryId ? t('edit_category', 'Sửa hạng mục') : t('add_category', 'Thêm hạng mục')" :guard-form="categoryForm" :processing="categoryForm.processing" :submit-text="t('save', 'Lưu')" testid="team-category-form-modal" @close="showCategoryModal = false" @submit="submitCategory">
            <FormField id="team-category-name" :label="t('category_name', 'Tên hạng mục')" :error="categoryForm.errors.name" required>
                <input id="team-category-name" v-model="categoryForm.name" class="form-control" data-testid="team-category-name">
            </FormField>
            <FormField id="team-category-type" :label="t('category_type', 'Loại hạng mục')" :error="categoryForm.errors.type" required>
                <AppSelect id="team-category-type" v-model="categoryForm.type" :options="categoryTypeOptions" testid="team-category-type-select" />
            </FormField>
        </FormModalShell>

        <FormModalShell :show="showSubCategoryModal" :title="editingSubCategoryId ? t('edit_sub_category', 'Sửa phân loại') : t('add_sub_category', 'Thêm phân loại')" :guard-form="subForm" :processing="subForm.processing" :submit-text="t('save', 'Lưu')" testid="team-sub-category-form-modal" @close="showSubCategoryModal = false" @submit="submitSubCategory">
            <FormField id="team-sub-category-category" :label="t('parent_category', 'Hạng mục cha')" :error="subForm.errors.category_id" required>
                <AppSelect id="team-sub-category-category" v-model="subForm.category_id" :options="categoryOptions" searchable testid="team-sub-category-parent-select" />
            </FormField>
            <FormField id="team-sub-category-parent" :label="t('parent_sub_category', 'Phân loại cha')" :error="subForm.errors.parent_id">
                <AppSelect id="team-sub-category-parent" v-model="subForm.parent_id" :options="parentOptions" searchable />
            </FormField>
            <FormField id="team-sub-category-name" :label="t('sub_category_name', 'Tên phân loại')" :error="subForm.errors.name" required>
                <input id="team-sub-category-name" v-model="subForm.name" class="form-control" data-testid="team-sub-category-name">
            </FormField>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
