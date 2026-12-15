<script setup>
import { reactive } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ scopes: { type: Object, required: true }, filters: { type: Object, required: true } });
const { t } = useI18nText();
const form = reactive({ type: props.filters.type || '', status: props.filters.status || '', owner_id: props.filters.owner_id || '' });
const types = ['personal', 'team', 'project', 'organization'];
const statuses = ['active', 'paused', 'completed', 'archived'];
const typeLabel = (type) => t(`admin_scope_type_${type}`, type);
const statusLabel = (status) => t(`status_${status}`, status);
function apply() {
    router.get('/admin/scopes', Object.fromEntries(Object.entries(form).filter(([, value]) => value !== '')), { preserveState: true, replace: true });
}
function reset() { Object.assign(form, { type: '', status: '', owner_id: '' }); apply(); }
</script>

<template>
    <AuthenticatedLayout :title="t('admin_scopes', 'Các vùng')" :subtitle="t('admin_scope_inventory_help', 'Thông tin vận hành các vùng; dữ liệu tài chính cá nhân được giữ riêng tư.')">
        <ContentCard :title="t('admin_scopes', 'Các vùng')">
            <form class="row g-3 align-items-end mb-4" data-testid="admin-scope-filters" @submit.prevent="apply">
                <div class="col-12 col-md-3"><label for="scope-filter-type" class="form-label">{{ t('scope_type', 'Loại vùng') }}</label>
                    <select id="scope-filter-type" v-model="form.type" class="form-select" data-testid="admin-scope-type"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="type in types" :key="type" :value="type">{{ typeLabel(type) }}</option></select></div>
                <div class="col-12 col-md-3"><label for="scope-filter-status" class="form-label">{{ t('status', 'Trạng thái') }}</label>
                    <select id="scope-filter-status" v-model="form.status" class="form-select"><option value="">{{ t('all', 'Tất cả') }}</option><option v-for="status in statuses" :key="status" :value="status">{{ statusLabel(status) }}</option></select></div>
                <div class="col-12 col-md-3"><label for="scope-filter-owner" class="form-label">{{ t('admin_scope_owner_id', 'Mã chủ vùng') }}</label>
                    <input id="scope-filter-owner" v-model="form.owner_id" type="number" min="1" class="form-control"></div>
                <div class="col-12 col-md-3 d-flex gap-2"><button type="submit" class="btn btn-primary">{{ t('filter', 'Lọc') }}</button><button type="button" class="btn btn-outline-secondary" @click="reset">{{ t('clear_filters', 'Xóa lọc') }}</button></div>
            </form>
            <div class="table-responsive"><table class="table align-middle" data-testid="admin-scope-table">
                <thead><tr><th>{{ t('admin_scope_id', 'Mã vùng') }}</th><th>{{ t('scope_type', 'Loại vùng') }}</th><th>{{ t('name', 'Tên') }}</th><th>{{ t('code', 'Mã') }}</th><th>{{ t('status', 'Trạng thái') }}</th><th>{{ t('admin_scope_owner_id', 'Mã chủ vùng') }}</th><th>{{ t('admin_scope_parent_id', 'Mã vùng cha') }}</th></tr></thead>
                <tbody><tr v-for="scope in scopes.data" :key="scope.id" :data-testid="`admin-scope-row-${scope.id}`"><td>{{ scope.id }}</td><td>{{ typeLabel(scope.type) }}</td><td>{{ scope.name || '—' }}</td><td>{{ scope.code || '—' }}</td><td>{{ statusLabel(scope.status) }}</td><td>{{ scope.owner_id ?? '—' }}</td><td>{{ scope.parent_id ?? '—' }}</td></tr>
                    <tr v-if="!scopes.data.length"><td colspan="7" class="text-center text-muted">{{ t('admin_scope_empty', 'Không có vùng phù hợp.') }}</td></tr></tbody>
            </table></div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3"><span>{{ t('admin_scope_total', 'Tổng số vùng') }}: {{ scopes.total }}</span><div class="d-flex gap-2"><Link v-if="scopes.prev_page_url" :href="scopes.prev_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_previous_page', 'Trang trước') }}</Link><Link v-if="scopes.next_page_url" :href="scopes.next_page_url" class="btn btn-outline-secondary btn-sm">{{ t('admin_next_page', 'Trang sau') }}</Link></div></div>
        </ContentCard>
    </AuthenticatedLayout>
</template>
