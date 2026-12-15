<script setup>
import { useI18nText } from '../../i18n';
import { useProjectWritable } from '../../composables/useProjectWritable';

const props = defineProps({ project: { type: Object, required: true } });
const { t } = useI18nText();
const writable = useProjectWritable(() => props.project);
</script>

<template>
    <div v-if="!writable" class="alert alert-info" role="status" data-testid="project-scope-read-only">
        {{ t('project_scope_read_only', 'Vùng dự án hoặc tổ chức cha không hoạt động; bạn chỉ có thể xem dữ liệu.') }}
    </div>
</template>
