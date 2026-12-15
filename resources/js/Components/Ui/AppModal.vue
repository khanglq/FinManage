<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { X } from '@lucide/vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
    size: { type: String, default: 'lg' },
    testid: { type: String, default: '' },
});
const emit = defineEmits(['close', 'opened', 'closed']);
const { t } = useI18nText();
const modal = ref(null);
let opener = null;

const dialogClass = computed(() => ({
    'modal-sm': props.size === 'sm',
    'modal-lg': props.size === 'lg',
    'modal-xl': props.size === 'xl',
}));

watch(() => props.show, async (show, wasShown) => {
    if (show) opener = document.activeElement;
    document.body.classList.toggle('modal-open', show);
    emit(show ? 'opened' : 'closed');
    await nextTick();
    if (show && props.show) modal.value?.querySelector('[data-testid="modal-close"]')?.focus();
    if (!show && wasShown && opener?.isConnected) opener.focus();
}, { immediate: true });

onBeforeUnmount(() => {
    document.body.classList.remove('modal-open');
});

function close() {
    emit('close');
}

function onKeydown(event) {
    if (event.defaultPrevented) return;
    if (event.key === 'Escape') {
        const expandedPicker = event.target.closest('[role="combobox"][aria-expanded="true"]');
        if (expandedPicker) {
            requestAnimationFrame(() => {
                if (props.show && modal.value && !modal.value.contains(document.activeElement)) {
                    modal.value.focus();
                }
            });
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        close();
        return;
    }
    if (event.key !== 'Tab') return;
    const elements = [...modal.value.querySelectorAll(
        'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
    )].filter(element => element.tabIndex >= 0 && element.getClientRects().length && !element.closest('[inert]'));
    if (!elements.length) {
        event.preventDefault();
        modal.value.focus();
        return;
    }
    const first = elements[0];
    const last = elements[elements.length - 1];
    if (event.shiftKey && (document.activeElement === first || !modal.value.contains(document.activeElement))) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && (document.activeElement === last || !modal.value.contains(document.activeElement))) {
        event.preventDefault();
        first.focus();
    }
}
</script>

<template>
    <Teleport to="body">
        <div v-if="show" class="app-modal-backdrop" @click.self="close">
            <div ref="modal" class="modal d-block" tabindex="-1" role="dialog" aria-modal="true" :data-testid="testid || undefined" @keydown="onKeydown">
                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable" :class="dialogClass">
                    <div class="modal-content v-modal-custom">
                        <div class="modal-header">
                            <h2 class="modal-title h5 fw-semibold">{{ title }}</h2>
                            <button class="btn btn-icon btn-sm btn-light ms-auto" type="button" :title="t('close', 'Close')" data-testid="modal-close" @click="close">
                                <X :size="18" />
                            </button>
                        </div>
                        <div class="modal-body">
                            <slot />
                        </div>
                        <div v-if="$slots.footer" class="modal-footer">
                            <slot name="footer" />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>
