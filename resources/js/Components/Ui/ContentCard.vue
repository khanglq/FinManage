<script setup>
defineProps({
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    flush: { type: Boolean, default: false },
});
</script>

<template>
    <section class="content-card">
        <div v-if="title || subtitle || $slots.actions" class="content-card-header">
            <div>
                <h2 v-if="title" class="content-card-title">{{ title }}</h2>
                <p v-if="subtitle" class="content-card-subtitle">{{ subtitle }}</p>
            </div>
            <div v-if="$slots.actions" class="content-card-actions">
                <slot name="actions" />
            </div>
        </div>
        <div :class="flush ? 'content-card-body p-0' : 'content-card-body'">
            <slot />
        </div>
    </section>
</template>
