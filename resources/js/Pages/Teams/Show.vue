<script setup>
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { HandCoins, ReceiptText, Scale, Users, WalletCards } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { getQuickActionsForScope } from '../../navigation/scopeNavigation';

const props = defineProps({
    team: { type: Object, required: true },
    member_count: { type: Number, default: 0 },
    can_manage_members: { type: Boolean, default: false },
    summary: { type: Object, required: true },
    team_currency_status: { type: String, default: null },
    balance_by_currency: { type: [Object, Array], default: () => ({}) },
    unknown_currency_count: { type: Number, default: 0 },
    unknown_account_currency_count: { type: Number, default: 0 },
    shortcuts: { type: Object, required: true },
});

const { t } = useI18nText();
const { can } = usePermissions();
const page = usePage();
const quickActions = computed(() => getQuickActionsForScope(page));
const createTransaction = computed(() => quickActions.value.find(item => item.key === 'team-transaction'));
const recordContribution = computed(() => quickActions.value.find(item => item.key === 'team-contribution'));
const operationalLinks = computed(() => [
    { key: 'accounts', href: props.shortcuts.accounts, label: t('team_accounts', 'Team accounts'), icon: WalletCards, permission: 'accounts.view' },
    { key: 'transactions', href: props.shortcuts.transactions, label: t('team_transactions', 'Team transactions'), icon: ReceiptText, permission: 'transactions.view' },
    { key: 'contributions', href: props.shortcuts.contributions, label: t('team_contributions', 'Team contributions'), icon: HandCoins, permission: 'teams.contributions.view' },
    { key: 'settlements', href: props.shortcuts.settlements, label: t('team_settlements', 'Team settlements'), icon: Scale, permission: 'teams.settlements.view' },
    { key: 'reports', href: props.shortcuts.reports, label: t('team_reports', 'Team reports'), icon: Scale, permission: 'reports.view' },
].filter((item) => item.href && can(item.permission)));
</script>

<template>
    <AuthenticatedLayout :title="t('team_overview', 'Team overview')" :subtitle="team.description || t('team_workspace_subtitle', 'Team finance workspace')">
        <template #actions>
            <Link v-if="createTransaction" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-2" :href="createTransaction.href">
                <ReceiptText :size="16" />
                {{ t('add_team_transaction', 'Add team transaction') }}
            </Link>
            <Link v-else-if="recordContribution" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-2" :href="recordContribution.href">
                <HandCoins :size="16" />
                {{ t('record_contribution', 'Record contribution') }}
            </Link>
            <Link v-if="can_manage_members" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-2" :href="`/teams/${encodeURIComponent(team.code)}/members`" data-testid="team-members-link">
                <Users :size="16" />
                {{ t('team_members', 'Team members') }}
            </Link>
        </template>

        <div data-testid="team-workspace">
            <div v-if="unknown_currency_count || unknown_account_currency_count" class="alert alert-warning" role="status">{{ t('personal_dashboard_currency_incomplete') }}</div>
            <p v-if="team_currency_status" role="status" class="text-muted" data-testid="team-currency-status">{{ t(team_currency_status === 'unset' ? 'team_currency_unset' : 'currency_unknown') }}</p>
            <div class="row g-3 mb-3">
                <div class="col-md-6 col-xl-3">
                    <MetricCard :label="t('members', 'Members')" :value="summary.member_count ?? member_count" :icon="Users" :money="false" tone="info" />
                </div>
                <div v-for="(balance, currency) in balance_by_currency" :key="currency" class="col-md-6 col-xl-3" :data-testid="`team-overview-balance-${currency}`">
                    <MetricCard :label="t('team_balance', 'Team balance')" :value="balance" :currency="currency" :icon="WalletCards" tone="success" />
                </div>
                <div v-if="summary.transaction_total !== null" class="col-md-6 col-xl-2">
                    <MetricCard :label="t('team_transaction_total', 'Team transactions')" :value="summary.transaction_total" :icon="ReceiptText" :money="false" tone="neutral" />
                </div>
                <div v-if="summary.pending_contribution_total !== null" class="col-md-6 col-xl-2">
                    <MetricCard :label="t('pending_contributions', 'Pending contributions')" :value="summary.pending_contribution_total" :icon="HandCoins" :money="false" tone="warning" />
                </div>
                <div v-if="summary.open_settlement_total !== null" class="col-md-6 col-xl-2">
                    <MetricCard :label="t('open_settlements', 'Open settlements')" :value="summary.open_settlement_total" :icon="Scale" :money="false" tone="danger" />
                </div>
            </div>

            <div class="row g-3">
                <div class="col-xl-5">
                    <ContentCard :title="t('team_information', 'Team information')">
                        <dl class="row mb-0">
                            <dt class="col-sm-3">{{ t('name', 'Name') }}</dt>
                            <dd class="col-sm-9">{{ team.name }}</dd>
                            <dt class="col-sm-3">{{ t('code', 'Code') }}</dt>
                            <dd class="col-sm-9">{{ team.code || '-' }}</dd>
                            <dt class="col-sm-3">{{ t('status', 'Status') }}</dt>
                            <dd class="col-sm-9"><StatusBadge :tone="team.status === 'active' ? 'success' : 'neutral'">{{ t('status_' + team.status, team.status) }}</StatusBadge></dd>
                            <dt class="col-sm-3">{{ t('description', 'Description') }}</dt>
                            <dd class="col-sm-9 mb-0">{{ team.description || '-' }}</dd>
                        </dl>
                    </ContentCard>
                </div>
                <div class="col-xl-7">
                    <ContentCard :title="t('team_operational_shortcuts', 'Team operations')" :subtitle="t('team_operational_shortcuts_subtitle', 'Move between fund, transactions, contributions, settlements, and reports')">
                        <div class="scope-shortcut-grid">
                            <Link
                                v-for="item in operationalLinks"
                                :key="item.key"
                                class="scope-shortcut-link"
                                :href="item.href"
                            >
                                <component :is="item.icon" :size="18" />
                                <span>{{ item.label }}</span>
                            </Link>
                        </div>
                    </ContentCard>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
