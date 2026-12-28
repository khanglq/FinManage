<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Pencil, Trash2, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import DataTableShell from '../../Components/Ui/DataTableShell.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import ExportActions from '../../Components/Ui/ExportActions.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import TableToolbar from '../../Components/Ui/TableToolbar.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({ accounts: Array, balance_total: { type: Object, default: null }, accountBasePath: { type: String, required: true } });
const page = usePage();
const { t } = useI18nText();
const { can, canAll } = usePermissions();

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

const activeCount = computed(() => props.accounts.filter((account) => account.is_active).length);
const accountTypeLabels = computed(() => ({
    cash: t('cash', 'Tiền mặt'),
    bank: t('bank', 'Ngân hàng'),
    credit: t('credit', 'Tín dụng'),
    other: t('other', 'Khác'),
}));
const copyText = computed(() => props.accounts.map((account) => [
    account.name,
    account.account_number || '',
    accountTypeLabels.value[account.type] || account.type || '',
    account.is_active ? t('active_in_use', 'Đang dùng') : t('inactive_hidden', 'Tạm ẩn'),
    account.current_balance,
].join('\t')).join('\n'));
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
    if (! can('accounts.create')) {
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
        form.put(`${props.accountBasePath}/accounts/${editingId.value}`, options);
        return;
    }

    form.post(`${props.accountBasePath}/accounts`, options);
}

function edit(account) {
    if (! can('accounts.update') || account.opening_balance == null) {
        return;
    }

    editingId.value = account.id;
    form.name = account.name;
    form.account_number = account.account_number || '';
    form.opening_balance = account.opening_balance;
    form.type = account.type || 'cash';
    form.currency = account.currency || '';
    form.description = account.description || '';
    form.is_active = account.is_active;
    showFormModal.value = true;
}

function destroyAccount(account) {
    if (! can('accounts.delete')) {
        return;
    }

    pendingConfirmation.value = {
        message: t('confirm_hide_account', 'Ẩn tài khoản ":name"? Giao dịch lịch sử vẫn được giữ lại.').replace(':name', account.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`${props.accountBasePath}/accounts/${account.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}

function openCreateFromQuery(url) {
    const params = new URLSearchParams((url || '').split('?')[1] || '');

    if (params.get('create') && can('accounts.create')) {
        openCreate();
    }
}

watch(() => page.url, openCreateFromQuery, { immediate: true });
</script>

<template>
    <AuthenticatedLayout :title="t('accounts', 'Tài khoản')" :subtitle="t('accounts_subtitle', 'Theo dõi tài sản, số dư và lịch sử giao dịch theo từng tài khoản')">
        <template #actions>
            <Link v-if="can('reports.accounts.view')" :href="`${accountBasePath}/reports/accounts`" class="btn btn-outline-primary btn-sm">{{ t('reports_accounts', 'Báo cáo tài khoản') }}</Link>
        </template>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('total_balance', 'Tổng số dư')" :value="balance_total?.amount ?? '—'" :currency="balance_total?.currency" :money="balance_total != null" tone="neutral" :icon="WalletCards" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('active_accounts', 'Tài khoản đang dùng')" :value="activeCount" tone="success" :icon="WalletCards" :money="false" />
            </div>
            <div class="col-md-4">
                <MetricCard :label="t('account_total', 'Tổng tài khoản')" :value="accounts.length" tone="info" :icon="WalletCards" :money="false" />
            </div>
        </div>

        <ContentCard :title="t('account_list', 'Danh sách tài khoản')" :subtitle="t('account_list_subtitle', 'Số dư hiện tại đã tính từ giao dịch thu chi')" flush>
            <DataTableShell :empty="accounts.length === 0">
                <template #toolbar>
                    <TableToolbar>
                        <template #primary>
                            <button v-if="can('accounts.create')" class="btn btn-primary btn-sm" type="button" data-testid="account-add-action" @click="openCreate">
                                {{ t('add_account', 'Thêm tài khoản') }}
                            </button>
                        </template>
                        <ExportActions v-if="canAll(['reports.accounts.view', 'reports.export'])" :csv-url="`${accountBasePath}/reports/export/accounts`" :copy-text="copyText" />
                    </TableToolbar>
                </template>

                <thead>
                    <tr>
                        <th>{{ t('name', 'Tên') }}</th>
                        <th>{{ t('account_number', 'Số tài khoản') }}</th>
                        <th>{{ t('type', 'Loại') }}</th>
                        <th>{{ t('status', 'Trạng thái') }}</th>
                        <th class="text-end">{{ t('balance', 'Số dư') }}</th>
                        <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="account in accounts" :key="account.id">
                        <td>
                            <Link v-if="can('transactions.view')" :href="`${accountBasePath}/accounts/${account.id}`" class="fw-semibold">{{ account.name }}</Link>
                            <span v-else class="fw-semibold">{{ account.name }}</span>
                            <div v-if="account.transactions_count != null" class="small text-muted">{{ t('transaction_count', ':count giao dịch').replace(':count', account.transactions_count) }}</div>
                        </td>
                        <td>{{ account.account_number || '—' }}</td>
                        <td data-testid="account-type">{{ accountTypeLabels[account.type] || account.type || '—' }}</td>
                        <td>
                            <StatusBadge :tone="account.is_active ? 'success' : 'neutral'">
                                {{ account.is_active ? t('active_in_use', 'Đang dùng') : t('inactive_hidden', 'Tạm ẩn') }}
                            </StatusBadge>
                        </td>
                        <td class="text-end"><MoneyText v-if="account.current_balance != null" :amount="account.current_balance" :currency="account.currency" /><span v-else>—</span></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <button v-if="can('accounts.update') && account.opening_balance != null" class="btn btn-sm btn-outline-primary" type="button" :title="t('edit', 'Sửa')" @click="edit(account)">
                                    <Pencil :size="15" />
                                </button>
                                <button v-if="can('accounts.delete')" class="btn btn-sm btn-outline-danger" type="button" :title="t('hide', 'Ẩn')" @click="destroyAccount(account)">
                                    <Trash2 :size="15" />
                                </button>
                            </div>
                        </td>
                    </tr>
                </tbody>
                <template #empty>
                    <EmptyState :title="t('empty_accounts', 'Chưa có tài khoản')" :message="t('empty_accounts_message', 'Thêm tài khoản tiền mặt hoặc ngân hàng để bắt đầu theo dõi.')" />
                </template>
            </DataTableShell>
        </ContentCard>

        <FormModalShell
            :show="showFormModal && (editingId ? can('accounts.update') : can('accounts.create'))"
            :title="editingId ? t('edit_account', 'Sửa tài khoản') : t('add_account', 'Thêm tài khoản')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_account', 'Lưu tài khoản')"
            testid="account-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="account-name" :label="t('account_name', 'Tên tài khoản')" :error="form.errors.name" required>
                <input id="account-name" v-model="form.name" class="form-control" :placeholder="t('account_name', 'Tên tài khoản')">
            </FormField>
            <FormField id="account-number" :label="t('account_number', 'Số tài khoản')" :error="form.errors.account_number">
                <input id="account-number" v-model="form.account_number" class="form-control" :placeholder="t('account_number', 'Số tài khoản')">
            </FormField>
            <FormField id="account-opening-balance" :label="`${t('opening_balance', 'Số dư đầu kỳ')}`" :error="form.errors.opening_balance" required>
                <input id="account-opening-balance" v-model="form.opening_balance" class="form-control" type="number" step="0.001" :placeholder="t('opening_balance', 'Số dư đầu kỳ')">
            </FormField>
            <div class="row g-3">
                <div class="col-md-7">
                    <FormField id="account-type" :label="t('type', 'Loại')" :error="form.errors.type">
                        <AppSelect
                            id="account-type"
                            v-model="form.type"
                            :options="accountTypeOptions"
                            :placeholder="t('account_type', 'Loại tài khoản')"
                            testid="account-type-select"
                        />
                    </FormField>
                </div>
                <div class="col-md-5">
                    <div class="form-text" data-testid="account-currency">{{ t('currency') }} <strong>{{ form.currency || t('currency_unknown') }}</strong></div>
                    <p v-if="form.errors.currency" class="text-danger mb-0" role="alert">{{ form.errors.currency }}</p>
                </div>
            </div>
            <FormField id="account-description" :label="t('notes', 'Ghi chú')" :error="form.errors.description">
                <textarea id="account-description" v-model="form.description" class="form-control" :placeholder="t('notes', 'Ghi chú')" rows="3" />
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
