<script setup>
import { nextTick, ref, watch } from 'vue';
import { dirtyNavigation, leavePage, stayOnPage } from '../../navigation/dirtyNavigation';
import { useI18nText } from '../../i18n';

const dialog = ref(null);
const stayButton = ref(null);
const { t } = useI18nText();
watch(() => dirtyNavigation.pending, async pending => {
    await nextTick();
    if (pending && !dialog.value?.open) {
        dialog.value?.showModal();
        stayButton.value?.focus();
    } else if (!pending && dialog.value?.open) {
        dialog.value.close();
    }
});
</script>

<template>
    <dialog ref="dialog" class="dirty-navigation-dialog" aria-labelledby="dirty-navigation-title" @cancel.prevent="stayOnPage">
        <h2 id="dirty-navigation-title" class="h5">{{ t('unsaved_changes_title', 'Thay đổi chưa lưu') }}</h2>
        <p>{{ t('unsaved_changes_message', 'Bạn có thay đổi chưa lưu. Nếu rời đi, dữ liệu đang nhập sẽ bị bỏ.') }}</p>
        <div class="d-flex justify-content-end gap-2">
            <button ref="stayButton" class="btn btn-light" type="button" data-testid="dirty-stay" @click="stayOnPage">{{ t('stay', 'Ở lại') }}</button>
            <button class="btn btn-primary" type="button" data-testid="dirty-leave" @click="leavePage">{{ t('leave', 'Rời đi') }}</button>
        </div>
    </dialog>
</template>
