<script setup>
import { reactive } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import { useI18nText } from '../../i18n';
import { formatScopeInstant } from '../../composables/scopeDate.js';

const props = defineProps({ events: { type: Object, required: true }, filters: { type: Object, required: true } });
const { t } = useI18nText();
const page = usePage();
const form = reactive({ scope_id: props.filters.scope_id || '', actor_id: props.filters.actor_id || '', from: props.filters.from || '', to: props.filters.to || '' });
const actions = new Set(['organization.archived', 'organization.restored', 'organization.renamed', 'role.created', 'role.updated', 'role.deleted', 'member.role_changed', 'member.removed', 'invitation.issued', 'invitation.accepted', 'invitation.revoked', 'invitation.resent', 'invitation.declined']);
const actionLabel = (value) => actions.has(value) ? t(`admin_audit_action_${value.replace('.', '_')}`, '') : t('admin_audit_action_other', 'Thay đổi quyền khác');
const dateLabel = (value) => formatScopeInstant(value, { businessTimezone: page.props.app?.businessTimezone }, page.props.app?.language === 'en' ? 'en-US' : 'vi-VN');
function apply() { router.get('/admin/audit-log', Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '')), { preserveState: true, replace: true }); }
function reset() { Object.assign(form, { scope_id: '', actor_id: '', from: '', to: '' }); apply(); }
</script>

<template>
    <AuthenticatedLayout :title="t('admin_audit_log', 'Nhật ký kiểm tra')" :subtitle="t('admin_audit_inventory_help', 'Nhật ký thay đổi quyền và vòng đời tổ chức đã được ghi nhận.')">
        <ContentCard :title="t('admin_audit_log', 'Nhật ký kiểm tra')">
            <p class="text-muted">{{ t('business_timezone', 'Múi giờ nghiệp vụ') }}: {{ page.props.app?.businessTimezone || '—' }}</p>
            <p class="text-muted">{{ t('admin_audit_inventory_scope', 'Trang này chỉ hiển thị nhật ký quyền và vòng đời tổ chức hiện có; không bao gồm mọi hoạt động hệ thống hay nội dung tài chính.') }}</p>
            <form class="row g-3 align-items-end mb-4" data-testid="admin-audit-filters" @submit.prevent="apply">
                <div class="col-12 col-sm-6 col-lg-2"><label for="audit-scope" class="form-label">{{ t('admin_scope_id', 'Mã vùng') }}</label><input id="audit-scope" v-model="form.scope_id" type="number" min="1" class="form-control"></div>
                <div class="col-12 col-sm-6 col-lg-2"><label for="audit-actor" class="form-label">{{ t('admin_audit_actor', 'Mã người thực hiện') }}</label><input id="audit-actor" v-model="form.actor_id" type="number" min="1" class="form-control"></div>
                <div class="col-12 col-sm-6 col-lg-2"><label for="audit-from" class="form-label">{{ t('admin_audit_from', 'Từ ngày') }}</label><input id="audit-from" v-model="form.from" :max="form.to || undefined" type="date" class="form-control"><div v-if="page.props.errors?.from" class="text-danger small" role="alert">{{ page.props.errors.from }}</div></div>
                <div class="col-12 col-sm-6 col-lg-2"><label for="audit-to" class="form-label">{{ t('admin_audit_to', 'Đến ngày') }}</label><input id="audit-to" v-model="form.to" :min="form.from || undefined" type="date" class="form-control"><div v-if="page.props.errors?.to" class="text-danger small" role="alert">{{ page.props.errors.to }}</div></div>
                <div class="col-12 col-lg-4 d-flex gap-2"><button type="submit" class="btn btn-primary">{{ t('filter', 'Lọc') }}</button><button type="button" class="btn btn-outline-secondary" @click="reset">{{ t('clear_filters', 'Xóa lọc') }}</button></div>
            </form>
            <div class="table-responsive"><table class="table align-middle" data-testid="admin-audit-table"><thead><tr><th>{{ t('admin_audit_time', 'Thời điểm') }}</th><th>{{ t('admin_audit_action', 'Hoạt động') }}</th><th>{{ t('admin_scope_id', 'Mã vùng') }}</th><th>{{ t('admin_audit_actor', 'Mã người thực hiện') }}</th><th>{{ t('admin_audit_target', 'Mã người liên quan') }}</th><th>{{ t('admin_invitation_id', 'Mã lời mời') }}</th></tr></thead>
                <tbody><tr v-for="event in events.data" :key="event.id"><td>{{ dateLabel(event.created_at) }}</td><td>{{ actionLabel(event.action) }}</td><td>{{ event.scope_id }}</td><td>{{ event.actor_id }}</td><td>{{ event.target_user_id ?? '—' }}</td><td>{{ event.invitation_id ?? '—' }}</td></tr><tr v-if="!events.data.length"><td colspan="6" class="text-center text-muted">{{ t('admin_audit_empty', 'Không có nhật ký phù hợp.') }}</td></tr></tbody></table></div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3"><span>{{ t('admin_audit_total', 'Tổng số sự kiện') }}: {{ events.total }}</span><div class="d-flex gap-2"><Link v-if="events.prev_page_url" :href="events.prev_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_previous_page', 'Trang trước') }}</Link><Link v-if="events.next_page_url" :href="events.next_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_next_page', 'Trang sau') }}</Link></div></div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
