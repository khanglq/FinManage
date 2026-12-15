<script setup>
import Multiselect from '@vueform/multiselect';
import { nextTick, ref } from 'vue';

defineProps({
    modelValue: { type: [String, Number, Boolean], default: '' },
    options: { type: Array, default: () => [] },
    id: { type: String, required: true },
    placeholder: { type: String, default: '' },
    searchable: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
    canClear: { type: Boolean, default: false },
    canDeselect: { type: Boolean, default: false },
    trackBy: { type: [String, Array], default: 'label' },
    strict: { type: Boolean, default: false },
    testid: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue']);
const root = ref(null);

async function revealModalOptions() {
    await nextTick();
    const modalBody = root.value?.closest('.modal-body');
    const dropdown = root.value?.querySelector('.multiselect-dropdown');
    if (!modalBody || !dropdown) return;

    requestAnimationFrame(() => dropdown.scrollIntoView({ block: 'nearest' }));
}
</script>

<template>
    <div ref="root" class="app-select" :data-testid="testid || undefined">
        <Multiselect
            :id="id"
            :model-value="modelValue"
            :options="options"
            value-prop="value"
            label="label"
            :track-by="trackBy"
            :strict="strict"
            :placeholder="placeholder"
            :searchable="searchable"
            :disabled="disabled"
            :can-clear="canClear"
            :can-deselect="canDeselect"
            :aria-label="placeholder"
            @open="revealModalOptions"
            @update:model-value="emit('update:modelValue', $event)"
        />
    </div>
</template>
