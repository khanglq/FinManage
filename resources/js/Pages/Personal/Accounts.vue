<script setup>
import { useQuickCreate } from '../../composables/useQuickCreate';
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Trash2 } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ConfirmDialog from '../../Components/Ui/ConfirmDialog.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ accounts: { type: Array, default: () => [] } });
const { t } = useI18nText();
const editingId = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    name: '',
    account_number: '',
    opening_balance: '0.000',
    type: 'cash',
    currency: 'VND',
    description: '',
    is_active: true,
});
const accountTypeOptions = computed(() => {
    const types = ['cash', 'bank', 'credit', 'other'];
    if (form.type && !types.includes(form.type)) types.push(form.type);
    return types.map(type => ({ value: type, label: t(type, type) }));
});

function resetForm() {
    editingId.value = null;
    form.reset();
    form.opening_balance = '0.000';
    form.type = 'cash';
    form.currency = 'VND';
    form.is_active = true;
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(account) {
    editingId.value = account.id;
    form.name = account.name;
    form.account_number = account.account_number || '';
    form.opening_balance = account.opening_balance || '0.000';
    form.type = account.type || 'cash';
    form.currency = account.currency || 'VND';
    form.description = account.description || '';
    form.is_active = account.is_active;
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetForm();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };

    if (editingId.value) {
        form.put(`/personal/finance/accounts/${editingId.value}`, options);
        return;
    }

    form.post('/personal/finance/accounts', options);
}

function destroyAccount(account) {
    pendingConfirmation.value = {
        message: t('confirm_hide_account', 'Ẩn tài khoản ":name"?').replace(':name', account.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`/personal/finance/accounts/${account.id}`, { preserveScroll: true }),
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
    <AuthenticatedLayout :title="t('personal_accounts', 'Tài khoản cá nhân')" :subtitle="t('personal_accounts_subtitle', 'Các ví và tài khoản chỉ thuộc về bạn')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="personal-account-add" @click="openCreate">
                <Plus :size="16" />
                {{ t('add_account', 'Thêm tài khoản') }}
            </button>
        </template>

        <ContentCard :title="t('accounts', 'Tài khoản')" flush>
            <div v-if="accounts.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="personal-account-table">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('type', 'Loại') }}</th>
                            <th class="text-end">{{ t('opening_balance', 'Số dư đầu kỳ') }}</th>
                            <th class="text-end">{{ t('current_balance', 'Số dư hiện tại') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="account in accounts" :key="account.id">
                            <td>
                                <div class="fw-semibold">{{ account.name }}</div>
                                <div class="small text-muted">{{ account.account_number }}</div>
                            </td>
                            <td>{{ t(account.type || 'cash', account.type || 'cash') }}</td>
                            <td class="text-end"><MoneyText :amount="account.opening_balance" :currency="account.currency" /></td>
                            <td class="text-end"><MoneyText :amount="account.current_balance" :currency="account.currency" /></td>
                            <td class="text-end">
                                <button class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('edit', 'Sửa')" @click="edit(account)">
                                    <Pencil :size="15" />
                                </button>
                                <button class="btn btn-sm btn-outline-danger" type="button" :title="t('hide', 'Ẩn')" @click="destroyAccount(account)">
                                    <Trash2 :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_personal_accounts', 'Chưa có tài khoản cá nhân')" />
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="editingId ? t('edit_account', 'Sửa tài khoản') : t('add_account', 'Thêm tài khoản')"
            :guard-form="form" :processing="form.processing"
            :submit-text="editingId ? t('update', 'Cập nhật') : t('save_account', 'Lưu tài khoản')"
            testid="personal-account-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="personal-account-name" :label="t('name', 'Tên')" :error="form.errors.name" required>
                <input id="personal-account-name" v-model="form.name" class="form-control" data-testid="personal-account-name">
            </FormField>
            <FormField id="personal-account-number" :label="t('account_number', 'Số tài khoản')" :error="form.errors.account_number">
                <input id="personal-account-number" v-model="form.account_number" class="form-control">
            </FormField>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="personal-opening-balance" :label="t('opening_balance', 'Số dư đầu kỳ')" :error="form.errors.opening_balance" required>
                        <input id="personal-opening-balance" v-model="form.opening_balance" class="form-control" type="number" step="0.001" data-testid="personal-account-opening-balance">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="personal-account-type" :label="t('type', 'Loại')" :error="form.errors.type">
                        <AppSelect id="personal-account-type" v-model="form.type" :options="accountTypeOptions" testid="personal-account-type-select" />
                    </FormField>
                </div>
            </div>
            <FormField id="personal-account-currency" :label="t('currency', 'Tiền tệ')" :error="form.errors.currency">
                <input id="personal-account-currency" v-model="form.currency" class="form-control text-uppercase" maxlength="3" placeholder="VND" data-testid="personal-account-currency">
            </FormField>
            <FormField id="personal-account-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="personal-account-description" v-model="form.description" class="form-control" rows="2" />
            </FormField>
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
