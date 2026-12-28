<script setup>
import { ref, watch } from 'vue';
import axios from 'axios';
import { useI18nText } from '../../i18n';

const props = defineProps({ date: { type: String, default: '' }, error: { type: String, default: '' },
    endpoint: { type: String, required: true }, version: { type: [Number, String], default: null }, name: { type: String, required: true } });
const emit = defineEmits(['select']);
const { t } = useI18nText();
const time = ref('00:00');
const candidates = ref([]);
const message = ref('');
const loading = ref(false);
let revision = 0;
function clear() { revision += 1; candidates.value = []; message.value = ''; loading.value = false; emit('select', null); }
watch(() => [props.date, props.endpoint, props.version], () => { time.value = '00:00'; clear(); });
async function find() {
    clear();
    const sequence = revision;
    const selectedTime = time.value.length === 5 ? `${time.value}:00` : time.value;
    if (!props.date || !selectedTime) return;
    loading.value = true;
    try {
        const { data } = await axios.get(props.endpoint, { params: { date: props.date, time: selectedTime, scope_settings_version: props.version } });
        if (sequence !== revision) return;
        if (!data.date_exists) message.value = t('scope_date_choice_skipped_date');
        else if (data.midnight_candidates.length === 1) message.value = t('scope_date_choice_not_needed');
        else if (!data.candidates.length) message.value = t('scope_date_choice_no_time');
        else { candidates.value = data.candidates; message.value = t(data.midnight_candidates.length ? 'scope_date_choice_repeated' : 'scope_date_choice_missing'); }
    } catch (error) {
        if (sequence === revision) message.value = error.response?.data?.errors?.scope_settings_version?.[0] || error.response?.data?.errors?.time?.[0] || t('scope_date_choice_failed');
    } finally { if (sequence === revision) loading.value = false; }
}
function offsetLabel(seconds) {
    const sign = seconds < 0 ? '−' : '+'; const value = Math.abs(seconds);
    return `UTC${sign}${String(Math.floor(value / 3600)).padStart(2, '0')}:${String(Math.floor(value % 3600 / 60)).padStart(2, '0')}`;
}
</script>

<template>
    <div v-if="error" class="border rounded p-3 mt-2">
        <p class="mb-2">{{ t('scope_date_choice_help') }} <strong>{{ date }}</strong></p>
        <label :for="`${name}-time`" class="form-label">{{ t('scope_date_choice_time') }}</label>
        <div class="d-flex gap-2 align-items-center">
            <input :id="`${name}-time`" v-model="time" class="form-control w-auto" type="time" @input="clear">
            <button class="btn btn-outline-primary" type="button" :disabled="loading" @click="find">{{ t('scope_date_choice_find') }}</button>
        </div>
        <p v-if="message" class="mt-2 mb-0" role="status">{{ message }}</p>
        <fieldset v-if="candidates.length" class="mt-2">
            <legend class="fs-6">{{ t('scope_date_choice_select') }}</legend>
            <label v-for="candidate in candidates" :key="candidate.instant_utc" class="d-block">
                <input type="radio" :name="name" @change="emit('select', { time: `${time}:00`, offset_seconds: candidate.offset_seconds })">
                {{ offsetLabel(candidate.offset_seconds) }} — {{ candidate.instant_utc }} UTC
            </label>
        </fieldset>
    </div>
</template>
