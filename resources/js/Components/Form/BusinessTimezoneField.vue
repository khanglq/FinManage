<script setup>
import { computed } from 'vue';
import AppSelect from './AppSelect.vue';
import FormField from './FormField.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    id: { type: String, required: true },
    modelValue: { type: String, default: '' },
    options: { type: Array, default: () => [] },
    suggested: { type: String, default: '' },
    showDefaultHint: { type: Boolean, default: true },
    error: { type: String, default: '' },
    currencyError: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18nText();
const choices = computed(() => props.options.map(value => ({ value, label: value })));
</script>

<template>
    <component :is="showDefaultHint ? 'details' : 'div'" :open="showDefaultHint && (error || currencyError) ? true : undefined">
        <summary v-if="showDefaultHint" class="mb-2">{{ t('advanced_options', 'Tùy chọn nâng cao') }}</summary>
        <FormField :id="id" :label="t('business_timezone', 'Múi giờ nghiệp vụ')" :error="error">
            <AppSelect :id="id" :model-value="modelValue" :options="choices" searchable can-clear
                :placeholder="t('business_timezone_choose', 'Chọn múi giờ')" :testid="id"
                @update:model-value="emit('update:modelValue', $event || '')" />
            <p v-if="showDefaultHint" class="form-text mb-0">{{ t('business_timezone_default_hint', 'Để trống để dùng múi giờ gợi ý') }}: {{ suggested || '—' }}. {{ t('advanced_settings_help', 'Thông thường không cần thay đổi. Hãy hỏi quản trị viên hoặc hỗ trợ nếu cần.') }}</p>
        </FormField>
        <slot />
    </component>
</template>
