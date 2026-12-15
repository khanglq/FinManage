<script setup>
import { computed } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { Save } from '@lucide/vue';
import AppSelect from '../Form/AppSelect.vue';
import FormField from '../Form/FormField.vue';
import AppButton from '../Ui/AppButton.vue';
import { useI18nText } from '../../i18n';
import { useDirtyForm } from '../../composables/useDirtyForm';

const props = defineProps({
    teamId: { type: String, required: true },
    settings: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    subCategories: { type: Array, default: () => [] },
});

const { t } = useI18nText();
const form = useForm({
    default_contribution_account_id: props.settings.default_contribution_account_id
        ? String(props.settings.default_contribution_account_id)
        : '',
    default_contribution_sub_category_id: props.settings.default_contribution_sub_category_id
        ? String(props.settings.default_contribution_sub_category_id)
        : '',
});
const rememberFormFocus = useDirtyForm(form);
const accountOptions = computed(() => props.accounts.map((item) => ({
    value: String(item.id),
    label: item.name,
})));
const categoryOptions = computed(() => props.subCategories.map((item) => ({
    value: String(item.id),
    label: `${item.category?.name || ''} / ${item.name}`,
})));

function submit() {
    form.put(`/teams/${encodeURIComponent(props.teamId)}/contribution-settings`, {
        preserveScroll: true,
    });
}
</script>

<template>
    <form class="row g-3 align-items-end" data-testid="team-contribution-settings-form" @focusin="rememberFormFocus" @submit.prevent="submit">
        <div class="col-lg-5">
            <FormField id="team-contribution-default-account" :label="t('team_contribution_default_account', 'Account nhận đóng quỹ')" :error="form.errors.default_contribution_account_id" required>
                <AppSelect
                    id="team-contribution-default-account"
                    v-model="form.default_contribution_account_id"
                    :options="accountOptions"
                    searchable
                    testid="team-contribution-default-account-select"
                />
            </FormField>
        </div>
        <div class="col-lg-5">
            <FormField id="team-contribution-default-category" :label="t('team_contribution_default_category', 'Category thu đóng quỹ')" :error="form.errors.default_contribution_sub_category_id" required>
                <AppSelect
                    id="team-contribution-default-category"
                    v-model="form.default_contribution_sub_category_id"
                    :options="categoryOptions"
                    searchable
                    testid="team-contribution-default-category-select"
                />
            </FormField>
        </div>
        <div class="col-lg-2 d-grid">
            <AppButton type="submit" :disabled="form.processing">
                <Save :size="15" />
                {{ t('save', 'Lưu') }}
            </AppButton>
        </div>
    </form>
</template>
