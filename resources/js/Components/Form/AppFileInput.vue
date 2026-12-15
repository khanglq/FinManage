<script setup>
import { ref } from 'vue';
import { useI18nText } from '../../i18n';

defineOptions({ inheritAttrs: false });
const props = defineProps({ id: { type: String, required: true } });
const emit = defineEmits(['input', 'change']);
const { t } = useI18nText();
const input = ref(null);
const fileName = ref('');
function onInput(event) {
    fileName.value = event.target.files?.[0]?.name || '';
    emit('input', event);
}
function clear() {
    if (input.value) input.value.value = '';
    fileName.value = '';
}
defineExpose({ clear });
</script>

<template>
    <div class="app-file-input form-control p-0 d-flex align-items-center">
        <input :id="props.id" ref="input" v-bind="$attrs" class="app-file-input__native" type="file" :aria-describedby="`${props.id}-filename`" @input="onInput" @change="emit('change', $event)">
        <label :for="props.id" class="app-file-input__button">{{ t('choose_file', 'Chọn tệp') }}</label>
        <span :id="`${props.id}-filename`" class="app-file-input__name" aria-live="polite">{{ fileName || t('no_file_chosen', 'Chưa chọn tệp') }}</span>
    </div>
</template>

<style scoped>
.app-file-input { min-width: 0; overflow: hidden; }
.app-file-input:focus-within { border-color: #86b7fe; outline: 0; box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25); }
.app-file-input__native { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
.app-file-input__button { flex: none; padding: .375rem .75rem; margin: 0 .75rem 0 0; background: #e9ecef; border-right: 1px solid #dee2e6; cursor: pointer; }
.app-file-input__name { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; padding-right: .75rem; }
</style>
