<script setup>
import { computed, ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import CategoryScopeTree from '../../Components/Auth/CategoryScopeTree.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../i18n';
import { builtinRoleLabel } from '../../i18n/builtinRoleLabel';

const props = defineProps({
    team: { type: Object, required: true },
    roles: { type: Array, default: () => [] },
    categoryTree: { type: Array, default: () => [] },
});

const { t } = useI18nText();
const initialRole = props.roles.find((role) => role.can_edit !== false) || props.roles[0];
const selectedRoleId = ref(initialRole ? String(initialRole.id) : '');
const selectedRole = computed(() => props.roles.find((role) => String(role.id) === selectedRoleId.value));
const form = useForm({ category_scope: [] });
const firstError = computed(() => Object.values(form.errors)[0]);

// The server stores a selected parent once; display all its included descendants.
function expandedScope(nodes) {
    const selected = new Map(nodes.map((node) => [`${node.type}:${node.id}`, { type: node.type, id: Number(node.id) }]));

    props.categoryTree.forEach((category) => {
        const children = category.sub_categories || [];
        let changed = true;
        if (selected.has(`category:${category.id}`)) {
            children.forEach((node) => selected.set(`sub_category:${node.id}`, { type: 'sub_category', id: Number(node.id) }));
        }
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

function loadRole(role) {
    form.defaults({ category_scope: expandedScope(role?.category_scope || []) });
    form.reset();
    form.clearErrors();
}

function changeRole(event) {
    if (form.isDirty && !window.confirm(t('unsaved_changes_confirm', 'Thay đổi chưa được lưu. Chuyển vai trò và bỏ các thay đổi này?'))) {
        event.target.value = selectedRoleId.value;
        return;
    }
    selectedRoleId.value = event.target.value;
    loadRole(selectedRole.value);
}

function save() {
    if (!selectedRole.value) return;

    form.patch(`/teams/${encodeURIComponent(props.team.code)}/category-permissions/${selectedRole.value.id}`, {
        preserveScroll: true,
        onSuccess: () => loadRole(selectedRole.value),
    });
}

loadRole(selectedRole.value);
</script>

<template>
    <AuthenticatedLayout :title="t('team_category_permissions', 'Quyền hạng mục')" :subtitle="team.name">
        <template #actions>
            <Link class="btn btn-outline-primary btn-sm" :href="`/teams/${encodeURIComponent(team.code)}/members`">
                {{ t('team_members', 'Thành viên đội nhóm') }}
            </Link>
        </template>

        <ContentCard :title="t('team_category_permissions', 'Quyền hạng mục')" :subtitle="t('team_category_permissions_help', 'Chọn các hạng mục mà từng vai trò trong đội nhóm được sử dụng.')">
            <EmptyState v-if="!roles.length" :title="t('team_roles_empty', 'Chưa có vai trò trong đội nhóm')" />
            <form v-else data-testid="team-category-permissions-form" @submit.prevent="save">
                <div class="mb-3">
                    <label class="form-label" for="team-category-permissions-role">{{ t('role', 'Vai trò') }}</label>
                    <select id="team-category-permissions-role" class="form-select" :value="selectedRoleId" :disabled="form.processing" data-testid="team-category-permissions-role" @change="changeRole">
                        <option v-for="role in roles" :key="role.id" :value="String(role.id)" :data-role-key="role.name">{{ builtinRoleLabel(role.name, role.display_name, t) }}</option>
                    </select>
                    <p class="form-text mb-0">{{ t('team_category_permissions_roles_help', 'Quyền này áp dụng cho các thành viên có vai trò được chọn.') }}</p>
                    <p class="form-text mb-0">{{ t('team_category_permissions_scope_help', 'Bạn chỉ có thể cấp hạng mục trong phạm vi được giao.') }}</p>
                </div>

                <div v-if="firstError" class="alert alert-danger" role="alert">{{ firstError }}</div>
                <div v-if="form.recentlySuccessful" class="alert alert-success" role="status">{{ t('team_category_permissions_saved', 'Đã lưu quyền hạng mục.') }}</div>
                <div v-if="selectedRole?.can_edit === false" class="alert alert-info" role="status">{{ t('team_category_permissions_read_only', 'Vai trò này đang được bạn sử dụng hoặc có quyền ngoài phạm vi bạn quản lý, nên chỉ có thể xem.') }}</div>
                <fieldset v-if="categoryTree.length" :disabled="form.processing || selectedRole?.can_edit === false">
                    <CategoryScopeTree v-model="form.category_scope" :categories="categoryTree" />
                </fieldset>
                <EmptyState v-else :title="t('team_categories_empty', 'Chưa có hạng mục trong đội nhóm')" />
                <div class="mt-3">
                    <button class="btn btn-primary" type="submit" :disabled="form.processing || !form.isDirty || !categoryTree.length || selectedRole?.can_edit === false" data-testid="team-category-permissions-save">
                        {{ form.processing ? t('saving', 'Đang lưu...') : t('save', 'Lưu') }}
                    </button>
                </div>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
