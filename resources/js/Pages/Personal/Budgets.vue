<script setup>
import { usePage as useScopePage } from '@inertiajs/vue3';
import { scopeBusinessToday, scopeMonthStart } from '../../composables/scopeDate.js';
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import { useI18nText } from '../../i18n';

const scopePage = useScopePage();
const props = defineProps({
    budgets: { type: Array, default: () => [] },
    sub_categories: { type: Array, default: () => [] },
});
const { t } = useI18nText();
const page = usePage();
const hasUnknownCurrency = computed(() => props.budgets.some((budget) => !budget.currency));
const hasMissingSnapshot = computed(() => props.budgets.some((budget) => budget.progress_issue === 'missing_snapshot'));
const hasCurrencyMismatch = computed(() => props.budgets.some((budget) => budget.progress_issue === 'currency_mismatch'));
const editingBudget = ref(null);
const showFormModal = ref(false);
const editingId = ref(null);
const pendingConfirmation = ref(null);
const form = useForm({
    sub_category_id: '',
    period_start: scopeMonthStart(scopePage.props.activeScope),
    date_resolutions: {},
    amount: '',
    currency_snapshot: page.props.activeScope?.currency || '',
    is_active: true,
    scope_settings_version: Number(scopePage.props.activeScope?.settingsVersion ?? 0),
});
const dateChoice = ref({ time: '00:00', candidates: [], message: '', loading: false });
const anchorDate = computed(() => editingBudget.value && form.period_start === editingBudget.value.period_start
    ? form.period_start : `${form.period_start.slice(0, 7)}-01`);

function resetDateChoice() {
    form.date_resolutions = {};
    dateChoice.value = { time: '00:00', candidates: [], message: '', loading: false };
}

async function findDateChoices() {
    const state = dateChoice.value;
    const date = anchorDate.value;
    const time = state.time.length === 5 ? `${state.time}:00` : state.time;
    if (!form.period_start || !time) return;
    form.date_resolutions = {};
    state.loading = true;
    state.message = '';
    state.candidates = [];
    try {
        const params = new URLSearchParams({ date, time, scope_settings_version: String(form.scope_settings_version) });
        const response = await fetch(`/personal/finance/date-resolution?${params}`, { headers: { Accept: 'application/json' } });
        const result = await response.json();
        if (dateChoice.value !== state || anchorDate.value !== date || state.time !== time.slice(0, 5)) return;
        if (!response.ok) state.message = result.errors?.scope_settings_version?.[0] || result.errors?.time?.[0] || result.message || t('scope_date_choice_failed');
        else if (!result.date_exists) state.message = t('scope_date_choice_skipped_date');
        else if (result.midnight_candidates.length === 1) state.message = t('scope_date_choice_not_needed');
        else if (!result.candidates.length) state.message = t('scope_date_choice_no_time');
        else {
            state.candidates = result.candidates;
            state.message = t(result.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing');
        }
    } catch {
        state.message = t('scope_date_choice_failed');
    } finally {
        state.loading = false;
    }
}

function selectDateChoice(offset) {
    form.date_resolutions = { period_start: { time: `${dateChoice.value.time}:00`, offset_seconds: Number(offset) } };
}

function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+';
    const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
const subCategoryOptions = computed(() => {
    const options = props.sub_categories.map((sub) => ({ value: String(sub.id), label: `${sub.category?.name || ''} / ${sub.name}` }));
    const prior = editingBudget.value?.sub_category;
    if (prior && !options.some((item) => item.value === String(prior.id))) {
        options.push({ value: String(prior.id), label: `${prior.category?.name || ''} / ${prior.name} (${t('budget_archived_category', 'Đã lưu trữ')})` });
    }
    return options;
});

function resetForm() {
    editingId.value = null;
    editingBudget.value = null;
    form.reset();
    resetDateChoice();
    form.period_start = scopeMonthStart(scopePage.props.activeScope);
    form.scope_settings_version = Number(scopePage.props.activeScope?.settingsVersion ?? 0);
    form.is_active = true;
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(budget) {
    resetDateChoice();
    form.clearErrors();
    editingId.value = budget.id;
    form.scope_settings_version = Number(scopePage.props.activeScope?.settingsVersion ?? 0);
    editingBudget.value = budget;
    form.sub_category_id = String(budget.sub_category_id);
    form.period_start = budget.period_start;
    form.amount = budget.amount;
    form.currency_snapshot = budget.currency || '';
    form.is_active = budget.is_active;
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetForm();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingId.value) {
        form.put(`/personal/finance/budgets/${editingId.value}`, options);
        return;
    }

    form.post('/personal/finance/budgets', options);
}

function destroyBudget(budget) {
    pendingConfirmation.value = {
        message: t('confirm_delete_budget', 'Xóa ngân sách này?'),
        confirmText: t('delete', 'Xóa'),
        tone: 'danger',
        action: () => router.delete(`/personal/finance/budgets/${budget.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => openCreate());
</script>

<template>
    <AuthenticatedLayout :title="t('personal_budgets', 'Ngân sách cá nhân')" :subtitle="t('personal_budgets_subtitle', 'Giới hạn chi tiêu theo phân loại cá nhân')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" @click="openCreate">
                <Plus :size="16" />
                {{ t('add_budget', 'Thêm ngân sách') }}
            </button>
        </template>

        <div v-if="budgets.some((budget) => !budget.progress_available)" class="alert alert-warning" role="status"><p class="mb-1">{{ t('budget_progress_unavailable') }}</p><ul class="mb-0"><li v-if="hasUnknownCurrency">{{ t('budget_resolve_currency') }}</li><li v-if="hasMissingSnapshot">{{ t('budget_resolve_snapshot') }}</li><li v-if="hasCurrencyMismatch">{{ t('budget_resolve_mismatch') }}</li></ul></div>
        <ContentCard :title="t('budgets', 'Ngân sách')" flush>
            <div v-if="budgets.length" class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th>{{ t('period', 'Kỳ') }}</th>
                            <th>{{ t('sub_category', 'Phân loại') }}</th>
                            <th class="text-end">{{ t('amount', 'Số tiền') }}</th>
                            <th class="text-end">{{ t('used', 'Đã dùng') }}</th>
                            <th class="text-end">{{ t('remaining', 'Còn lại') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="budget in budgets" :key="budget.id">
                            <td>{{ budget.period_start }}</td>
                            <td>{{ budget.sub_category?.category?.name }} / {{ budget.sub_category?.name }}</td>
                            <td class="text-end"><MoneyText :amount="budget.amount" :currency="budget.currency || 'UNKNOWN'" /></td>
                            <td class="text-end"><MoneyText v-if="budget.progress_available" :amount="budget.used" :currency="budget.currency" /><span v-else :title="t('budget_progress_unavailable')">—</span></td>
                            <td class="text-end"><MoneyText v-if="budget.progress_available" :amount="budget.remaining" :currency="budget.currency" /><span v-else :title="t('budget_progress_unavailable')">—</span></td>
                            <td class="text-end">
                                <button class="btn btn-sm btn-outline-primary me-1" type="button" @click="edit(budget)">
                                    <Pencil :size="15" />
                                </button>
                                <button class="btn btn-sm btn-outline-danger" type="button" @click="destroyBudget(budget)">
                                    <Trash2 :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_budgets', 'Chưa có ngân sách cá nhân')" />
        </ContentCard>

        <FormModalShell testid="personal-budget-form-modal" :show="showFormModal" :title="editingId ? t('edit_budget', 'Sửa ngân sách') : t('add_budget', 'Thêm ngân sách')" :guard-form="form" :processing="form.processing" :submit-text="t('save', 'Lưu')" @close="closeModal" @submit="submit">
            <div v-if="form.errors.scope_settings_version" class="alert alert-warning" role="alert">{{ form.errors.scope_settings_version }}</div>
            <FormField id="personal-budget-sub-category" :label="t('sub_category', 'Phân loại')" :error="form.errors.sub_category_id" required>
                <AppSelect id="personal-budget-sub-category" v-model="form.sub_category_id" :options="subCategoryOptions" searchable />
            </FormField>
            <FormField id="personal-budget-period" :label="t('period_start', 'Kỳ bắt đầu')" :error="form.errors.period_start" required>
                <input id="personal-budget-period" v-model="form.period_start" class="form-control" type="date" @input="resetDateChoice">
            </FormField>

            <p class="form-text">{{ t('scope_currency_label') }} <strong>{{ form.currency_snapshot || t('currency_unknown') }}</strong></p>
            <p v-if="form.errors.currency_snapshot" class="text-danger" role="alert">{{ form.errors.currency_snapshot }}</p>
            <FormField id="personal-budget-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" required>
                <input id="personal-budget-amount" v-model="form.amount" class="form-control" type="number" step="0.001">
            </FormField>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" :tone="pendingConfirmation?.tone" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
