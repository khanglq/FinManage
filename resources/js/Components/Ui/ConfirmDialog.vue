<script setup>
import { computed } from 'vue';
import { AlertTriangle } from '@lucide/vue';
import AppModal from './AppModal.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
    message: { type: String, default: '' },
    confirmText: { type: String, default: '' },
    tone: { type: String, default: 'danger' },
});
const emit = defineEmits(['confirm', 'cancel']);
const buttonClass = computed(() => props.tone === 'danger' ? 'btn-danger' : 'btn-primary');
const iconClass = computed(() => props.tone === 'danger' ? 'bg-danger-subtle text-danger' : 'bg-primary-subtle text-primary');
const { t } = useI18nText();
</script>

<template>
    <AppModal
        :show="show"
        :title="title || t('confirm_action', 'Xác nhận thao tác')"
        size="sm"
        testid="confirm-dialog"
        @close="emit('cancel')"
    >
        <div class="d-flex align-items-start gap-3">
            <span class="confirm-dialog-icon" :class="iconClass" aria-hidden="true">
                <AlertTriangle :size="20" />
            </span>
            <p class="text-body-secondary mb-0 pt-1">{{ message }}</p>
        </div>
        <slot />

        <template #footer>
            <button class="btn btn-light" type="button" data-testid="confirm-dialog-cancel" @click="emit('cancel')">
                {{ t('cancel', 'Hủy') }}
            </button>
            <button class="btn" :class="buttonClass" type="button" data-testid="confirm-dialog-confirm" @click="emit('confirm')">
                {{ confirmText || t('confirm', 'Xác nhận') }}
            </button>
        </template>
    </AppModal>
</template>
