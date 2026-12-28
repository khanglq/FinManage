<script setup>
import AppFileInput from "../../Components/Form/AppFileInput.vue";
import { computed } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { ClipboardList, FolderTree, ReceiptText, Settings as SettingsIcon, ShieldCheck, UserCheck, Users } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import AppSelect from '../../Components/Form/AppSelect.vue';
import FormField from '../../Components/Form/FormField.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { useDirtyForm } from '../../composables/useDirtyForm';

const props = defineProps({
    settings: Array,
    application: Object,
    catalogVersion: Number,
    currencyCatalog: { type: Array, required: true },
    profile: Object,
    canManageUsers: Boolean,
    canManageRoles: Boolean,
    summary: { type: Object, required: true },
    shortcuts: { type: Object, required: true },
});
const { t } = useI18nText();
const { can } = usePermissions();
const dateFormatOptions = [
    { value: 'Y-m-d', label: 'YYYY-MM-DD' },
    { value: 'd/m/Y', label: 'DD/MM/YYYY' },
    { value: 'm/d/Y', label: 'MM/DD/YYYY' },
];
const languageOptions = computed(() => [
    { value: 'vi', label: t('vietnamese', 'Vietnamese') },
    { value: 'en', label: t('english', 'English') },
]);
const adminLinks = computed(() => [
    { key: 'users', href: props.shortcuts.users, label: t('users_manage', 'User management'), icon: Users, visible: props.canManageUsers },
    { key: 'roles', href: props.shortcuts.roles, label: t('roles_manage', 'Role management'), icon: ShieldCheck, visible: props.canManageRoles },
    { key: 'scopes', href: props.shortcuts.scopes, label: t('admin_scopes', 'Scopes'), icon: FolderTree, visible: props.canManageUsers },
    { key: 'invitations', href: props.shortcuts.invitations, label: t('admin_invitations', 'Invitations'), icon: Users, visible: props.canManageUsers },
    { key: 'data_quality', href: props.shortcuts.data_quality, label: t('admin_data_quality', 'Data quality'), icon: ClipboardList, visible: props.canManageUsers },
    { key: 'audit_log', href: props.shortcuts.audit_log, label: t('admin_audit_log', 'Audit log'), icon: ReceiptText, visible: props.canManageUsers },
].filter((item) => item.visible && item.href));

const applicationForm = useForm({
    company: props.application.company || 'FinManage',
    catalog_version: props.catalogVersion,
    currency_enabled: Object.fromEntries(props.currencyCatalog.map(({ code, enabled }) => [code, enabled])),
    currency: props.application.currency || 'VND',
    amount_decimals: props.application.amount_decimals ?? 3,
    date_format: props.application.date_format || 'Y-m-d',
    language: props.application.language || 'vi',
    logo: null,
});

const profileForm = useForm({
    name: props.profile.name || '',
    email: props.profile.email || '',
    phone: props.profile.phone || '',
    password: '',
    current_password: '',
});
const rememberApplicationFocus = useDirtyForm(applicationForm);
const rememberProfileFocus = useDirtyForm(profileForm);

function saveApplication() {
    applicationForm
        .transform((data) => ({
            ...data,
            _method: 'patch',
            logo: data.logo || undefined,
        }))
        .post('/settings/application', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: ({ props: updated }) => {
                applicationForm.catalog_version = updated.catalogVersion;
                applicationForm.reset('logo');
            },
        });
}

function updateLogo(event) {
    applicationForm.logo = event.target.files?.[0] || null;
}

function saveProfile() {
    profileForm.patch('/settings/profile', {
        preserveScroll: true,
        onSuccess: () => {
            profileForm.reset('password', 'current_password');
            profileForm.email = props.profile.email || '';
        },
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('admin_console', 'Admin console')" :subtitle="t('admin_console_subtitle', 'System settings, users, roles, and permission operations')">
        <template #actions>
            <div class="d-flex flex-wrap gap-2">
                <Link v-if="canManageUsers" :href="shortcuts.users" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-2">
                    <Users :size="16" />
                    {{ t('users_manage', 'User management') }}
                </Link>
                <Link v-if="canManageRoles" :href="shortcuts.roles" class="btn btn-outline-primary btn-sm d-flex align-items-center gap-2">
                    <ShieldCheck :size="16" />
                    {{ t('roles_manage', 'Role management') }}
                </Link>
            </div>
        </template>

        <div class="row g-3 mb-3" data-testid="admin-console-kpis">
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('users', 'Users')" :value="summary.user_total" :icon="Users" :money="false" tone="info" />
            </div>
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('active_users', 'Active users')" :value="summary.active_user_total" :icon="UserCheck" :money="false" tone="success" />
            </div>
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('roles', 'Roles')" :value="summary.role_total" :icon="ShieldCheck" :money="false" tone="neutral" />
            </div>
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('admin_scopes', 'Scopes')" :value="summary.scope_total" :icon="FolderTree" :money="false" tone="info" />
            </div>
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('admin_invitations', 'Invitations')" :value="summary.pending_invitation_total" :icon="Users" :money="false" tone="warning" />
            </div>
            <div class="col-sm-6 col-xl-2">
                <MetricCard :label="t('setting_total', 'Settings records')" :value="summary.setting_total" :icon="SettingsIcon" :money="false" tone="warning" />
            </div>
        </div>

        <ContentCard class="mb-3" :title="t('admin_operational_shortcuts', 'Admin operations')" :subtitle="t('admin_operational_shortcuts_subtitle', 'Move between users, scopes, invitations, data quality, audit, and system settings')">
            <div class="scope-shortcut-grid">
                <Link
                    v-for="item in adminLinks"
                    :key="item.key"
                    class="scope-shortcut-link"
                    :href="item.href"
                >
                    <component :is="item.icon" :size="18" />
                    <span>{{ item.label }}</span>
                </Link>
            </div>
        </ContentCard>

        <div class="row g-3">
            <div v-if="can('settings.application.update')" class="col-xl-6">
                <ContentCard :title="t('application_settings', 'Application settings')" :subtitle="t('application_settings_subtitle', 'Shared settings for the interface and reports')">
                    <form class="d-grid gap-3" @focusin="rememberApplicationFocus" @submit.prevent="saveApplication">
                        <div class="settings-logo-row">
                            <div class="settings-logo-preview">
                                <img
                                    v-if="application.logo"
                                    :src="`/upload/${application.logo}`"
                                    :alt="application.company || 'Logo'"
                                >
                                <span v-else>{{ (applicationForm.company || 'FM').slice(0, 2).toUpperCase() }}</span>
                            </div>
                            <FormField id="settings-logo" :label="t('logo', 'Logo')" :error="applicationForm.errors.logo">
                                <AppFileInput id="settings-logo" class="form-control" type="file" accept="image/png,image/jpeg,image/webp" data-testid="settings-logo-input" @change="updateLogo" />
                                <div class="form-text">{{ t('logo_help', 'Logo images are stored in public/upload like the legacy version.') }}</div>
                            </FormField>
                        </div>

                        <FormField id="settings-company" :label="t('company_name', 'Company name')" :error="applicationForm.errors.company">
                            <input id="settings-company" v-model="applicationForm.company" class="form-control">
                        </FormField>
                        <div class="row g-2">
                            <div class="col-sm-6">
                                <details data-testid="admin-currency" :open="Boolean(applicationForm.errors.currency || applicationForm.errors.currency_enabled)">
                                    <summary>{{ t('advanced_options') }}</summary>
                                    <p class="form-text">{{ t('currency_catalog_help') }}</p>
                                    <fieldset class="mb-2">
                                        <legend class="form-label fs-6">{{ t('currency_catalog_available') }}</legend>
                                        <label v-for="item in currencyCatalog" :key="item.code" class="form-check form-check-inline">
                                            <input v-model="applicationForm.currency_enabled[item.code]" type="checkbox" class="form-check-input" :data-testid="`currency-${item.code}`">
                                            <span class="form-check-label">{{ item.code }}</span>
                                        </label>
                                        <p v-if="applicationForm.errors.currency_enabled" class="text-danger" role="alert">{{ applicationForm.errors.currency_enabled }}</p>
                                    </fieldset>
                                    <FormField id="settings-currency" :label="t('currency_default')" :error="applicationForm.errors.currency">
                                        <select id="settings-currency" v-model="applicationForm.currency" class="form-select">
                                            <option v-for="item in currencyCatalog" :key="item.code" :value="item.code" :disabled="!applicationForm.currency_enabled[item.code]">
                                                {{ item.code }}
                                            </option>
                                        </select>
                                    </FormField>
                                </details>
                            </div>
                            <div class="col-sm-6">
                                <FormField id="settings-decimals" :label="t('amount_decimals', 'Decimal places')" :error="applicationForm.errors.amount_decimals">
                                    <input id="settings-decimals" v-model="applicationForm.amount_decimals" class="form-control" type="number" min="0" max="3">
                                </FormField>
                            </div>
                        </div>
                        <div class="row g-2">
                            <div class="col-sm-6">
                                <FormField id="settings-date-format" :label="t('date_format', 'Date format')" :error="applicationForm.errors.date_format">
                                    <AppSelect
                                        id="settings-date-format"
                                        v-model="applicationForm.date_format"
                                        :options="dateFormatOptions"
                                        placeholder="YYYY-MM-DD"
                                        testid="settings-date-format-select"
                                    />
                                </FormField>
                            </div>
                            <div class="col-sm-6">
                                <FormField id="settings-language" :label="t('language', 'Language')" :error="applicationForm.errors.language">
                                    <AppSelect
                                        id="settings-language"
                                        v-model="applicationForm.language"
                                        :options="languageOptions"
                                        :placeholder="t('language', 'Language')"
                                        testid="settings-language-select"
                                    />
                                </FormField>
                            </div>
                        </div>
                        <div v-if="applicationForm.errors.catalog_version" class="alert alert-warning" role="alert">{{ applicationForm.errors.catalog_version }}</div>
                        <button class="btn btn-primary justify-self-start" :disabled="applicationForm.processing">{{ t('save_settings', 'Save settings') }}</button>
                    </form>
                </ContentCard>
            </div>

            <div v-if="can('settings.profile.update')" class="col-xl-6">
                <ContentCard :title="t('profile', 'Profile')" :subtitle="t('profile_subtitle', 'Your login and contact information')">
                    <form class="d-grid gap-3" @focusin="rememberProfileFocus" @submit.prevent="saveProfile">
                        <FormField id="profile-name" :label="t('full_name', 'Full name')" :error="profileForm.errors.name">
                            <input id="profile-name" v-model="profileForm.name" class="form-control">
                        </FormField>
                        <FormField id="profile-email" :label="t('email', 'Email')" :error="profileForm.errors.email">
                            <input id="profile-email" v-model="profileForm.email" class="form-control" type="email">
                        </FormField>
                        <FormField v-if="profileForm.password || profileForm.email.trim().toLowerCase() !== (profile.email || '').trim().toLowerCase()" id="profile-current-password" :label="t('current_password', 'Mật khẩu hiện tại')" :error="profileForm.errors.current_password">
                            <input id="profile-current-password" v-model="profileForm.current_password" class="form-control" type="password" autocomplete="current-password">
                        </FormField>
                        <FormField id="profile-phone" :label="t('phone', 'Phone')" :error="profileForm.errors.phone">
                            <input id="profile-phone" v-model="profileForm.phone" class="form-control">
                        </FormField>
                        <FormField id="profile-password" :label="t('new_password', 'New password')" :error="profileForm.errors.password">
                            <input id="profile-password" v-model="profileForm.password" class="form-control" type="password" autocomplete="new-password">
                        </FormField>
                        <button class="btn btn-primary justify-self-start" :disabled="profileForm.processing">{{ t('update_profile', 'Update profile') }}</button>
                    </form>
                </ContentCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
