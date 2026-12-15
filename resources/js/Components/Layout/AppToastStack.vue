<script setup>
import { computed, onBeforeUnmount, reactive, watch } from 'vue';
import { X } from '@lucide/vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    flash: {
        type: Object,
        default: () => ({}),
    },
});

const { t } = useI18nText();
const visible = reactive({ success: null, error: null });
const timers = {};
const hasToast = computed(() => Boolean(visible.success || visible.error));

function clearTimer(type) {
    if (timers[type]) {
        window.clearTimeout(timers[type]);
        timers[type] = null;
    }
}

function close(type) {
    clearTimer(type);
    visible[type] = null;
}

function schedule(type, message) {
    clearTimer(type);
    visible[type] = message || null;

    if (message) {
        timers[type] = window.setTimeout(() => close(type), 5500);
    }
}

watch(
    () => [props.flash.success, props.flash.error],
    ([success, error]) => {
        schedule('success', success);
        schedule('error', error);
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    clearTimer('success');
    clearTimer('error');
});
</script>

<template>
    <div v-if="hasToast" class="toast-stack" data-testid="toast-stack" aria-live="polite">
        <div v-if="visible.success" class="app-toast app-toast-success">
            <div class="app-toast-icon">✓</div>
            <div class="app-toast-content">
                <strong>{{ t('success', 'Thành công') }}</strong>
                <span>{{ visible.success }}</span>
            </div>
            <button class="btn btn-icon btn-sm btn-light app-toast-close" type="button" data-testid="toast-close-success" :aria-label="t('close', 'Đóng')" @click="close('success')">
                <X :size="15" />
            </button>
        </div>
        <div v-if="visible.error" class="app-toast app-toast-danger">
            <div class="app-toast-icon">!</div>
            <div class="app-toast-content">
                <strong>{{ t('error', 'Lỗi') }}</strong>
                <span>{{ visible.error }}</span>
            </div>
            <button class="btn btn-icon btn-sm btn-light app-toast-close" type="button" data-testid="toast-close-error" :aria-label="t('close', 'Đóng')" @click="close('error')">
                <X :size="15" />
            </button>
        </div>
    </div>
</template>
