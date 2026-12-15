<script setup>
defineProps({
    empty: { type: Boolean, default: false },
    tableClass: { type: [String, Array, Object], default: '' },
});
</script>

<template>
    <div class="data-table-shell">
        <div v-if="$slots.toolbar" class="data-table-toolbar">
            <slot name="toolbar" />
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0" :class="tableClass">
                <slot />
            </table>
        </div>
        <div v-if="empty" class="table-empty-slot">
            <slot name="empty" />
        </div>
        <div v-if="$slots.pagination" class="data-table-pagination">
            <slot name="pagination" />
        </div>
    </div>
</template>
