<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowUpCircle, Pencil, Plus, Scale, Trash2, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { sumReportAmounts } from '../Reports/reportMoneyMath';

const props = defineProps({ budgets: Array, sub_categories: Array, budgetBasePath: { type: String, required: true } });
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
const subCategoryOptions = computed(() => [
    { value: '', label: t('select_expense_sub_category', 'Chọn phân loại chi') },
    ...props.sub_categories.filter((sub) => sub.assignable || (editingId.value && String(props.budgets.find((budget) => budget.id === editingId.value)?.sub_category_id) === String(sub.id))).map((sub) => ({
        value: String(sub.id),
        label: `${sub.display_name || sub.name}${sub.assignable ? '' : ` (${t('archived', 'Đã lưu trữ')})`}`,
    })),
]);
const currencyOptions = [
    { value: 'VND', label: 'VND' },
    { value: 'USD', label: 'USD' },
];
const summaryCurrency = computed(() => {
    const currencies = [...new Set(props.budgets.map((budget) => budget.currency))];
    return currencies.length === 1 && currencies[0] ? currencies[0] : null;
});
const totalsAvailable = computed(() => Boolean(summaryCurrency.value) && props.budgets.every((budget) => budget.progress_available));
const totalBudget = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.amount)) : '0.000');
const totalUsed = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.used)) : '0.000');
const totalRemaining = computed(() => totalsAvailable.value ? sumReportAmounts(props.budgets.map((budget) => budget.remaining)) : '0.000');
const copyText = computed(() => props.budgets.map((budget) => [
    budget.sub_category?.category?.name || '',
    budget.sub_category?.name || '',
    budget.period_start,
    budget.amount,
    budget.currency || 'UNKNOWN',
    budget.used,
    budget.remaining,
].join('\t')).join('\n'));

function resetEditor() {
    editingId.value = null;
    currencyLocked.value = false;
    form.reset();
    form.period_start = new Date().toISOString().slice(0, 7) + '-01';
    form.clearErrors();
}

function openCreate() {
    if (! can('budgets.create')) {
        return;
    }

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
        form.put(`${props.budgetBasePath}/${editingId.value}`, options);
        return;
    }

    form.post(props.budgetBasePath, options);
}

function edit(budget) {
    if (! can('budgets.update')) {
        return;
    }

    editingId.value = budget.id;
    form.sub_category_id = budget.sub_category_id ? String(budget.sub_category_id) : '';
    form.period_start = String(budget.period_start).slice(0, 10);
    form.amount = budget.amount;
    form.currency_snapshot = budget.currency || '';
    currencyLocked.value = Boolean(budget.currency);
    form.is_active = budget.is_active;
    showFormModal.value = true;
}

function destroyBudget(budget) {
    if (! can('budgets.delete')) {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_hide_budget', 'Ẩn ngân sách này?'),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${props.budgetBasePath}/${budget.id}`, { preserveScroll: true }),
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

function openCreateFromQuery(url) {
    const params = new URLSearchParams((url || '').split('?')[1] || '');

    if (params.get('create') && can('budgets.create')) {
        openCreate();
    }
}

watch(() => page.url, openCreateFromQuery, { immediate: true });
</script>

<template>
    <AuthenticatedLayout :title="t('budgets', 'Ngân sách')" :subtitle="t('budgets_subtitle', 'Theo dõi hạn mức chi theo từng phân loại trong tháng')">
        <p v-if="budgets.length && !totalsAvailable" class="alert alert-warning" role="status">{{ t('budget_progress_unavailable') }}</p>
        <div v-if="totalsAvailable" class="row g-3 mb-3">
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('total_budget', 'Tổng ngân sách')" :value="totalBudget" tone="neutral" :icon="WalletCards" /></div>
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('used_amount', 'Đã dùng')" :value="totalUsed" tone="danger" :icon="ArrowUpCircle" /></div>
            <div class="col-md-4"><MetricCard :currency="summaryCurrency" :label="t('remaining', 'Còn lại')" :value="totalRemaining" tone="success" :icon="Scale" signed /></div>
        </div>

        <ContentCard :title="t('budget_tracking', 'Theo dõi ngân sách')" :subtitle="t('budget_tracking_subtitle', 'Màu cảnh báo đổi theo tỷ lệ sử dụng')">
            <template #actions>
                <TableToolbar>
                    <template #primary>
                        <AppButton v-if="can('budgets.create')" type="button" data-testid="budget-add-action" @click="openCreate">
                            <Plus :size="15" />
                            {{ t('add_budget', 'Thêm ngân sách') }}
                        </AppButton>
                    </template>
                    <ExportActions v-if="can('reports.export')" :copy-text="copyText" />
                </TableToolbar>
            </template>
            <div class="compact-list">
                <div v-for="budget in budgets" :key="budget.id" class="compact-list-item">
                    <div class="d-flex justify-content-between gap-3">
                        <div>
                            <strong>{{ budget.sub_category.category.name }} / {{ budget.sub_category.name }}</strong>
                            <div class="small text-muted">{{ String(budget.period_start).slice(0, 10) }}</div>
                        </div>
                        <div class="d-flex align-items-start gap-1">
                            <StatusBadge v-if="budget.progress_available" :tone="budgetTone(budget)">{{ Math.round(usagePercent(budget)) }}%</StatusBadge>
                            <IconButton v-if="can('budgets.update')" variant="outline-primary" :title="t('edit', 'Sửa')" @click="edit(budget)">
                                <Pencil :size="15" />
                            </IconButton>
                            <IconButton v-if="can('budgets.delete')" variant="outline-danger" :title="t('hide', 'Ẩn')" @click="destroyBudget(budget)">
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
                <EmptyState v-if="budgets.length === 0" :title="t('empty_budgets', 'Chưa có ngân sách')" :message="t('empty_budgets_message', 'Tạo ngân sách để theo dõi chi tiêu theo tháng.')" />
            </div>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('budgets.update') : can('budgets.create'))"
            :title="editingId ? t('edit_budget', 'Sửa ngân sách') : t('monthly_budget', 'Ngân sách tháng')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_budget', 'Lưu ngân sách')"
            testid="budget-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="budget-sub-category" :label="t('expense_sub_category', 'Phân loại chi')" :error="form.errors.sub_category_id" required>
                <AppSelect
                    id="budget-sub-category"
                    v-model="form.sub_category_id"
                    :options="subCategoryOptions"
                    :placeholder="t('select_expense_sub_category', 'Chọn phân loại chi')"
                    searchable
                    testid="budget-sub-category-select"
                />
            </FormField>
            <FormField id="budget-period" :label="t('budget_period', 'Kỳ ngân sách')" :error="form.errors.period_start" required>
                <input id="budget-period" v-model="form.period_start" class="form-control" type="date">
            </FormField>
            <FormField id="budget-currency" :label="t('currency', 'Tiền tệ')" :error="form.errors.currency_snapshot" required>
                <AppSelect id="budget-currency" v-model="form.currency_snapshot" :options="currencyOptions"
                    :placeholder="t('select_currency', 'Chọn tiền tệ')" :disabled="currencyLocked" testid="budget-currency-select" />
            </FormField>
            <FormField id="budget-amount" :label="t('amount', 'Số tiền')" :error="form.errors.amount" required>
                <input id="budget-amount" v-model="form.amount" class="form-control" type="number" step="0.001" :placeholder="t('amount', 'Số tiền')">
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
