<script setup>
import { useI18nText } from '../../i18n';

const { t } = useI18nText();
</script>

<template>
    <footer class="footer">
        <div class="container-fluid d-flex flex-wrap justify-content-between gap-2">
            <span>{{ new Date().getFullYear() }} © FinManage</span>
            <span class="text-muted">{{ t('footer_tagline', 'Quản lý tài chính rõ ràng, gọn gàng.') }}</span>
        </div>
    </footer>
</template>
