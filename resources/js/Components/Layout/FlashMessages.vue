<script setup>
import AppToastStack from './AppToastStack.vue';

defineProps({
    flash: {
        type: Object,
        default: () => ({}),
    },
});
</script>

<template>
    <AppToastStack :flash="flash" />
</template>
