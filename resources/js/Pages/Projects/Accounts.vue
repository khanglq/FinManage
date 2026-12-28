<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { useProjectWritable } from '../../composables/useProjectWritable';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ProjectReadOnlyNotice from '../../Components/Projects/ProjectReadOnlyNotice.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import IconButton from '../../Components/Ui/IconButton.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import MoneyText from '../../Components/MoneyText.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppButton from '../../Components/Ui/AppButton.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    project: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    balance_total: { type: Object, default: null },
});
const { t } = useI18nText();
const page = usePage();
const { can } = usePermissions();
const editingId = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    name: '',
    account_number: '',
    opening_balance: '0.000',
    type: 'cash',
    currency: page.props.activeScope?.currency || '',
    description: '',
    is_active: true,
});

const basePath = computed(() => `/projects/${encodeURIComponent(props.project.code)}`);
const projectWritable = useProjectWritable(() => props.project);
const projectAccounts = computed(() => props.accounts.filter((account) => account.scope === 'project'));
const activeCount = computed(() => props.accounts.filter((account) => account.is_active).length);
const accountTypeLabels = computed(() => ({
    cash: t('cash', 'Tiền mặt'),
    bank: t('bank', 'Ngân hàng'),
    credit: t('credit', 'Tín dụng'),
    other: t('other', 'Khác'),
}));
const accountTypeOptions = computed(() => Object.entries(accountTypeLabels.value).map(([value, label]) => ({
    value,
    label,
})));

function resetEditor() {
    editingId.value = null;
    form.reset();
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
        form.put(`${basePath.value}/accounts/${editingId.value}`, options);
        return;
    }

    form.post(`${basePath.value}/accounts`, options);
}

function edit(account) {
    if (account.scope !== 'project' || account.opening_balance == null) {
        return;
    }

    editingId.value = account.id;
    form.name = account.name;
    form.account_number = account.account_number || '';
    form.opening_balance = account.opening_balance || '0.000';
    form.type = account.type || 'cash';
    form.currency = account.currency || '';
    form.description = account.description || '';
    form.is_active = account.is_active;
    form.clearErrors();
    showFormModal.value = true;
}

function destroyAccount(account) {
    if (account.scope !== 'project') {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_hide_account', 'Ẩn tài khoản ":name"? Giao dịch lịch sử vẫn được giữ lại.').replace(':name', account.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${basePath.value}/accounts/${account.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => { if (projectWritable.value && can('accounts.create')) openCreate(); });
</script>

<template>
    <AuthenticatedLayout :title="t('project_accounts', 'Tài khoản project')" :subtitle="project.name">
        <ProjectReadOnlyNotice :project="project" />
        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('project_balance', 'Số dư project')" :value="balance_total?.amount ?? '—'" :currency="balance_total?.currency" :money="balance_total != null" tone="info" :icon="WalletCards" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('project_account_total', 'Tài khoản project')" :value="projectAccounts.length" tone="success" :icon="WalletCards" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('active_accounts', 'Tài khoản đang dùng')" :value="activeCount" tone="neutral" :icon="WalletCards" :money="false" />
            </div>
        </div>

        <ContentCard :title="t('project_account_list', 'Danh sách account trong project')" :subtitle="t('project_account_list_subtitle', 'Project account thuộc project hiện tại; global account chỉ hiển thị khi role được phép dùng')" flush>
            <DataTableShell :empty="accounts.length === 0" data-testid="project-account-table">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <AppButton v-if="projectWritable && can('accounts.create')" type="button" data-testid="project-account-add-action" @click="openCreate">
                                <Plus :size="15" />
                                {{ t('add_account', 'Thêm tài khoản') }}
                            </AppButton>
                        </template>
                    </TableToolbar>
                </template>
                <thead>
                    <tr>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('scope', 'Scope') }}</th>
                        <th>{{ t('type', 'Loại') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('activity', 'Activity') }}</th>
                        <th class="text-end">{{ t('balance', 'Số dư') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="account in accounts" :key="account.id" :data-testid="`project-account-row-${account.id}`">
                        <td>
                            <div class="fw-semibold">{{ account.name }}</div>
                            <div class="small text-muted">{{ account.account_number || t('no_account_number', 'Chưa có số tài khoản') }}</div>
                        </td>
                        <td>
                            <StatusBadge :tone="account.scope === 'project' ? 'info' : 'neutral'">
                                {{ account.scope === 'project' ? t('project_scope', 'Project') : t('global_scope', 'Global') }}
                            </StatusBadge>
                        </td>
                        <td>{{ accountTypeLabels[account.type] || account.type || '—' }}</td>
                        <td>
                            <StatusBadge :tone="account.is_active ? 'success' : 'neutral'">
                                {{ account.is_active ? t('active_in_use', 'Đang dùng') : t('inactive_hidden', 'Tạm ẩn') }}
                            </StatusBadge>
                        </td>
                        <td class="text-end">{{ t('transaction_count', ':count giao dịch').replace(':count', account.transactions_count) }}</td>
                        <td class="text-end"><MoneyText v-if="account.current_balance != null" :amount="account.current_balance" :currency="account.currency" /><span v-else>—</span></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <IconButton v-if="projectWritable && can('accounts.update') && account.scope === 'project' && account.opening_balance != null" variant="outline-primary" :title="t('edit', 'Sửa')" :data-testid="`project-account-edit-${account.id}`" @click="edit(account)">
                                    <Pencil :size="15" />
                                </IconButton>
                                <IconButton v-if="projectWritable && can('accounts.delete') && account.scope === 'project'" variant="outline-danger" :title="t('hide', 'Ẩn')" :data-testid="`project-account-delete-${account.id}`" @click="destroyAccount(account)">
                                    <Trash2 :size="15" />
                                </IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_accounts', 'Chưa có tài khoản')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('accounts.update') : can('accounts.create'))"
            :title="editingId ? t('edit_account', 'Sửa tài khoản') : t('add_account', 'Thêm tài khoản')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_account', 'Lưu tài khoản')"
            testid="project-account-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="project-account-name" :label="t('account_name', 'Tên tài khoản')" :error="form.errors.name" required>
                <input id="project-account-name" v-model="form.name" class="form-control" :placeholder="t('account_name', 'Tên tài khoản')">
            </FormField>
            <FormField id="project-account-number" :label="t('account_number', 'Số tài khoản')" :error="form.errors.account_number">
                <input id="project-account-number" v-model="form.account_number" class="form-control" :placeholder="t('account_number', 'Số tài khoản')">
            </FormField>
            <FormField id="project-account-opening-balance" :label="`${t('opening_balance', 'Số dư đầu kỳ')}`" :error="form.errors.opening_balance" required>
                <input id="project-account-opening-balance" v-model="form.opening_balance" class="form-control" type="number" step="0.001">
            </FormField>
            <div class="row g-3">
                <div class="col-md-7">
                    <FormField id="project-account-type" :label="t('type', 'Loại')" :error="form.errors.type">
                        <AppSelect id="project-account-type" v-model="form.type" :options="accountTypeOptions" :placeholder="t('account_type', 'Loại tài khoản')" testid="project-account-type-select" />
                    </FormField>
                </div>
                <div class="col-md-5">
                    <div class="form-text" data-testid="account-currency">{{ t('currency') }} <strong>{{ form.currency || t('currency_unknown') }}</strong></div>
                    <p v-if="form.errors.currency" class="text-danger mb-0" role="alert">{{ form.errors.currency }}</p>
                </div>
            </div>
            <FormField id="project-account-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="project-account-description" v-model="form.description" class="form-control" rows="3" :placeholder="t('notes', 'Ghi chú')" />
            </FormField>
            <label class="form-check">
                <input v-model="form.is_active" class="form-check-input" type="checkbox">
                <span class="form-check-label">{{ t('active', 'Đang hoạt động') }}</span>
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
