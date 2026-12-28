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

const props = defineProps({
    team: { type: Object, required: true },
    accounts: { type: Array, default: () => [] },
    can_manage: { type: Boolean, default: false },
    can_create: { type: Boolean, default: false },
    can_update: { type: Boolean, default: false },
    can_delete: { type: Boolean, default: false },
    default_currency: { type: String, default: null },
    currency_history_error: { type: String, default: null },
});
const { t } = useI18nText();
const editingId = ref(null);
const showFormModal = ref(false);
const pendingConfirmation = ref(null);
const form = useForm({
    name: '',
    account_number: '',
    opening_balance: '0.000',
    type: 'cash',
    currency: props.default_currency || '',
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
    form.currency = props.default_currency || '';
    form.is_active = true;
    form.clearErrors();
}

function openCreate() {
    resetForm();
    showFormModal.value = true;
}

function edit(account) {
    editingId.value = account.id;
    Object.assign(form, {
        name: account.name,
        account_number: account.account_number || '',
        opening_balance: account.opening_balance || '0.000',
        type: account.type || 'cash',
        currency: account.currency || '',
        description: account.description || '',
        is_active: account.is_active,
    });
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    resetForm();
}

function submit() {
    const options = { preserveScroll: true, onSuccess: closeModal };
    const baseUrl = `/teams/${encodeURIComponent(props.team.code)}/accounts`;

    if (editingId.value) {
        form.put(`${baseUrl}/${editingId.value}`, options);
        return;
    }

    form.post(baseUrl, options);
}

function destroyAccount(account) {
    pendingConfirmation.value = {
        message: t('confirm_hide_account', 'Ẩn tài khoản ":name"?').replace(':name', account.name),
        confirmText: t('hide', 'Ẩn'),
        action: () => router.delete(`/teams/${encodeURIComponent(props.team.code)}/accounts/${account.id}`, { preserveScroll: true }),
    };
}

function confirmPendingAction() {
    const action = pendingConfirmation.value?.action;
    pendingConfirmation.value = null;
    action?.();
}
useQuickCreate('create', ['1'], () => { if (props.can_create) openCreate(); });
</script>

<template>
    <AuthenticatedLayout :title="t('team_accounts', 'Tài khoản đội nhóm')" :subtitle="team.name">
        <template #actions>
            <button v-if="can_create" class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-account-add" @click="openCreate">
                <Plus :size="16" />
                {{ t('add_account', 'Thêm tài khoản') }}
            </button>
        </template>

        <ContentCard :title="t('accounts', 'Tài khoản')" flush>
            <div v-if="accounts.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-account-table">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('type', 'Loại') }}</th>
                            <th class="text-end">{{ t('opening_balance', 'Số dư đầu kỳ') }}</th>
                            <th class="text-end">{{ t('current_balance', 'Số dư hiện tại') }}</th>
                            <th v-if="can_update || can_delete" class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="account in accounts" :key="account.id">
                            <td>
                                <div class="fw-semibold">{{ account.name }}</div>
                                <div class="small text-muted">{{ account.account_number }}</div>
                            </td>
                            <td>{{ t(account.type || 'cash', account.type || 'cash') }}</td>
                            <td class="text-end"><MoneyText v-if="account.opening_balance !== null" :amount="account.opening_balance" :currency="account.currency" /><span v-else>{{ t('team_balance_limited', 'Không đủ quyền xem số dư') }}</span></td>
                            <td class="text-end"><MoneyText v-if="account.current_balance !== null" :amount="account.current_balance" :currency="account.currency" /><span v-else>{{ t('team_balance_limited', 'Không đủ quyền xem số dư') }}</span></td>
                            <td v-if="can_update || can_delete" class="text-end">
                                <button v-if="can_update" class="btn btn-sm btn-outline-primary me-1" type="button" :title="t('edit', 'Sửa')" @click="edit(account)">
                                    <Pencil :size="15" />
                                </button>
                                <button v-if="can_delete" class="btn btn-sm btn-outline-danger" type="button" :title="t('hide', 'Ẩn')" @click="destroyAccount(account)">
                                    <Trash2 :size="15" />
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_team_accounts', 'Chưa có tài khoản đội nhóm')" />
        </ContentCard>

        <FormModalShell :show="showFormModal" :title="editingId ? t('edit_account', 'Sửa tài khoản') : t('add_account', 'Thêm tài khoản')" :guard-form="form" :processing="form.processing" :submit-text="t('save', 'Lưu')" testid="team-account-form-modal" @close="closeModal" @submit="submit">
            <FormField id="team-account-name" :label="t('name', 'Tên')" :error="form.errors.name" required>
                <input id="team-account-name" v-model="form.name" class="form-control" data-testid="team-account-name">
            </FormField>
            <FormField id="team-account-number" :label="t('account_number', 'Số tài khoản')" :error="form.errors.account_number">
                <input id="team-account-number" v-model="form.account_number" class="form-control">
            </FormField>
            <div class="row g-3">
                <div class="col-md-6">
                    <FormField id="team-opening-balance" :label="`${t('opening_balance', 'Số dư đầu kỳ')} (${form.currency || '—'})`" :error="form.errors.opening_balance" required>
                        <input id="team-opening-balance" v-model="form.opening_balance" class="form-control" type="number" step="0.001">
                    </FormField>
                </div>
                <div class="col-md-6">
                    <FormField id="team-account-type" :label="t('type', 'Loại')" :error="form.errors.type">
                        <AppSelect id="team-account-type" v-model="form.type" :options="accountTypeOptions" testid="team-account-type-select" />
                    </FormField>
                </div>
            </div>
            <p v-if="currency_history_error" class="alert alert-warning" role="alert">{{ currency_history_error }}</p>
            <p v-if="form.errors.currency" class="text-danger mb-0" role="alert">{{ form.errors.currency }}</p>
            <FormField id="team-account-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="team-account-description" v-model="form.description" class="form-control" rows="2" />
            </FormField>
        </FormModalShell>

        <ConfirmDialog :show="Boolean(pendingConfirmation)" :message="pendingConfirmation?.message" :confirm-text="pendingConfirmation?.confirmText" @cancel="pendingConfirmation = null" @confirm="confirmPendingAction" />
    </AuthenticatedLayout>
</template>
