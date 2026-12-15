<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowUpCircle, Pencil, Plus, Scale, Trash2, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ProjectReadOnlyNotice from '../../Components/Projects/ProjectReadOnlyNotice.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { sumReportAmounts } from '../Reports/reportMoneyMath';

const props = defineProps({
    project: { type: Object, required: true },
    budgets: { type: Array, default: () => [] },
    project_sub_categories: { type: Array, default: () => [] },
});
const page = usePage();
const { t } = useI18nText();
const { can } = usePermissions();
const editingId = ref(null);
const currencyLocked = ref(false);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    sub_category_id: '',
    period_start: new Date().toISOString().slice(0, 7) + '-01',
    amount: '',
    currency_snapshot: page.props.app?.currency || 'VND',
    is_active: true,
});

const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectWritable = useProjectWritable(() => props.project);
const projectCategoryOptions = computed(() => [
    { value: '', label: t('none', 'Không chọn') },
    ...props.project_sub_categories.filter((sub) => sub.assignable || (editingId.value && String(props.budgets.find((budget) => budget.id === editingId.value)?.sub_category_id) === String(sub.id))).map((sub) => ({
        value: String(sub.id),
        label: `${sub.display_name || sub.name}${sub.assignable ? '' : ` (${t('archived', 'Đã lưu trữ')})`}`,
    })),
]);
const summaryCurrency = computed(() => {
    const currencies = [...new Set(props.budgets.map((budget) => budget.currency))];
    return currencies.length === 1 && currencies[0] ? currencies[0] : null;
});
const totalsAvailable = computed(() => Boolean(summaryCurrency.value) && props.budgets.every((budget) => budget.progress_available));
const totalBudget = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.amount)) : '0.000');
const totalUsed = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.used)) : '0.000');
const totalRemaining = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.remaining)) : '0.000');

function categoryLabel(subCategory) {
    if (!subCategory) {
        return '—';
    }

    return [subCategory.category, subCategory.name].filter(Boolean).join(' / ');
}

function resetEditor() {
    editingId.value = null;
    currencyLocked.value = false;
    form.reset();
    form.period_start = new Date().toISOString().slice(0, 7) + '-01';
    form.clearErrors();
}

function openCreate() {
    resetEditor();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetEditor();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingId.value) {
        form.put(`${basePath.value}/budgets/${editingId.value}`, options);
        return;
    }

    form.post(`${basePath.value}/budgets`, options);
}

function edit(budget) {
    editingId.value = budget.id;
    form.sub_category_id = budget.sub_category_id ? String(budget.sub_category_id) : '';
    form.period_start = String(budget.period_start).slice(0, 10);
    form.amount = budget.amount;
    form.currency_snapshot = budget.currency || '';
    currencyLocked.value = Boolean(budget.currency);
    form.is_active = budget.is_active;
    form.clearErrors();
    showFormModal.value = true;
}

function destroyBudget(budget) {
    pendingConfirmation.value = {
        message: t('confirm_hide_budget', 'Ẩn ngân sách này?'),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${basePath.value}/budgets/${budget.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function usagePercent(budget) {
    return Math.min((Number(budget.used) / Math.max(Number(budget.amount), 1)) * 100, 100);
}

function budgetTone(budget) {
    const ratio = Number(budget.used) / Math.max(Number(budget.amount), 1);

    if (ratio > 1) {
        return 'danger';
    }

    if (ratio >= 0.8) {
        return 'warning';
    }

    return 'success';
}
useQuickCreate('create', ['1'], () => { if (projectWritable.value && can('budgets.create')) openCreate(); });
</script>

<template>
    <AuthenticatedLayout :title="t('project_budgets', 'Ngân sách project')" :subtitle="project.name">
        <ProjectReadOnlyNotice :project="project" />
        <p v-if="budgets.length && !totalsAvailable" class="alert alert-warning" role="status">{{ t('budget_progress_unavailable') }}</p>
        <div v-if="totalsAvailable" class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('total_budget', 'Tổng ngân sách')" :value="totalBudget" tone="neutral" :icon="WalletCards" /></div>
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('used_amount', 'Đã dùng')" :value="totalUsed" tone="danger" :icon="ArrowUpCircle" /></div>
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('remaining', 'Còn lại')" :value="totalRemaining" tone="success" :icon="Scale" signed /></div>
        </div>

        <ContentCard :title="t('project_budget_tracking', 'Theo dõi ngân sách project')" :subtitle="t('project_budget_tracking_subtitle', 'Theo dõi ngân sách theo hạng mục dự án')">
            <template #actions>
                <TableToolbar>
                    <template #primary>
                        <AppButton v-if="projectWritable && can('budgets.create')" type="button" data-testid="project-budget-add-action" @click="openCreate">
                            <Plus :size="15" />
                            {{ t('add_budget', 'Thêm ngân sách') }}
                        </AppButton>
                    </template>
                </TableToolbar>
            </template>
            <div class="compact-list">
                <div v-for="budget in budgets" :key="budget.id" class="compact-list-item" :data-testid="`project-budget-row-${budget.id}`">
                    <div class="d-flex justify-content-between gap-3">
                        <div>
                            <strong>{{ categoryLabel(budget.project_sub_category) }}</strong>
                            <div class="small text-muted">{{ String(budget.period_start).slice(0, 10) }}</div>
                        </div>
                        <div class="d-flex align-items-start gap-1">
                            <StatusBadge v-if="budget.progress_available" :tone="budgetTone(budget)">{{ Math.round(usagePercent(budget)) }}%</StatusBadge>
                            <IconButton v-if="projectWritable && can('budgets.update')" variant="outline-primary" :title="t('edit', 'Sửa')" :data-testid="`project-budget-edit-${budget.id}`" @click="edit(budget)">
                                <Pencil :size="15" />
                            </IconButton>
                            <IconButton v-if="projectWritable && can('budgets.delete')" variant="outline-danger" :title="t('hide', 'Ẩn')" :data-testid="`project-budget-delete-${budget.id}`" @click="destroyBudget(budget)">
                                <Trash2 :size="15" />
                            </IconButton>
                        </div>
                    </div>
                    <div class="d-flex justify-content-between small mt-2">
                        <span>{{ t('used_amount', 'Đã dùng') }} <MoneyText v-if="budget.progress_available" :amount="budget.used" :currency="budget.currency" /><span v-else>—</span></span>
                        <span>{{ t('budget', 'Ngân sách') }} <MoneyText :amount="budget.amount" :currency="budget.currency || 'UNKNOWN'" /></span>
                    </div>
                    <div v-if="budget.progress_available" class="progress my-2" style="height: 8px;">
                        <div class="progress-bar" :class="`bg-${budgetTone(budget)}`" :style="{ width: `${usagePercent(budget)}%` }" />
                    </div>
                    <div class="small text-muted">{{ t('remaining', 'Còn lại') }} <MoneyText v-if="budget.progress_available" :amount="budget.remaining" :currency="budget.currency" signed /><span v-else>—</span></div>
                </div>
                <EmptyState v-if="budgets.length === 0" :title="t('empty_budgets', 'Chưa có ngân sách')" />
            </div>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('budgets.update') : can('budgets.create'))"
            :title="editingId ? t('edit_budget', 'Sửa ngân sách') : t('monthly_budget', 'Ngân sách tháng')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_budget', 'Lưu ngân sách')"
            testid="project-budget-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="project-budget-project-category" :label="t('project_category', 'Project category')" :error="form.errors.sub_category_id" required>
                <AppSelect id="project-budget-project-category" v-model="form.sub_category_id" :options="projectCategoryOptions" :placeholder="t('project_category', 'Project category')" searchable testid="project-budget-project-category-select" />
            </FormField>
            <div v-if="form.errors.category" class="invalid-feedback d-block">{{ form.errors.category }}</div>
            <FormField id="project-budget-period" :label="t('budget_period', 'Kỳ ngân sách')" :error="form.errors.period_start" required>
                <input id="project-budget-period" v-model="form.period_start" class="form-control" type="date">
            </FormField>
            <FormField id="project-budget-currency" :label="t('currency', 'Tiền tệ')" :error="form.errors.currency_snapshot" required>
                <select id="project-budget-currency" v-model="form.currency_snapshot" class="form-select" :disabled="currencyLocked" required><option value="">{{ t('select_currency', 'Chọn tiền tệ') }}</option><option value="VND">VND</option><option value="USD">USD</option></select>
            </FormField>
            <FormField id="project-budget-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" required>
                <input id="project-budget-amount" v-model="form.amount" class="form-control" type="number" step="0.001" :placeholder="t('amount', 'Số tiền')">
            </FormField>
            <label class="form-check">
                <input v-model="form.is_active" class="form-check-input" type="checkbox">
                <span class="form-check-label">{{ t('tracking_enabled', 'Đang theo dõi') }}</span>
            </label>
        </FormModalShell>

        <ConfirmDialog
            :show="Boolean(pendingConfirmation)"
            :message="pendingConfirmation?.message"
            :confirm-text="pendingConfirmation?.confirmText"
            @cancel="pendingConfirmation = null"
            @confirm="confirmPendingAction"
        />
    </AuthenticatedLayout>
</template>
