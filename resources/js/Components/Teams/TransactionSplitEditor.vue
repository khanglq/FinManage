<script setup>
import { computed, watch } from 'vue';
import MoneyText from '../MoneyText.vue';
import { useI18nText } from '../../i18n';
import { equalSplitPreview } from './equalSplitPreview';

const props = defineProps({
    form: { type: Object, required: true },
    members: { type: Array, default: () => [] },
    amount: { type: [String, Number], default: 0 },
    currency: { type: String, default: null },
    creatorId: { type: [String, Number], default: null },
});
const { t } = useI18nText();
const selectedMembers = computed(() => props.members.filter((member) => props.form.participant_ids.includes(member.id)));
const equalAmounts = computed(() => equalSplitPreview(props.amount, props.currency, props.form.participant_ids, props.creatorId));
const splitError = computed(() => props.form.errors.splits || props.form.errors.mode || props.form.errors.split_mode
    || props.form.errors.participant_ids || props.form.errors.split_amounts || props.form.errors.amounts
    || props.form.errors['transaction.amount']
    || Object.entries(props.form.errors).find(([key]) => key.startsWith('split_amounts.') || key.startsWith('amounts.'))?.[1]);

watch(() => props.form.splits_enabled, (enabled) => {
    if (!enabled) {
        props.form.participant_ids = [];
        props.form.split_amounts = {};
    }
});

function toggleMember(memberId) {
    const selected = props.form.participant_ids.includes(memberId);
    props.form.participant_ids = selected
        ? props.form.participant_ids.filter((id) => id !== memberId)
        : [...props.form.participant_ids, memberId];
}

function toggleAll() {
    const allSelected = props.form.participant_ids.length === props.members.length;
    props.form.participant_ids = allSelected ? [] : props.members.map((member) => member.id);
}
</script>

<template>
    <div class="border rounded p-3">
        <div class="form-check form-switch">
            <input id="team-splits-enabled" v-model="form.splits_enabled" class="form-check-input" type="checkbox" data-testid="team-splits-enabled">
            <label class="form-check-label fw-semibold" for="team-splits-enabled">{{ t('split_for_members', 'Chia khoản này cho thành viên') }}</label>
        </div>

        <template v-if="form.splits_enabled">
            <div class="btn-group btn-group-sm mt-3" role="group">
                <button class="btn" :class="form.split_mode === 'equal' ? 'btn-primary' : 'btn-outline-primary'" type="button" @click="form.split_mode = 'equal'">
                    {{ t('equal_split', 'Chia đều') }}
                </button>
                <button class="btn" :class="form.split_mode === 'custom' ? 'btn-primary' : 'btn-outline-primary'" type="button" @click="form.split_mode = 'custom'">
                    {{ t('custom_split', 'Nhập số tiền') }}
                </button>
            </div>

            <div class="d-flex justify-content-between align-items-center mt-3 mb-2">
                <span class="small fw-semibold">{{ t('participants', 'Thành viên tham gia') }}</span>
                <button class="btn btn-sm btn-link p-0" type="button" data-testid="team-select-all-members" @click="toggleAll">
                    {{ form.participant_ids.length === members.length ? t('clear_all', 'Bỏ chọn tất cả') : t('select_all_active_members', 'Chọn tất cả thành viên active') }}
                </button>
            </div>

            <div class="d-grid gap-2">
                <label v-for="member in members" :key="member.id" class="d-flex align-items-center gap-2 border rounded px-2 py-2">
                    <input class="form-check-input m-0" type="checkbox" :checked="form.participant_ids.includes(member.id)" :data-testid="`team-participant-${member.id}`" @change="toggleMember(member.id)">
                    <span class="flex-grow-1">
                        <span class="d-block">{{ member.name }}</span>
                        <span class="small text-muted">{{ member.email }}</span>
                    </span>
                    <MoneyText v-if="form.split_mode === 'equal' && form.participant_ids.includes(member.id) && equalAmounts" :amount="equalAmounts[String(member.id)]" :currency="currency" />
                    <input v-if="form.split_mode === 'custom' && form.participant_ids.includes(member.id)" v-model="form.split_amounts[member.id]" class="form-control form-control-sm" style="max-width: 140px" type="number" min="0.001" step="0.001" :aria-label="`${member.name} amount`">
                </label>
            </div>
            <div v-if="form.split_mode === 'equal' && selectedMembers.length && currency && amount && !equalAmounts" class="invalid-feedback d-block">
                {{ t('money_split_preview_unavailable', 'Kiểm tra số tiền và đơn vị tiền trước khi chia đều.') }}
            </div>
        </template>
        <div v-if="splitError" class="invalid-feedback d-block" role="alert" data-testid="team-split-error">
            {{ splitError }}
        </div>
    </div>
</template>
