<script setup>
import { computed } from 'vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    groups: { type: Array, default: () => [] },
    modelValue: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18nText();
const selected = computed(() => new Set(props.modelValue));

function togglePermission(permission, checked) {
    const next = new Set(props.modelValue);
    checked ? next.add(permission) : next.delete(permission);
    emit('update:modelValue', [...next]);
}

function toggleGroup(group, checked) {
    const next = new Set(props.modelValue);
    group.permissions.forEach((permission) => {
        checked ? next.add(permission.key) : next.delete(permission.key);
    });
    emit('update:modelValue', [...next]);
}

function groupChecked(group) {
    return group.permissions.length > 0 && group.permissions.every((permission) => selected.value.has(permission.key));
}
</script>

<template>
    <div class="permission-matrix" data-testid="permission-matrix">
        <section v-for="group in groups" :key="group.key" class="permission-group">
            <label class="permission-group-heading">
                <input
                    class="form-check-input"
                    type="checkbox"
                    :checked="groupChecked(group)"
                    @change="toggleGroup(group, $event.target.checked)"
                >
                <span>
                    <strong>{{ t(group.label_key) }}</strong>
                    <small>{{ t(group.description_key) }}</small>
                </span>
            </label>
            <div class="permission-items">
                <label v-for="permission in group.permissions" :key="permission.key" class="permission-item">
                    <input
                        class="form-check-input"
                        type="checkbox"
                        :checked="selected.has(permission.key)"
                        :data-testid="`permission-${permission.key}`"
                        @change="togglePermission(permission.key, $event.target.checked)"
                    >
                    <span>
                        <strong>{{ t(permission.label_key) }}</strong>
                        <small>{{ t(permission.description_key) }}</small>
                    </span>
                </label>
            </div>
        </section>
    </div>
</template>
