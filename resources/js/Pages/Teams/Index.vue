<script setup>
import { ref } from 'vue';
import { Link, useForm } from '@inertiajs/vue3';
import { Plus, Users } from '@lucide/vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import FormField from '../../Components/Form/FormField.vue';
import FormModalShell from '../../Components/Form/FormModalShell.vue';
import MetricCard from '../../Components/Ui/MetricCard.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

defineProps({
    teams: { type: Array, default: () => [] },
});

const { t } = useI18nText();
const showFormModal = ref(false);
const form = useForm({
    name: '',
    code: '',
    description: '',
});

function openCreate() {
    form.reset();
    form.clearErrors();
    showFormModal.value = true;
}

function closeModal() {
    showFormModal.value = false;
    form.reset();
    form.clearErrors();
}

function submit() {
    form.post('/teams', {
        preserveScroll: true,
        onSuccess: closeModal,
    });
}
</script>

<template>
    <AuthenticatedLayout :title="t('teams', 'Đội nhóm')" :subtitle="t('teams_subtitle', 'Quản lý tài chính và thành viên theo từng đội nhóm')">
        <template #actions>
            <button class="btn btn-primary d-inline-flex align-items-center gap-2" type="button" data-testid="team-create-action" @click="openCreate">
                <Plus :size="16" />
                {{ t('create_team', 'Tạo đội nhóm') }}
            </button>
        </template>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <MetricCard :label="t('team_total', 'Tổng đội nhóm')" :value="teams.length" :icon="Users" :money="false" tone="info" />
            </div>
        </div>

        <ContentCard :title="t('team_list', 'Danh sách đội nhóm')" flush>
            <div v-if="teams.length" class="table-responsive">
                <table class="table align-middle mb-0" data-testid="team-list">
                    <thead>
                        <tr>
                            <th>{{ t('name', 'Tên') }}</th>
                            <th>{{ t('code', 'Mã') }}</th>
                            <th>{{ t('members', 'Thành viên') }}</th>
                            <th>{{ t('status', 'Trạng thái') }}</th>
                            <th class="text-end">{{ t('actions', 'Thao tác') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="team in teams" :key="team.id">
                            <td>
                                <div class="fw-semibold">{{ team.name }}</div>
                                <div class="small text-muted">{{ team.description }}</div>
                            </td>
                            <td>{{ team.code || '—' }}</td>
                            <td>{{ team.member_count }}</td>
                            <td><StatusBadge tone="success">{{ t('status_' + team.status, team.status) }}</StatusBadge></td>
                            <td class="text-end">
                                <Link v-if="team.entry_url" class="btn btn-sm btn-outline-primary" :href="team.entry_url">
                                    {{ t('open', 'Mở') }}
                                </Link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <EmptyState v-else :title="t('empty_teams', 'Chưa có đội nhóm')" />
        </ContentCard>

        <FormModalShell
            :show="showFormModal"
            :title="t('create_team', 'Tạo đội nhóm')"
            :guard-form="form" :processing="form.processing"
            :submit-text="t('create_team', 'Tạo đội nhóm')"
            testid="team-form-modal"
            @close="closeModal"
            @submit="submit"
        >
            <FormField id="team-name" :label="t('team_name', 'Tên đội nhóm')" :error="form.errors.name" required>
                <input id="team-name" v-model="form.name" class="form-control" data-testid="team-name">
            </FormField>
            <FormField id="team-code" :label="t('team_code', 'Mã đội nhóm')" :error="form.errors.code">
                <input id="team-code" v-model="form.code" class="form-control" data-testid="team-code">
            </FormField>
            <FormField id="team-description" :label="t('description', 'Mô tả')" :error="form.errors.description">
                <textarea id="team-description" v-model="form.description" class="form-control" rows="3" data-testid="team-description" />
            </FormField>
        </FormModalShell>
    </AuthenticatedLayout>
</template>
