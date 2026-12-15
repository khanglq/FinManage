<script setup>
import { computed } from 'vue';
import { FolderPlus, Pencil, Trash2 } from '@lucide/vue';
import IconButton from '../Ui/IconButton.vue';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';

const props = defineProps({
    node: { type: Object, required: true },
    nodes: { type: Array, default: () => [] },
    color: { type: String, default: '#405189' },
    readOnly: { type: Boolean, default: false },
});
const emit = defineEmits(['add', 'edit', 'delete']);
const { t } = useI18nText();
const { can } = usePermissions();
const children = computed(() => props.nodes.filter((candidate) => Number(candidate.parent_id) === Number(props.node.id)));
</script>

<template>
    <div class="sub-category-tree-node" :style="{ '--tree-depth': node.depth || 1 }" :data-testid="`sub-category-node-${node.id}`">
        <div class="sub-category-tree-row">
            <span class="d-flex align-items-center gap-2 min-w-0">
                <span class="color-swatch flex-shrink-0" :style="{ backgroundColor: node.color || color }" />
                <span class="text-truncate">{{ node.name }}</span>
            </span>
            <span class="d-inline-flex gap-1 flex-shrink-0">
                <IconButton v-if="!readOnly && Number(node.depth || 1) < 3 && can('categories.create')" variant="outline-secondary" :title="t('add_sub_category')" :data-testid="`sub-category-add-child-${node.id}`" @click="emit('add', node)">
                    <FolderPlus :size="14" />
                </IconButton>
                <IconButton v-if="!readOnly && can('categories.update')" variant="outline-primary" :title="t('edit_sub_category')" :data-testid="`sub-category-edit-${node.id}`" @click="emit('edit', node)">
                    <Pencil :size="14" />
                </IconButton>
                <IconButton v-if="!readOnly && can('categories.delete')" variant="outline-danger" :title="t('hide_sub_category')" :data-testid="`sub-category-delete-${node.id}`" @click="emit('delete', node)">
                    <Trash2 :size="14" />
                </IconButton>
            </span>
        </div>
        <div v-if="children.length" class="sub-category-tree-children">
            <SubCategoryTreeNode
                v-for="child in children"
                :key="child.id"
                :node="child"
                :nodes="nodes"
                :color="color"
                :read-only="readOnly"
                @add="emit('add', $event)"
                @edit="emit('edit', $event)"
                @delete="emit('delete', $event)"
            />
        </div>
    </div>
</template>
