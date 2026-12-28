<script setup>
import { computed, ref } from 'vue';
import { Link, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import PermissionMatrix from '../../Components/Auth/PermissionMatrix.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import { builtinRoleLabel } from '../../i18n/builtinRoleLabel';
import { useI18nText } from '../../i18n';

const props = defineProps({
    team: { type: Object, required: true },
    roles: { type: Array, default: () => [] },
    permissionGroups: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const page = usePage();
const firstRole = props.roles.find((role) => role.can_edit) || props.roles[0];
const selectedRoleId = ref(firstRole ? String(firstRole.id) : '');
const selectedRole = computed(() => props.roles.find((role) => String(role.id) === selectedRoleId.value));
const form = useForm({ permissions: [], version: '' });

function loadRole(role) {
    form.defaults({ permissions: [...(role?.permissions || [])], version: role?.version || '' });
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
    if (!selectedRole.value?.can_edit) return;
    form.patch(`/teams/${encodeURIComponent(props.team.code)}/roles/${selectedRole.value.id}`, {
        preserveScroll: true,
        onSuccess: (response) => loadRole(response.props.roles.find((role) => String(role.id) === selectedRoleId.value)),
    });
}
loadRole(firstRole);
</script>

<template>
    <AuthenticatedLayout :title="t('team_roles', 'Vai trò nhóm')" :subtitle="team.name">
        <template #actions>
            <Link class="btn btn-outline-primary btn-sm" :href="`/teams/${encodeURIComponent(team.code)}/category-permissions`">
                {{ t('team_category_permissions', 'Quyền hạng mục') }}
            </Link>
        </template>
        <ContentCard :title="t('team_roles', 'Vai trò nhóm')" :subtitle="t('team_roles_manage_help', 'Chọn một vai trò để xem và thay đổi các quyền thao tác trong đội nhóm.')">
            <EmptyState v-if="!roles.length" :title="t('team_roles_empty', 'Chưa có vai trò trong đội nhóm')" />
            <form v-else data-testid="team-roles-form" @submit.prevent="save">
                <label class="form-label" for="team-role-selector">{{ t('role', 'Vai trò') }}</label>
                <select id="team-role-selector" class="form-select" :value="selectedRoleId" :disabled="form.processing" data-testid="team-role-selector" @change="changeRole">
                    <option v-for="role in roles" :key="role.id" :value="String(role.id)" :data-role-key="role.name">{{ builtinRoleLabel(role.name, role.display_name, t) }}</option>
                </select>
                <p class="form-text">{{ t('team_category_permissions_roles_help', 'Quyền này áp dụng cho các thành viên có vai trò được chọn.') }}</p>
                <div v-if="form.errors.role || form.errors.permissions || page.props.errors?.role" class="alert alert-danger" role="alert">
                    {{ form.errors.role || form.errors.permissions || page.props.errors?.role }}
                </div>
                <div v-if="selectedRole?.can_edit === false" class="alert alert-info" role="status">
                    {{ t('team_roles_read_only', 'Vai trò này hoặc đội nhóm hiện chỉ được xem; bạn không thể sửa quyền tại đây.') }}
                </div>
                <fieldset :disabled="form.processing || !selectedRole?.can_edit">
                    <p class="text-muted small">{{ t('team_report_permissions_help') }}</p>
                    <PermissionMatrix v-model="form.permissions" :groups="permissionGroups" />
                </fieldset>
                <button class="btn btn-primary mt-3" type="submit" :disabled="form.processing || !form.isDirty || !selectedRole?.can_edit" data-testid="team-role-save">
                    {{ form.processing ? t('saving', 'Đang lưu...') : t('save', 'Lưu') }}
                </button>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
