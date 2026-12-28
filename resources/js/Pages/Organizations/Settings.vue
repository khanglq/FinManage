<script setup>
import { ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import ScopeTimezoneSettings from '../../Components/Scope/ScopeTimezoneSettings.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ organization: { type: Object, required: true }, version: { type: String, required: true }, lifecycleEnabled: { type: Boolean, default: false } });
const { t } = useI18nText();
const showConfirmation = ref(false);
const form = useForm({ name: props.organization.name, status: props.organization.status, version: props.version });

function save(status) {
    form.status = status;
    form.patch(`/organizations/${encodeURIComponent(props.organization.code)}/settings`, {
        preserveScroll: true,
        onSuccess: (page) => {
            form.defaults({ name: page.props.organization.name, status: page.props.organization.status, version: page.props.version });
            form.reset();
        },
    });
}
function confirmStatus() {
    showConfirmation.value = false;
    save(props.organization.status === 'active' ? 'archived' : 'active');
}
</script>

<template>
    <AuthenticatedLayout :title="t('organization_settings', 'Cài đặt tổ chức')" :subtitle="organization.name">
        <ContentCard :title="t('organization_settings', 'Cài đặt tổ chức')">
            <ScopeTimezoneSettings />
            <template v-if="lifecycleEnabled">
            <p><StatusBadge :tone="organization.status === 'active' ? 'success' : 'neutral'">{{ organization.status === 'active' ? t('status_active', 'Đang hoạt động') : t('status_archived', 'Đã lưu trữ') }}</StatusBadge></p>
            <p class="text-muted">{{ t('organization_lifecycle_help', 'Khi lưu trữ, các thao tác ghi của tổ chức và dự án con bị chặn; lịch sử được giữ. Chủ tổ chức có thể khôi phục sau.') }}</p>
            <div v-if="form.errors.version" class="alert alert-danger" role="alert">{{ form.errors.version }}</div>
            <form data-testid="organization-settings-form" @submit.prevent="save(organization.status)">
                <FormField id="organization-settings-name" :label="t('name', 'Tên')" :error="form.errors.name" required>
                    <input id="organization-settings-name" v-model="form.name" class="form-control" maxlength="255" required data-testid="organization-settings-name">
                </FormField>
                <div class="d-flex flex-wrap gap-2 mt-3">
                    <button class="btn btn-primary" type="submit" :disabled="form.processing || !form.isDirty" data-testid="organization-settings-save">{{ t('save', 'Lưu') }}</button>
                    <button class="btn btn-outline-secondary" type="button" :disabled="form.processing || form.isDirty" data-testid="organization-settings-toggle" @click="showConfirmation = true">
                        {{ organization.status === 'active' ? t('organization_archive', 'Lưu trữ tổ chức') : t('organization_restore', 'Khôi phục tổ chức') }}
                    </button>
                </div>
            </form>
            </template>
        </ContentCard>
        <ConfirmDialog :show="showConfirmation" :message="organization.status === 'active' ? t('organization_archive_confirm', 'Lưu trữ tổ chức này và khóa các thao tác ghi?') : t('organization_restore_confirm', 'Khôi phục tổ chức này?')" @cancel="showConfirmation = false" @confirm="confirmStatus" />
    </AuthenticatedLayout>
</template>
