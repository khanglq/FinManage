<script setup>
defineProps({
    type: { type: String, default: 'button' },
    title: { type: String, required: true },
    variant: { type: String, default: 'outline-secondary' },
    size: { type: String, default: 'sm' },
    disabled: { type: Boolean, default: false },
});
</script>

<template>
    <button
        :type="type"
        class="btn btn-icon"
        :class="[`btn-${variant}`, size ? `btn-${size}` : '']"
        :title="title"
        :aria-label="title"
        :disabled="disabled"
    >
        <slot />
    </button>
</template>
