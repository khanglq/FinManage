<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import AppModal from '../Ui/AppModal.vue';
import { useI18nText } from '../../i18n';
import { dirtyRegistry } from '../../navigation/dirtyRegistry';
import { requestGuardedAction } from '../../navigation/dirtyNavigation';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
    size: { type: String, default: 'lg' },
    processing: { type: Boolean, default: false },
    submitText: { type: String, default: '' },
    testid: { type: String, default: '' },
    guardForm: { type: Object, default: null },
    backText: { type: String, default: '' },
});
const emit = defineEmits(['close', 'submit', 'back']);
const formId = computed(() => `${props.testid || 'app-modal'}-form`);
const { t } = useI18nText();
const page = usePage();
const formElement = ref(null);
let initialSnapshot = null;
let lastFocused = null;
const options = computed(() => Object.values(page.props.availableScopes?.groups || {})
    .flat().filter(item => !item.isActive && item.href));

function snapshot() {
    return JSON.stringify(props.guardForm?.data?.() ?? {}, (_, value) => value instanceof File
        ? { name: value.name, size: value.size, lastModified: value.lastModified, type: value.type }
        : value);
}

const guard = {
    isDirty: () => props.show && initialSnapshot !== null && snapshot() !== initialSnapshot,
    focus: () => (lastFocused?.isConnected ? lastFocused : formElement.value?.querySelector('input, select, textarea, button'))?.focus(),
};
const unregister = dirtyRegistry.register(guard);
watch(() => props.show, async show => {
    initialSnapshot = null;
    lastFocused = null;
    if (show) {
        await nextTick();
        if (props.show) initialSnapshot = snapshot();
    }
}, { immediate: true });
onBeforeUnmount(unregister);

function close() { requestGuardedAction(() => emit('close'), guard.isDirty); }
function rememberFocus(event) {
    lastFocused = event.target;
    dirtyRegistry.activate(guard);
}
function changeScope(event) {
    const href = event.target.value;
    event.target.value = '';
    if (href) requestGuardedAction(() => router.visit(href));
}
</script>

<template>
    <AppModal :show="show" :title="title" :size="size" :testid="testid" @close="close">
        <form :id="formId" ref="formElement" class="modal-form-grid" @focusin="rememberFocus" @submit.prevent="emit('submit')">
            <slot />
        </form>
        <template #footer>
            <select v-if="options.length" class="form-select w-auto me-auto" :aria-label="t('change_workspace', 'Chuyển vùng làm việc')" data-testid="modal-scope-switcher" @change="changeScope">
                <option value="">{{ t('change_workspace', 'Chuyển vùng làm việc') }}</option>
                <option v-for="option in options" :key="`${option.kind}-${option.id}`" :value="option.href">{{ option.name }}</option>
            </select>
            <button class="btn btn-light" type="button" data-testid="modal-cancel-action" @click="close">{{ t('cancel', 'Cancel') }}</button>
            <button v-if="backText" class="btn btn-outline-secondary" type="button" :disabled="processing" data-testid="modal-back-action" @click="emit('back')">{{ backText }}</button>
            <button class="btn btn-primary" :form="formId" :disabled="processing" data-testid="modal-primary-action">{{ submitText || t('save', 'Save') }}</button>
        </template>
    </AppModal>
</template>
