<script setup>
import { useI18nText } from '../../i18n';

defineProps({ preview: { type: Object, required: true } });

const { t } = useI18nText();
</script>

<template>
    <section class="mb-4" data-testid="invitation-permission-preview" aria-labelledby="invitation-permissions-title">
        <h2 id="invitation-permissions-title" class="h6">{{ t('invitation_permissions_title', 'Quyền của vai trò') }}</h2>
        <p class="small text-secondary">{{ t('invitation_permissions_explanation', 'Đây là cấu hình hiện tại của vai trò và có thể thay đổi. Quyền thực tế được kiểm tra khi truy cập.') }}</p>
        <template v-if="preview.available">
            <ul v-if="preview.permissions.length" class="small ps-3">
                <li v-for="permission in preview.permissions" :key="permission.key">{{ permission.label_key ? t(permission.label_key, permission.key) : permission.key }}</li>
            </ul>
            <p v-else class="small">{{ t('invitation_permissions_empty', 'Vai trò chưa có quyền được cấu hình.') }}</p>
            <h3 class="h6">{{ t('invitation_category_grants_title', 'Danh mục được cấu hình riêng') }}</h3>
            <ul v-if="preview.categories.length" class="small ps-3">
                <li v-for="(grant, index) in preview.categories" :key="index">
                    {{ grant.category || t('invitation_category_missing', 'Danh mục không còn khả dụng') }}<template v-if="grant.sub_category"> / {{ grant.sub_category }}</template><template v-if="grant.missing"> ({{ t('invitation_category_missing', 'Danh mục không còn khả dụng') }})</template>
                </li>
            </ul>
            <p v-else class="small">{{ t('invitation_category_grants_empty', 'Không có danh mục được cấp riêng; phạm vi thực tế phụ thuộc quyền của vai trò.') }}</p>
        </template>
        <p v-else class="small">{{ t('invitation_permissions_unavailable', 'Không thể xem cấu hình vai trò cho lời mời này.') }}</p>
    </section>
</template>
