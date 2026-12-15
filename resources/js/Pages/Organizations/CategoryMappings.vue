<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Link2, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import { useI18nText } from '../../i18n';
import { useDirtyForm } from '../../composables/useDirtyForm';

const props = defineProps({
    organization: { type: Object, required: true },
    projects: { type: Array, default: () => [] },
    source_sub_categories: { type: Array, default: () => [] },
    target_sub_categories: { type: Array, default: () => [] },
    mappings: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const pendingDelete = ref(null);
const deleteReason = ref('');
const form = useForm({
    source_sub_category_id: '',
    target_sub_category_id: '',
    effective_from: '',
    effective_to: '',
    reason: '',
});
const rememberFormFocus = useDirtyForm(form);
const sourceOptions = computed(() => props.source_sub_categories.map((item) => ({
    value: String(item.id),
    label: item.display_name || item.name,
})));
const targetOptions = computed(() => props.target_sub_categories.map((item) => ({
    value: String(item.id),
    label: item.display_name || item.name,
})));
const organizationRoutes = computed(() => props.organization.routes || {
    category_mappings: '/organizations/default-organization/category-mappings',
});

function submit() {
    form.post(organizationRoutes.value.category_mappings, {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function confirmDelete(mapping) {
    deleteReason.value = '';
    pendingDelete.value = mapping;
}

function deleteMapping() {
    if (!pendingDelete.value) return;
    router.delete(`${organizationRoutes.value.category_mappings}/${pendingDelete.value.id}`, {
        data: { reason: deleteReason.value },
        preserveScroll: true,
        onFinish: () => { pendingDelete.value = null; },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('organization_category_mappings', 'Organization category mappings')" :subtitle="organization.name">
        <div class="row g-3">
            <div class="col-xl-4">
                <ContentCard :title="t('create_category_mapping', 'Create mapping')">
                    <form class="d-grid gap-3" data-testid="organization-category-mapping-form" @focusin="rememberFormFocus" @submit.prevent="submit">
                        <FormField id="mapping-source-sub-category" :label="t('source_sub_category', 'Source sub-category')" :error="form.errors.source_sub_category_id" required>
                            <AppSelect id="mapping-source-sub-category" v-model="form.source_sub_category_id" :options="sourceOptions" searchable testid="mapping-source-sub-category-select" />
                        </FormField>
                        <FormField id="mapping-target-sub-category" :label="t('target_sub_category', 'Target sub-category')" :error="form.errors.target_sub_category_id" required>
                            <AppSelect id="mapping-target-sub-category" v-model="form.target_sub_category_id" :options="targetOptions" searchable testid="mapping-target-sub-category-select" />
                        </FormField>
                        <FormField id="mapping-reason" :label="t('report_change_reason', 'Lý do thay đổi (không bắt buộc)')" :error="form.errors.reason">
                            <input id="mapping-reason" v-model="form.reason" class="form-control" maxlength="1000">
                        </FormField>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <FormField id="mapping-effective-from" :label="t('effective_from', 'Effective from')" :error="form.errors.effective_from">
                                    <input id="mapping-effective-from" v-model="form.effective_from" class="form-control" type="date" data-testid="mapping-effective-from">
                                </FormField>
                            </div>
                            <div class="col-md-6">
                                <FormField id="mapping-effective-to" :label="t('effective_to', 'Effective to')" :error="form.errors.effective_to">
                                    <input id="mapping-effective-to" v-model="form.effective_to" class="form-control" type="date" data-testid="mapping-effective-to">
                                </FormField>
                            </div>
                        </div>
                        <button class="btn btn-primary d-inline-flex align-items-center justify-content-center gap-2" type="submit" :disabled="form.processing" data-testid="mapping-submit">
                            <Plus :size="16" /> {{ t('save_mapping', 'Save mapping') }}
                        </button>
                    </form>
                </ContentCard>
            </div>

            <div class="col-xl-8">
                <ContentCard :title="t('category_mapping_list', 'Mapping list')" flush>
                    <DataTableShell :empty="mappings.length === 0">
                        <thead>
                            <tr>
                                <th>{{ t('project', 'Project') }}</th>
                                <th>{{ t('source', 'Source') }}</th>
                                <th>{{ t('target', 'Target') }}</th>
                                <th>{{ t('effective_period', 'Effective period') }}</th>
                                <th class="text-end">{{ t('actions', 'Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="mapping in mappings" :key="mapping.id" data-testid="category-mapping-row">
                                <td>{{ mapping.source?.project?.code || mapping.source?.project?.name || t('project', 'Project') }}</td>
                                <td>
                                    <span class="d-inline-flex align-items-center gap-2">
                                        <Link2 :size="15" />
                                        {{ mapping.source?.category }} / {{ mapping.source?.name }}
                                    </span>
                                </td>
                                <td>{{ mapping.target?.category }} / {{ mapping.target?.name }}</td>
                                <td>{{ mapping.effective_from || '*' }} - {{ mapping.effective_to || '*' }}</td>
                                <td class="text-end">
                                    <button class="btn btn-sm btn-outline-danger" type="button" :title="t('delete', 'Delete')" @click="confirmDelete(mapping)">
                                        <Trash2 :size="15" />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                        <template #empty>
                            <EmptyState :title="t('empty_category_mappings', 'No category mappings yet')" />
                        </template>
                    </DataTableShell>
                </ContentCard>
            </div>
        </div>

        <ConfirmDialog
            :show="Boolean(pendingDelete)"
            :message="t('confirm_delete_category_mapping', 'Delete this category mapping?')"
            :confirm-text="t('delete', 'Delete')"
            @cancel="pendingDelete = null"
            @confirm="deleteMapping"
        >
            <FormField id="mapping-delete-reason" class="mt-3" :label="t('report_change_reason', 'Lý do thay đổi (không bắt buộc)')">
                <input id="mapping-delete-reason" v-model="deleteReason" class="form-control" maxlength="1000">
            </FormField>
        </ConfirmDialog>
    </AuthenticatedLayout>
</template>
