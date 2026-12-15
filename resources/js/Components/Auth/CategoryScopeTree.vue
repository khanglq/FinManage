<script setup>
import { computed } from 'vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    categories: { type: Array, default: () => [] },
    modelValue: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18nText();

const nodeIndex = computed(() => {
    const index = new Map();

    props.categories.forEach((category) => {
        const categoryNode = { type: 'category', id: category.id, parentKey: null, children: [] };
        index.set(keyOf(categoryNode), categoryNode);

        (category.sub_categories || []).forEach((subCategory) => {
            index.set(keyOf({ type: 'sub_category', id: subCategory.id }), {
                type: 'sub_category',
                id: subCategory.id,
                parentKey: subCategory.parent_id
                    ? keyOf({ type: 'sub_category', id: subCategory.parent_id })
                    : keyOf(categoryNode),
                children: [],
            });
        });
    });

    index.forEach((node, key) => {
        if (node.parentKey && index.has(node.parentKey)) {
            index.get(node.parentKey).children.push(key);
        }
    });

    return index;
});

const selected = computed(() => new Set(props.modelValue.map(keyOf)));

function keyOf(node) {
    return `${node.type}:${node.id}`;
}

function descendants(key) {
    const result = [];
    const stack = [...(nodeIndex.value.get(key)?.children || [])];

    while (stack.length) {
        const current = stack.pop();
        result.push(current);
        stack.push(...(nodeIndex.value.get(current)?.children || []));
    }

    return result;
}

function toggle(node, checked) {
    const key = keyOf(node);
    const next = new Set(selected.value);

    if (checked) {
        next.add(key);
        descendants(key).forEach((childKey) => next.add(childKey));
    } else {
        next.delete(key);
        descendants(key).forEach((childKey) => next.delete(childKey));

        let parentKey = nodeIndex.value.get(key)?.parentKey;
        while (parentKey) {
            next.delete(parentKey);
            parentKey = nodeIndex.value.get(parentKey)?.parentKey;
        }
    }

    emit('update:modelValue', [...next].map((nodeKey) => {
        const [type, id] = nodeKey.split(':');
        return { type, id: Number(id) };
    }));
}

function rootSubCategories(category) {
    return (category.sub_categories || []).filter((subCategory) => !subCategory.parent_id);
}
</script>

<template>
    <div class="category-scope-tree" data-testid="category-scope-tree">
        <p class="small text-muted mb-3">{{ t('category_scope_inherited') }}</p>
        <section v-for="category in categories" :key="category.id" class="scope-category">
            <label class="scope-node scope-root">
                <input
                    class="form-check-input"
                    type="checkbox"
                    :disabled="category.grantable === false"
                    :checked="selected.has(keyOf({ type: 'category', id: category.id }))"
                    :data-testid="`scope-category-${category.id}`"
                    @change="toggle({ type: 'category', id: category.id }, $event.target.checked)"
                >
                <span class="color-swatch" :style="{ backgroundColor: category.color || '#405189' }" />
                <strong>{{ category.name }}</strong>
            </label>
            <div class="scope-children">
                <template v-for="levelOne in rootSubCategories(category)" :key="levelOne.id">
                    <label class="scope-node" :style="{ '--scope-depth': 1 }">
                        <input
                            class="form-check-input"
                            type="checkbox"
                            :disabled="levelOne.grantable === false"
                            :checked="selected.has(keyOf({ type: 'sub_category', id: levelOne.id }))"
                            :data-testid="`scope-sub-category-${levelOne.id}`"
                            @change="toggle({ type: 'sub_category', id: levelOne.id }, $event.target.checked)"
                        >
                        <span>{{ levelOne.name }}</span>
                    </label>
                    <template v-for="levelTwo in levelOne.children || []" :key="levelTwo.id">
                        <label class="scope-node" :style="{ '--scope-depth': 2 }">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                :disabled="levelTwo.grantable === false"
                                :checked="selected.has(keyOf({ type: 'sub_category', id: levelTwo.id }))"
                                :data-testid="`scope-sub-category-${levelTwo.id}`"
                                @change="toggle({ type: 'sub_category', id: levelTwo.id }, $event.target.checked)"
                            >
                            <span>{{ levelTwo.name }}</span>
                        </label>
                        <label v-for="levelThree in levelTwo.children || []" :key="levelThree.id" class="scope-node" :style="{ '--scope-depth': 3 }">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                :disabled="levelThree.grantable === false"
                                :checked="selected.has(keyOf({ type: 'sub_category', id: levelThree.id }))"
                                :data-testid="`scope-sub-category-${levelThree.id}`"
                                @change="toggle({ type: 'sub_category', id: levelThree.id }, $event.target.checked)"
                            >
                            <span>{{ levelThree.name }}</span>
                        </label>
                    </template>
                </template>
            </div>
        </section>
    </div>
</template>
