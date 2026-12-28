<script setup>
import { useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import FormField from '../../Components/Form/FormField.vue';
import ScopeTimezoneSettings from '../../Components/Scope/ScopeTimezoneSettings.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    project: { type: Object, required: true },
    version: { type: String, required: true },
    can_edit: { type: Boolean, default: false },
});
const { t } = useI18nText();
const form = useForm({ name: props.project.name, status: props.project.status, version: props.version });
function save() {
    if (!props.can_edit) return;
    form.patch(`/projects/${encodeURIComponent(props.project.code)}/settings`, {
        preserveScroll: true,
        onSuccess: page => {
            form.defaults({ name: page.props.project.name, status: page.props.project.status, version: page.props.version });
            form.reset();
        },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('project_settings')" :subtitle="project.name">
        <ContentCard :title="t('project_settings')">
            <ScopeTimezoneSettings />
            <p class="text-muted">{{ t('project_settings_lifecycle_help') }}</p>
            <div v-if="!can_edit" class="alert alert-info" role="status">{{ t('project_settings_parent_read_only') }}</div>
            <div v-if="form.errors.version" class="alert alert-danger" role="alert">{{ form.errors.version }}</div>
            <form data-testid="project-settings-form" @submit.prevent="save">
                <FormField id="project-settings-name" :label="t('name')" :error="form.errors.name" required>
                    <input id="project-settings-name" v-model="form.name" class="form-control" maxlength="255" required :disabled="!can_edit || form.processing">
                </FormField>
                <FormField id="project-settings-status" :label="t('status')" :error="form.errors.status" required>
                    <select id="project-settings-status" v-model="form.status" class="form-select" :disabled="!can_edit || form.processing">
                        <option value="active">{{ t('project_status_active') }}</option>
                        <option value="paused">{{ t('project_status_paused') }}</option>
                        <option value="completed">{{ t('project_status_completed') }}</option>
                        <option value="archived">{{ t('project_status_archived') }}</option>
                    </select>
                </FormField>
                <button class="btn btn-primary" type="submit" :disabled="!can_edit || form.processing || !form.isDirty" data-testid="project-settings-save">{{ t('save') }}</button>
            </form>
        </ContentCard>
    </AuthenticatedLayout>
</template>
