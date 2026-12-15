<script setup>
import { computed } from 'vue';

const props = defineProps({
    type: { type: String, default: 'button' },
    variant: { type: String, default: 'primary' },
    size: { type: String, default: 'sm' },
    disabled: { type: Boolean, default: false },
});

const buttonClass = computed(() => [
    'btn',
    `btn-${props.variant}`,
    props.size ? `btn-${props.size}` : '',
]);
</script>

<template>
    <button :type="type" :class="buttonClass" :disabled="disabled">
        <span class="d-inline-flex align-items-center gap-2">
            <slot />
        </span>
    </button>
</template>
