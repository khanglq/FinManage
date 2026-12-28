<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { FolderKanban, Pencil, RotateCcw, Search, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import ScopeCurrencyField from '../../Components/Scope/ScopeCurrencyField.vue';
import BusinessTimezoneField from '../../Components/Form/BusinessTimezoneField.vue';
import ScopeCreationReview from '../../Components/Scope/ScopeCreationReview.vue';
import { resolveCreationChoices } from '../../scopes/scopeCreationReview';
import { useI18nText } from '../../i18n';

const props = defineProps({
    projects: { type: Array, default: () => [] },
    organizations: { type: Array, default: () => [] },
    timezone_options: { type: Array, default: () => [] },
    default_timezone: { type: String, default: '' },
    filters: { type: Object, default: () => ({ search: '', status: 'current' }) },
});
const page = usePage();
const { t } = useI18nText();

const editingId = ref(null);
const showFormModal = ref(false);
const reviewing = ref(false);
const reviewChoices = ref({});
const pendingConfirmation = ref(null);
const searchFilter = ref(props.filters.search || '');
const statusFilter = ref(props.filters.status || 'current');
const form = useForm({
    organization_id: '',
    business_timezone: '', currency: '',
    scope_settings_version: null,
    name: '',
    code: '',
    description: '',
    status: 'active',
    color: '#2563eb',
    starts_at: '',
    ends_at: '',
    date_resolutions: {},
    creation_request_id: '',
});
const dateChoices = ref({});
function resetDateChoice(field) {
    const { [field]: ignored, ...remaining } = form.date_resolutions;
    form.date_resolutions = remaining;
    dateChoices.value = { ...dateChoices.value, [field]: { time: '00:00', candidates: [], message: '', loading: false } };
}
function resetAllDateChoices() {
    form.date_resolutions = {};
    dateChoices.value = {};
    for (const field of ['starts_at', 'ends_at']) resetDateChoice(field);
}
async function findDateChoices(field) {
    const state = dateChoices.value[field];
    const date = form[field];
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    const context = `${editingId.value || ''}|${form.organization_id}|${form.business_timezone}|${form.scope_settings_version}`;
    if (!date || !time) return;
    const { [field]: ignored, ...remaining } = form.date_resolutions;
    form.date_resolutions = remaining;
    state.loading = true; state.message = ''; state.candidates = [];
    try {
        const url = editingId.value ? `/projects/${encodeURIComponent(editingId.value)}/project-date-resolution` : '/projects/date-resolution';
        const params = { date, time, scope_settings_version: form.scope_settings_version };
        if (!editingId.value) Object.assign(params, { organization_id: form.organization_id, business_timezone: form.business_timezone || null });
        const { data } = await axios.get(url, { params });
        if (dateChoices.value[field] !== state || form[field] !== date || state.time !== time.slice(0, 5)
            || context !== `${editingId.value || ''}|${form.organization_id}|${form.business_timezone}|${form.scope_settings_version}`) return;
        if (!data.date_exists) state.message = t('scope_date_choice_skipped_date');
        else if (data.midnight_candidates.length === 1) state.message = t('scope_date_choice_not_needed');
        else if (!data.candidates.length) state.message = t('scope_date_choice_no_time');
        else { state.candidates = data.candidates; state.message = t(data.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing'); }
    } catch (error) {
        state.message = error.response?.data?.errors?.scope_settings_version?.[0] || error.response?.data?.errors?.time?.[0] || t('scope_date_choice_failed');
    } finally { state.loading = false; }
}
function selectDateChoice(field, offset) {
    form.date_resolutions = { ...form.date_resolutions, [field]: { time: `${dateChoices.value[field].time}:00`, offset_seconds: Number(offset) } };
}
function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+'; const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}

const statusLabels = computed(() => ({
    active: t('project_status_active', 'Đang chạy'),
    paused: t('project_status_paused', 'Tạm dừng'),
    completed: t('project_status_completed', 'Hoàn tất'),
    archived: t('project_status_archived', 'Đã lưu trữ'),
}));
const statusTones = {
    active: 'success',
    paused: 'warning',
    completed: 'info',
    archived: 'neutral',
};
const statusOptions = computed(() => Object.entries(statusLabels.value).map(([value, label]) => ({
    value,
    label,
})));
const listStatusOptions = computed(() => [
    { value: 'current', label: t('project_filter_current', 'Project hiện tại') },
    ...statusOptions.value,
]);
const activeCount = computed(() => props.projects.filter((project) => project.status === 'active').length);
const pausedCount = computed(() => props.projects.filter((project) => project.status === 'paused').length);
const suggestedTimezone = computed(() => {
    const organization = props.organizations.find(item => String(item.id) === form.organization_id);
    return organization ? (organization.business_timezone || '') : props.default_timezone;
});
const reviewRows = computed(() => [
    { label: t('parent_organization'), value: props.organizations.find(item => String(item.id) === form.organization_id)?.name },
    { label: t('project_name'), value: form.name }, { label: t('project_code'), value: form.code },
    { label: t('description'), value: form.description }, { label: t('status'), value: statusLabels.value[form.status] },
    { label: t('color'), value: form.color }, { label: t('starts_at'), value: form.starts_at }, { label: t('ends_at'), value: form.ends_at },
    { label: t('data_owner'), value: page.props.auth?.user?.name },
    { label: t('business_timezone'), value: reviewChoices.value.business_timezone },
    { label: t('scope_currency_label'), value: reviewChoices.value.currency },
]);

function resetEditor() {
    editingId.value = null;
    form.reset();
    resetAllDateChoices();
    form.clearErrors();
    reviewing.value = false;
}

function openCreate() {
    if (! props.organizations.length) {
        return;
    }

    resetEditor();
    form.creation_request_id = crypto.randomUUID();
    const requested = new URLSearchParams((page.url || '').split('?')[1] || '').get('organization_code');
    const organization = props.organizations.find((item) => item.code?.toLowerCase() === requested?.toLowerCase());
    form.organization_id = organization ? String(organization.id) : '';
    form.scope_settings_version = organization?.settings_version ?? null;
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    if (form.processing) return;
    const options = { preserveScroll: true, onSuccess: closeModal, onError: () => { reviewing.value = false; } };

    if (editingId.value) {
        form.transform(data => data).patch(`/projects/${encodeURIComponent(editingId.value)}`, options);
        return;
    }

    if (!reviewing.value) {
        reviewChoices.value = resolveCreationChoices(form, suggestedTimezone.value, page.props.scopeCurrencyOptions?.default);
        reviewing.value = true;
        return;
    }
    form.transform(data => ({ ...data, ...reviewChoices.value })).post('/projects', options);
}

function edit(project) {
    if (! project.can_update) {
        return;
    }

    resetEditor();
    editingId.value = project.code;
    form.scope_settings_version = project.settings_version;
    form.name = project.name;
    form.code = project.code || '';
    form.description = project.description || '';
    form.status = project.status || 'active';
    form.color = project.color || '#2563eb';
    form.starts_at = project.starts_at || '';
    form.ends_at = project.ends_at || '';
    showFormModal.value = true;
}

function destroyProject(project) {
    if (! project.can_delete) {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_delete_project', 'Lưu trữ project ":name"? Project có dữ liệu tài chính sẽ không thể xoá.').replace(':name', project.name),
        confirmText: t('archive', 'Lưu trữ'),
        action: () => router.delete(`/projects/${encodeURIComponent(project.code)}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function applyFilters() {
    router.get('/projects', {
        search: searchFilter.value || undefined,
        status: statusFilter.value === 'current' ? undefined : statusFilter.value,
    }, {
        preserveState: true,
        replace: true,
    });
}

function resetFilters() {
    searchFilter.value = '';
    statusFilter.value = 'current';
    router.get('/projects', {}, { preserveState: true, replace: true });
}

function openCreateFromQuery(url) {
    const params = new URLSearchParams((url || '').split('?')[1] || '');

    if (params.get('create') && props.organizations.length) {
        openCreate();
    }
}

watch(() => form.organization_id, (id) => {
    if (! editingId.value) {
        resetAllDateChoices();
        form.scope_settings_version = props.organizations.find(item => String(item.id) === id)?.settings_version ?? null;
    }
});
watch(() => form.business_timezone, () => { if (!editingId.value) resetAllDateChoices(); });
watch(() => page.url, openCreateFromQuery, { immediate: true });
</script>

<template>
    <AuthenticatedLayout :title="t('projects', 'Dự án')" :subtitle="t('projects_subtitle', 'Quản lý project, quyền truy cập và dữ liệu tài chính theo project')">
        <div data-testid="project-list-page">
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('project_total', 'Tổng project')" :value="projects.length" tone="info" :icon="FolderKanban" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('project_active_total', 'Project đang chạy')" :value="activeCount" tone="success" :icon="FolderKanban" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('project_paused_total', 'Project tạm dừng')" :value="pausedCount" tone="warning" :icon="FolderKanban" :money="false" />
            </div>
        </div>

        <ContentCard :title="t('project_list', 'Danh sách project')" :subtitle="t('project_list_subtitle', 'Project là lớp quản lý bổ sung bên cạnh phạm vi global hiện có')" flush>
            <DataTableShell :empty="projects.length === 0" data-testid="project-table">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <button v-if="organizations.length" class="btn btn-primary btn-sm" type="button" data-testid="project-create-action" @click="openCreate">
                                {{ t('add_project', 'Thêm project') }}
                            </button>
                        </template>
                        <form class="project-list-filters" data-testid="project-list-filters" @submit.prevent="applyFilters">
                            <input
                                v-model="searchFilter"
                                class="form-control form-control-sm project-search-filter"
                                type="search"
                                :placeholder="t('search_projects', 'Tìm project')"
                                data-testid="project-search-filter"
                            >
                            <AppSelect
                                id="project-list-status"
                                v-model="statusFilter"
                                class="project-status-filter"
                                :options="listStatusOptions"
                                :placeholder="t('project_status_filter', 'Lọc trạng thái project')"
                                testid="project-status-filter"
                            />
                            <button class="btn btn-sm btn-outline-primary project-filter-button" type="submit" :title="t('filter', 'Lọc')" data-testid="project-filter-action" :aria-label="t('filter', 'Lọc')">
                                <Search :size="15" />
                            </button>
                            <button class="btn btn-sm btn-outline-secondary project-filter-button" type="button" :title="t('clear_filters', 'Xóa lọc')" data-testid="project-reset-filter-action" :aria-label="t('clear_filters', 'Xóa lọc')" @click="resetFilters">
                                <RotateCcw :size="15" />
                            </button>
                        </form>
                    </TableToolbar>
                </template>

                <thead>
                    <tr>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('code', 'Mã') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th>{{ t('date_range', 'Thời gian') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="project in projects" :key="project.id" :data-testid="`project-row-${project.id}`">
                        <td>
                            <div class="d-flex align-items-start gap-2">
                                <span class="project-color-swatch" :style="{ backgroundColor: project.color || '#64748b' }" aria-hidden="true" />
                                <div>
                                    <Link v-if="project.entry_url" :href="project.entry_url" class="fw-semibold">{{ project.name }}</Link>
                                    <span v-else class="fw-semibold">{{ project.name }}</span>
                                    <div v-if="project.description" class="small text-muted">{{ project.description }}</div>
                                </div>
                            </div>
                        </td>
                        <td class="text-uppercase">{{ project.code || '—' }}</td>
                        <td>
                            <StatusBadge :tone="statusTones[project.status] || 'neutral'">
                                {{ statusLabels[project.status] || project.status || '—' }}
                            </StatusBadge>
                        </td>
                        <td>{{ project.starts_at || '—' }} <span class="text-muted">→</span> {{ project.ends_at || '—' }}</td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <button v-if="project.can_update && !project.is_deleted" class="btn btn-sm btn-outline-primary" type="button" :title="t('edit', 'Sửa')" :data-testid="`project-edit-${project.id}`" @click="edit(project)">
                                    <Pencil :size="15" />
                                </button>
                                <button v-if="project.can_delete && !project.is_deleted" class="btn btn-sm btn-outline-danger" type="button" :title="t('archive', 'Lưu trữ')" :data-testid="`project-delete-${project.id}`" @click="destroyProject(project)">
                                    <Trash2 :size="15" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_projects', 'Chưa có project')" :message="t('empty_projects_message', 'Tạo project đầu tiên để bắt đầu quản lý tài chính theo phạm vi riêng.')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? projects.some(project => project.code === editingId && project.can_update) : organizations.length > 0)"
            :title="editingId ? t('edit_project', 'Sửa project') : t('add_project', 'Thêm project')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t(reviewing ? 'scope_creation_confirm_action' : 'scope_creation_review_action')"
            :back-text="reviewing && !editingId ? t('scope_creation_back_action') : ''"
            testid="project-form-modal"
            @close="closeModal"
            @submit="submit"
            @back="reviewing = false"
        >
            <div v-if="form.errors.creation_request_id" class="alert alert-warning" role="alert">{{ form.errors.creation_request_id }}</div>
            <ScopeCreationReview v-if="reviewing && !editingId" :rows="reviewRows" />
            <template v-else>
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField v-if="!editingId" id="project-organization" :label="t('parent_organization', 'Tổ chức quản lý')" :error="form.errors.organization_id" required>
                <select id="project-organization" v-model="form.organization_id" class="form-select" required>
                    <option value="">{{ t('select_organization', 'Chọn tổ chức') }}</option>
                    <option v-for="organization in organizations" :key="organization.id" :value="String(organization.id)">{{ organization.name }} ({{ organization.code }})</option>
                </select>
            </FormField>
            <BusinessTimezoneField v-if="!editingId" id="project-timezone" v-model="form.business_timezone" :options="timezone_options" :suggested="suggestedTimezone" :error="form.errors.business_timezone" :currency-error="form.errors.currency">
                <ScopeCurrencyField id="project-currency" v-model="form.currency" :error="form.errors.currency" />
            </BusinessTimezoneField>
            <FormField id="project-name" :label="t('project_name', 'Tên project')" :error="form.errors.name" required>
                <input id="project-name" v-model="form.name" class="form-control" :placeholder="t('project_name', 'Tên project')" required>
            </FormField>
            <FormField id="project-code" :label="t('project_code', 'Mã project')" :error="form.errors.code" required>
                <input id="project-code" v-model="form.code" class="form-control text-uppercase" maxlength="64" placeholder="PROJECT-A" required>
            </FormField>
            <FormField id="project-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="project-description" v-model="form.description" class="form-control" :placeholder="t('description', 'Mô tả')" rows="3" />
            </FormField>
            <div class="row g-3">
                <div class="col-md-7">
                    <FormField id="project-status" :label="t('status', 'Trạng thái')" :error="form.errors.status" required>
                        <AppSelect
                            id="project-status"
                            v-model="form.status"
                            :options="statusOptions"
                            :placeholder="t('status', 'Trạng thái')"
                            testid="project-status-select"
                        />
                    </FormField>
                </div>
                <div class="col-md-5">
                    <FormField id="project-color" :label="t('color', 'Màu')" :error="form.errors.color">
                        <input id="project-color" v-model="form.color" class="form-control form-control-color" type="color">
                    </FormField>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="project-starts-at" :label="t('starts_at', 'Ngày bắt đầu')" :error="form.errors.starts_at">
                        <input id="project-starts-at" v-model="form.starts_at" class="form-control" type="date" @input="resetDateChoice('starts_at')">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="project-ends-at" :label="t('ends_at', 'Ngày kết thúc')" :error="form.errors.ends_at">
                        <input id="project-ends-at" v-model="form.ends_at" class="form-control" type="date" @input="resetDateChoice('ends_at')">
                    </FormField>
                </div>
            </div>
            <div v-for="field in ['starts_at', 'ends_at']" :key="field">

            </div>
            </template>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
        </div>
    </AuthenticatedLayout>
</template>

<style scoped>
.project-color-swatch {
    border: 1px solid rgba(15, 23, 42, 0.16);
    border-radius: 999px;
    flex: 0 0 0.75rem;
    height: 0.75rem;
    margin-top: 0.35rem;
    width: 0.75rem;
}

.project-list-filters {
    align-items: center;
    display: grid;
    gap: 0.5rem;
    grid-template-columns: minmax(12rem, 1fr) minmax(12rem, 13rem) 32px 32px;
    justify-content: flex-end;
    width: min(100%, 36rem);
}

.project-search-filter {
    min-width: 0;
}

.project-status-filter {
    min-width: 0;
}

.project-filter-button {
    align-items: center;
    display: inline-flex;
    flex: 0 0 32px;
    height: 32px;
    justify-content: center;
    padding: 0;
    width: 32px;
}

@media (max-width: 575.98px) {
    .project-list-filters {
        grid-template-columns: 1fr 1fr;
        width: 100%;
    }

    .project-search-filter,
    .project-status-filter {
        grid-column: 1 / -1;
        width: 100%;
    }

    .project-filter-button {
        justify-self: start;
    }
}
</style>
