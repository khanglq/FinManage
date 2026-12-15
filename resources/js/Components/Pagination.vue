<script setup>
import { Link } from '@inertiajs/vue3';
import { useI18nText } from '../i18n';

const { t } = useI18nText();

defineProps({
    links: { type: Array, default: () => [] },
});
</script>

<template>
    <nav v-if="links.length > 3" :aria-label="t('pagination_navigation', 'Pagination')">
        <ul class="pagination pagination-sm mb-0">
            <li v-for="link in links" :key="link.label" class="page-item" :class="{ active: link.active, disabled: !link.url }">
                <Link v-if="link.url" class="page-link" :href="link.url" v-html="link.label" />
                <span v-else class="page-link" v-html="link.label" />
            </li>
        </ul>
    </nav>
</template>
