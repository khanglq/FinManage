<script setup>
import { reactive } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import { useI18nText } from '../../i18n';
import { formatScopeInstant } from '../../composables/scopeDate.js';

const props = defineProps({ invitations: { type: Object, required: true }, filters: { type: Object, required: true } });
const { t } = useI18nText();
const page = usePage();
const form = reactive({ status: props.filters.status || '', scope_id: props.filters.scope_id || '' });
const statuses = ['pending', 'accepted', 'declined', 'revoked', 'expired'];
const statusLabel = (value) => t(`status_${value}`, value);
const typeLabel = (value) => value ? t(`admin_scope_type_${value}`, value) : '—';
const dateLabel = (value) => formatScopeInstant(value, { businessTimezone: page.props.app?.businessTimezone }, page.props.app?.language === 'en' ? 'en-US' : 'vi-VN');
function apply() { router.get('/admin/invitations', Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '')), { preserveState: true, replace: true }); }
function reset() { Object.assign(form, { status: '', scope_id: '' }); apply(); }
</script>

<template>
    <AuthenticatedLayout :title="t('admin_invitations', 'Lời mời')" :subtitle="t('admin_invitation_inventory_help', 'Theo dõi trạng thái lời mời theo vùng và thời hạn.')">
        <ContentCard :title="t('admin_invitations', 'Lời mời')">
            <p class="text-muted">{{ t('business_timezone', 'Múi giờ nghiệp vụ') }}: {{ page.props.app?.businessTimezone || '—' }}</p>
            <form class="row g-3 align-items-end mb-4" data-testid="admin-invitation-filters" @submit.prevent="apply">
                <div class="col-12 col-md-3"><label for="invite-filter-status" class="form-label">{{ t('status', 'Trạng thái') }}</label><select id="invite-filter-status" v-model="form.status" class="form-select" data-testid="admin-invitation-status"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="status in statuses" :key="status" :value="status">{{ statusLabel(status) }}</option></select></div>
                <div class="col-12 col-md-3"><label for="invite-filter-scope" class="form-label">{{ t('admin_scope_id', 'Mã vùng') }}</label><input id="invite-filter-scope" v-model="form.scope_id" type="number" min="1" class="form-control"></div>
                <div class="col-12 col-md-4 d-flex gap-2"><button type="submit" class="btn btn-primary">{{ t('filter', 'Lọc') }}</button><button type="button" class="btn btn-outline-secondary" @click="reset">{{ t('clear_filters', 'Xóa lọc') }}</button></div>
            </form>
            <div class="table-responsive"><table class="table align-middle" data-testid="admin-invitation-table">
                <thead><tr><th>{{ t('admin_invitation_id', 'Mã lời mời') }}</th><th>{{ t('email', 'Email') }}</th><th>{{ t('admin_scope_id', 'Mã vùng') }}</th><th>{{ t('scope_type', 'Loại vùng') }}</th><th>{{ t('name', 'Tên') }}</th><th>{{ t('status', 'Trạng thái') }}</th><th>{{ t('expires_at', 'Hết hạn') }}</th></tr></thead>
                <tbody><tr v-for="item in invitations.data" :key="item.id" :data-testid="`admin-invitation-row-${item.id}`"><td>{{ item.id }}</td><td>{{ item.email }}</td><td>{{ item.scope_id }}</td><td>{{ typeLabel(item.scope_type) }}</td><td>{{ item.scope_name || '—' }}</td><td>{{ statusLabel(item.status) }}</td><td>{{ dateLabel(item.expires_at) }}</td></tr><tr v-if="!invitations.data.length"><td colspan="7" class="text-center text-muted">{{ t('admin_invitation_empty', 'Không có lời mời phù hợp.') }}</td></tr></tbody>
            </table></div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3"><span>{{ t('admin_invitation_total', 'Tổng số lời mời') }}: {{ invitations.total }}</span><div class="d-flex gap-2"><Link v-if="invitations.prev_page_url" :href="invitations.prev_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_previous_page', 'Trang trước') }}</Link><Link v-if="invitations.next_page_url" :href="invitations.next_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_next_page', 'Trang sau') }}</Link></div></div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
