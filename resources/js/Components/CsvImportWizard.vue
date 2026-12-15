<script setup>
import AppFileInput from "./Form/AppFileInput.vue";
import { computed, ref, watch } from 'vue';
import { useForm, usePage } from '@inertiajs/vue3';
import axios from 'axios';
import AppModal from './Ui/AppModal.vue';
import FormField from './Form/FormField.vue';
import { useI18nText } from '../i18n';
import { requestGuardedAction } from '../navigation/dirtyNavigation';

const props = defineProps({
    show: { type: Boolean, default: false },
    endpoint: { type: String, required: true },
    templateUrl: { type: String, required: true },
    testid: { type: String, default: 'csv-batch-import' },
});
const emit = defineEmits(['close', 'committed']);
const { t } = useI18nText();
const page = usePage();
const form = useForm({ csvfile: null });
const fileInput = ref(null);
const batch = ref(null);
const busy = ref(false);
const error = ref('');
const storageKey = computed(() => `finmanage:csv-import:${page.props.auth?.user?.id || 'user'}:${props.endpoint}`);
const columns = computed(() => Object.keys(batch.value?.rows?.[0]?.data || {}));
const canCommit = computed(() => batch.value?.status === 'ready' && batch.value?.file_available);
const codeText = (entry) => entry.message || ({
    headers: t('import_error_headers', 'Các cột trong tệp không đúng hoặc bị trùng.'),
    column_count: t('import_error_column_count', 'Số cột không đúng.'),
    row_limit: t('import_error_row_limit', 'Tệp vượt số dòng cho phép.'),
    empty: t('import_error_empty', 'Tệp không có dòng dữ liệu.'),
    invalid_encoding: t('import_error_encoding', 'Tệp phải dùng mã hóa UTF-8 hợp lệ.'),
    malformed_csv: t('import_error_malformed', 'Dấu nháy trong tệp CSV không hợp lệ.'),
}[entry.code] || t('import_error_generic', 'Dữ liệu không hợp lệ.'));

function message(exception) {
    if (!exception.response) return t('import_connection_unknown', 'Chưa xác định kết quả. Hãy kiểm tra trạng thái trước khi thử lại.');
    const errors = exception.response.data?.errors;
    return (errors && Object.values(errors).flat()[0]) || exception.response.data?.message || t('import_error_generic', 'Dữ liệu không hợp lệ.');
}
async function load(id) {
    busy.value = true;
    error.value = '';
    try { batch.value = (await axios.get(`${props.endpoint}/${encodeURIComponent(id)}`)).data; }
    catch (exception) { error.value = message(exception); }
    finally { busy.value = false; }
}
watch(() => props.show, show => {
    if (!show) return;
    const saved = sessionStorage.getItem(storageKey.value);
    if (saved) load(saved);
});
async function preview() {
    if (!form.csvfile) { error.value = t('import_choose_file', 'Hãy chọn tệp CSV.'); return; }
    busy.value = true;
    error.value = '';
    try {
        const data = new FormData();
        data.append('csvfile', form.csvfile);
        batch.value = (await axios.post(`${props.endpoint}/preview`, data)).data;
        sessionStorage.setItem(storageKey.value, batch.value.id);
        form.reset();
        fileInput.value?.clear();
    } catch (exception) { error.value = message(exception); }
    finally { busy.value = false; }
}
async function commit() {
    if (!canCommit.value) return;
    busy.value = true;
    error.value = '';
    try {
        batch.value = (await axios.post(`${props.endpoint}/${encodeURIComponent(batch.value.id)}/commit`, { digest: batch.value.digest })).data;
        emit('committed');
    } catch (exception) { error.value = message(exception); }
    finally { busy.value = false; }
}
function close() {
    requestGuardedAction(() => { form.reset(); emit('close'); }, () => form.isDirty);
}
</script>

<template>
    <AppModal :show="show" :title="t('import_transactions_csv', 'Nhập giao dịch từ CSV')" size="lg" :testid="testid" @close="close">
        <form class="d-grid gap-3" @submit.prevent="preview">
            <p class="text-muted mb-0">{{ t('import_batch_help', 'Chọn tệp, xem các dòng và lỗi, sau đó xác nhận nhập toàn bộ.') }}</p>
            <a :href="templateUrl" class="btn btn-outline-secondary btn-sm justify-self-start">{{ t('download_csv_template', 'Tải template CSV') }}</a>
            <FormField :id="`${testid}-file`" :label="t('csv_file', 'File CSV')">
                <AppFileInput :id="`${testid}-file`" ref="fileInput" type="file" accept=".csv,text/csv" class="form-control" @change="form.csvfile = $event.target.files[0] || null" />
            </FormField>
            <button class="btn btn-outline-primary justify-self-start" :disabled="busy" :data-testid="`${testid}-preview`">{{ t('import_preview', 'Xem trước') }}</button>
        </form>
        <div v-if="error" class="alert alert-danger mt-3 mb-0" role="alert">{{ error }}</div>
        <section v-if="batch" class="mt-3" :data-testid="`${testid}-result`">
            <p class="mb-2"><strong>{{ t('import_batch_status', 'Trạng thái') }}:</strong>
                <span v-if="batch.status === 'ready'">{{ t('import_status_ready', 'Sẵn sàng xác nhận') }}</span>
                <span v-else-if="batch.status === 'invalid'">{{ t('import_status_invalid', 'Tệp có lỗi, chưa nhập') }}</span>
                <span v-else-if="batch.status === 'expired'">{{ t('import_status_expired', 'Bản xem trước đã hết hạn') }}</span>
                <span v-else-if="batch.status === 'committed'">{{ t('import_status_committed', 'Đã nhập thành công') }}</span>
            </p>
            <p class="small text-muted">{{ t('import_row_count', 'Số dòng') }}: {{ batch.row_count }} · {{ t('import_batch_id', 'Mã lần nhập') }}: {{ batch.id }}</p>
            <div v-if="!batch.file_available && batch.status === 'ready'" class="alert alert-warning" role="status">{{ t('import_file_unavailable', 'Tệp xem trước không còn khớp. Hãy chọn tệp và xem trước lại.') }}</div>
            <ul v-if="batch.errors?.length" class="text-danger small" role="alert">
                <li v-for="(entry, index) in batch.errors" :key="index">{{ entry.line ? `${t('line', 'Dòng')} ${entry.line}: ` : '' }}{{ codeText(entry) }}</li>
            </ul>
            <div v-if="batch.rows?.length" class="table-responsive" style="max-height: 18rem; overflow-y: auto;">
                <table class="table table-sm"><thead><tr><th>{{ t('line', 'Dòng') }}</th><th v-for="column in columns" :key="column">{{ column }}</th></tr></thead>
                    <tbody><tr v-for="row in batch.rows" :key="row.line"><td>{{ row.line }}</td><td v-for="column in columns" :key="column">{{ row.data[column] }}</td></tr></tbody>
                </table>
            </div>
            <p v-if="batch.status === 'committed'" class="small">{{ t('import_created_ids', 'Mã giao dịch đã nhập') }}: {{ batch.transaction_ids.join(', ') }}</p>
        </section>
        <template #footer>
            <button class="btn btn-light" type="button" :disabled="busy" @click="close">{{ t('close', 'Đóng') }}</button>
            <button v-if="batch" class="btn btn-outline-secondary" type="button" :disabled="busy" :data-testid="`${testid}-refresh`" @click="load(batch.id)">{{ t('import_check_status', 'Kiểm tra trạng thái') }}</button>
            <button v-if="canCommit" class="btn btn-primary" type="button" :disabled="busy" :data-testid="`${testid}-commit`" @click="commit">{{ t('import_confirm', 'Xác nhận nhập') }}</button>
        </template>
    </AppModal>
</template>
