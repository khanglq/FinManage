<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { Landmark, X } from '@lucide/vue';
import { Link, usePage } from '@inertiajs/vue3';
import AppMenu from './AppMenu.vue';
import { getNavigationForScope } from '../../navigation/scopeNavigation';
import { useI18nText } from '../../i18n';

const props = defineProps({
    open: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);
const page = usePage();
const { t } = useI18nText();
const sidebar = ref(null);
const closeButton = ref(null);

const scopedNavigation = computed(() => getNavigationForScope(page));

watch(() => props.open, async open => {
    if (open) {
        await nextTick();
        if (props.open) closeButton.value?.focus();
    }
});

function onKeydown(event) {
    if (!props.open) return;
    if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('close', true);
        return;
    }
    if (event.key !== 'Tab') return;
    const items = Array.from(sidebar.value.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'))
        .filter(element => element.getClientRects().length > 0);
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
    }
}
</script>

<template>
    <aside
        ref="sidebar"
        class="app-sidebar"
        :class="{ 'is-open': open }"
        data-testid="app-sidebar"
        :aria-label="t('main_navigation', 'Main navigation')"
        @keydown="onKeydown"
    >
        <div class="navbar-brand-box">
            <Link href="/personal/finance" class="brand-link" @click="emit('close')">
                <span v-if="page.props.app?.logo_url" class="brand-logo-frame">
                    <img :src="page.props.app.logo_url" :alt="page.props.app?.name || 'FinManage'" data-testid="app-logo">
                </span>
                <span v-else class="brand-mark" data-testid="app-logo"><Landmark :size="22" /></span>
                <span class="brand-text">
                    <strong>{{ page.props.app?.name || 'FinManage' }}</strong>
                    <small>{{ page.props.auth?.user?.email }}</small>
                </span>
            </Link>
            <button ref="closeButton" class="btn btn-sm sidebar-close-btn d-lg-none" type="button" :title="t('close_menu', 'Close menu')" @click="emit('close', true)">
                <X :size="18" />
            </button>
        </div>

        <div class="sidebar-scroll">
            <AppMenu
                :groups="scopedNavigation"
                :current-url="page.url"
                :permissions="page.props.auth?.permissions || []"
                :global-permissions="page.props.auth?.global_permissions || []"
                :can-open-projects="Boolean(page.props.projects?.can_open_index)"
                :active-project="page.props.projects?.active || null"
                :project-permissions="page.props.auth?.project_permissions || []"
                @navigate="emit('close')"
            />
        </div>
    </aside>
</template>
