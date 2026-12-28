<script setup>
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import { useI18nText } from '../../i18n';

defineProps({ checks: { type: Object, required: true }, examples: { type: Object, required: true } });
const { t } = useI18nText();
const statusLabel = (status) => t(`status_${status}`, status);
</script>

<template>
    <AuthenticatedLayout :title="t('admin_data_quality', 'Chất lượng dữ liệu')" :subtitle="t('admin_quality_subtitle_extended', 'Kiểm tra hồ sơ tổ chức và cấu trúc vùng dự án.')">
        <ContentCard :title="t('admin_quality_checks', 'Kiểm tra cấu trúc')">
            <p class="text-muted">{{ t('admin_quality_limits_extended', 'Các số liệu chỉ phản ánh các kiểm tra dưới đây; không thay thế đối soát dữ liệu tài chính hoặc kiểm tra chuyển đổi.') }}</p>
            <div class="table-responsive"><table class="table align-middle" data-testid="admin-data-quality-table"><thead><tr><th>{{ t('admin_quality_check', 'Nội dung kiểm tra') }}</th><th class="text-end">{{ t('admin_quality_count', 'Số trường hợp') }}</th></tr></thead>
                <tbody><tr><td>{{ t('admin_quality_missing_project', 'Vùng dự án đang hoạt động nhưng không có dự án tương ứng') }}</td><td class="text-end" data-testid="quality-scopes-without-project">{{ checks.active_scopes_without_project }}</td></tr>
                    <tr><td>{{ t('admin_quality_invalid_scope', 'Dự án đang hoạt động có vùng hoặc tổ chức cha không hợp lệ') }}</td><td class="text-end" data-testid="quality-invalid-project-scopes">{{ checks.active_projects_with_invalid_scope }}</td></tr>
                    <tr><td>{{ t('admin_quality_status_mismatch', 'Trạng thái dự án không khớp trạng thái vùng') }}</td><td class="text-end" data-testid="quality-project-status-mismatches">{{ checks.project_status_mismatches }}</td></tr>
                    <tr><td>{{ t('admin_quality_missing_org_description', 'Tổ chức chưa có mô tả') }}</td><td class="text-end" data-testid="quality-organizations-missing-description">{{ checks.organizations_missing_description }}</td></tr></tbody>
            </table></div>
            <p class="text-muted mt-3">{{ t('admin_quality_examples_limit', 'Mỗi nhóm hiển thị tối đa 20 trường hợp đầu; số lượng đầy đủ ở bảng trên.') }}</p>
            <div v-if="examples.scopes_without_project.length" class="mt-4" data-testid="quality-orphan-details">
                <h3 class="h6">{{ t('admin_quality_missing_project', 'Vùng dự án đang hoạt động nhưng không có dự án tương ứng') }}</h3>
                <ul class="mb-0 text-break"><li v-for="item in examples.scopes_without_project" :key="item.id">{{ t('admin_scope_id', 'Mã vùng') }} {{ item.id }} · {{ item.name }} ({{ item.code || '—' }}) · {{ t('admin_scope_owner_id', 'Mã chủ vùng') }} {{ item.owner_user_id ?? '—' }}</li></ul>
            </div>
            <div v-if="examples.projects_with_invalid_scope.length" class="mt-4">
                <h3 class="h6">{{ t('admin_quality_invalid_scope', 'Dự án đang hoạt động có vùng hoặc tổ chức cha không hợp lệ') }}</h3>
                <ul class="mb-0 text-break"><li v-for="item in examples.projects_with_invalid_scope" :key="item.project_id">{{ t('admin_quality_project_id', 'Mã dự án') }} {{ item.project_id }} · {{ item.name }} ({{ item.code || '—' }}) · {{ t('admin_scope_id', 'Mã vùng') }} {{ item.finance_scope_id ?? '—' }}</li></ul>
            </div>
            <div v-if="examples.status_mismatches.length" class="mt-4">
                <h3 class="h6">{{ t('admin_quality_status_mismatch', 'Trạng thái dự án không khớp trạng thái vùng') }}</h3>
                <ul class="mb-0 text-break"><li v-for="item in examples.status_mismatches" :key="item.project_id">{{ t('admin_quality_project_id', 'Mã dự án') }} {{ item.project_id }} · {{ item.name }} ({{ item.code || '—' }}) · {{ statusLabel(item.project_status) }} / {{ statusLabel(item.scope_status) }}</li></ul>
            </div>
            <div v-if="examples.organizations_missing_description.length" class="mt-4" data-testid="quality-organizations-missing-description-details">
                <h3 class="h6">{{ t('admin_quality_missing_org_description', 'Tổ chức chưa có mô tả') }}</h3>
                <p class="small text-muted">{{ t('admin_quality_org_profile_help', 'Liên hệ chủ tổ chức hoặc người được ủy quyền để bổ sung hồ sơ từ nguồn chính xác.') }}</p>
                <ul class="mb-0 text-break"><li v-for="item in examples.organizations_missing_description" :key="item.id">{{ t('admin_scope_id', 'Mã vùng') }} {{ item.id }} · {{ item.name }} ({{ item.code || '—' }}) · {{ t('admin_scope_owner_id', 'Mã chủ vùng') }} {{ item.owner_user_id ?? '—' }} · {{ statusLabel(item.status) }}</li></ul>
            </div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
