<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import BusinessTimezoneField from '../../Components/Form/BusinessTimezoneField.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ scope: { type: Object, required: true }, timezone_options: { type: Array, default: () => [] } });
const { t } = useI18nText();
const destination = ref('');
const preview = ref(null);
const error = ref('');
const busy = ref(false);
const result = ref(null);
const runKey = ref(null);
const endpoint = `/scope-settings/${props.scope.id}/timezone`;
const canConfirm = computed(() => preview.value && preview.value.exceptions.length === 0 && !busy.value);
const changed = computed(() => preview.value?.changes?.slice(0, 5) || []);
// Project rows belong to their own scope; this is not a count of an Org's child Projects.
const countKeys = ['accounts', 'transactions', 'budgets', 'goals', 'goal_progress_history'];
const visibleCounts = computed(() => countKeys.filter(key => preview.value?.counts?.[key] !== undefined));
const issueText = item => {
    if (item.code === 'restricted_dependency_exception') return t('scope_timezone_issue_restricted');
    if (item.code?.startsWith('mapping_')) return t('scope_timezone_issue_mapping');
    if (item.code?.includes('schema') || item.code?.includes('slot')) return t('scope_timezone_issue_schema');
    if (item.code?.includes('period') || item.code?.includes('collision') || item.code?.includes('overlap')) return t('scope_timezone_issue_period');
    return t('scope_timezone_issue_anchor');
};
const errorMessage = exception => Object.values(exception.response?.data?.errors || {}).flat()[0]
    || exception.response?.data?.message || t('scope_timezone_unknown_result');
function cancel() { preview.value = null; runKey.value = null; error.value = ''; }
watch(destination, cancel);
async function inspect() {
    busy.value = true; error.value = ''; preview.value = null; runKey.value = null;
    try {
        preview.value = (await axios.post(`${endpoint}/preview`, { timezone: destination.value })).data;
        runKey.value = crypto.randomUUID();
    } catch (exception) { error.value = errorMessage(exception); }
    finally { busy.value = false; }
}
async function confirm() {
    if (!canConfirm.value) return;
    busy.value = true; error.value = '';
    try { result.value = (await axios.post(`${endpoint}/confirm`, { preview_id: preview.value.preview_id, run_key: runKey.value })).data; }
    catch (exception) { error.value = errorMessage(exception); }
    finally { busy.value = false; }
}
function localInstant(instant, timezone) {
    try { return new Intl.DateTimeFormat(undefined, { timeZone: timezone, dateStyle: 'medium', timeStyle: 'short' }).format(new Date(instant)); }
    catch { return '—'; }
}
</script>

<template>
    <AuthenticatedLayout :title="t('scope_timezone_change')" :subtitle="scope.name">
        <ContentCard :title="t('scope_timezone_change')">
            <p>{{ t('scope_timezone_current') }}: <strong>{{ result?.to || scope.business_timezone }}</strong></p>
            <p>{{ t('scope_timezone_warning') }}</p>
            <div v-if="result" class="alert alert-success" role="status">{{ t('scope_timezone_success') }}</div>
            <template v-else>
                <BusinessTimezoneField id="scope-timezone-destination" v-model="destination" :options="timezone_options" :show-default-hint="false" />
                <button class="btn btn-primary mt-3" type="button" :disabled="busy || !destination" @click="inspect">{{ t('scope_timezone_preview') }}</button>
                <div v-if="error" class="alert alert-warning mt-3" role="alert">{{ error }}</div>
                <section v-if="preview" class="mt-4" aria-live="polite">
                    <h2 class="h5">{{ t('scope_timezone_preview') }}</h2>
                    <p>{{ preview.from }} → {{ preview.to }}</p>
                    <h3 class="h6">{{ t('scope_timezone_data_counts') }}</h3>
                    <ul><li v-for="key in visibleCounts" :key="key">{{ t(`scope_timezone_count_${key}`) }}: {{ preview.counts[key] }}</li></ul>
                    <p>{{ t('scope_timezone_changes_count') }}: {{ preview.changes.length }}</p>
                    <p v-if="preview.exceptions.length" class="alert alert-warning">{{ t('scope_timezone_blocked') }}</p>
                    <ul v-if="preview.exceptions.length"><li v-for="(item, index) in preview.exceptions" :key="index">{{ issueText(item) }} <span v-if="item.entity_id">#{{ item.entity_id }}</span></li></ul>
                    <h3 v-if="changed.length" class="h6">{{ t('scope_timezone_examples') }}</h3>
                    <ul v-if="changed.length">
                        <li v-for="item in changed" :key="`${item.entity_type}-${item.entity_id}-${item.field}`">
                            {{ item.before }} → {{ item.after }} ({{ localInstant(item.instant_utc, preview.from) }} → {{ localInstant(item.instant_utc, preview.to) }})
                        </li>
                    </ul>
                    <div class="d-flex flex-wrap gap-2">
                        <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="cancel">{{ t('cancel') }}</button>
                        <button class="btn btn-primary" type="button" :disabled="!canConfirm" @click="confirm">{{ t('scope_timezone_confirm') }}</button>
                    </div>
                </section>
            </template>
        </ContentCard>
    </AuthenticatedLayout>
</template>
