<script setup>
defineProps({
    dense: { type: Boolean, default: false },
});
</script>

<template>
    <form class="filter-bar" :class="{ 'filter-bar-dense': dense }">
        <slot />
        <div v-if="$slots.actions" class="filter-actions">
            <slot name="actions" />
        </div>
    </form>
</template>
