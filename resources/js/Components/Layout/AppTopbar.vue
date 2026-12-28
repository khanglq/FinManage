<script setup>
import { computed } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import {
    Check,
    LogOut,
    Menu,
    Plus,
    Search,
    Settings,
    UserRound,
} from '@lucide/vue';
import ScopeSwitcher from '../Scope/ScopeSwitcher.vue';
import { getQuickActionsForScope, getSearchConfigForScope } from '../../navigation/scopeNavigation';
import { useI18nText } from '../../i18n';
import { usePermissions } from '../../composables/usePermissions';
import { requestGuardedAction } from '../../navigation/dirtyNavigation';

defineProps({
    title: { type: String, default: '' },
});
const emit = defineEmits(['toggle-sidebar']);
const page = usePage();
const { t } = useI18nText();
const { can } = usePermissions();
const user = computed(() => page.props.auth?.user);
const languages = [
    { code: 'vi', titleKey: 'vietnamese', short: 'VI' },
    { code: 'en', titleKey: 'english', short: 'EN' },
];
const currentLanguage = computed(() => languages.find((item) => item.code === (page.props.app?.language || 'vi')) || languages[0]);
const quickCreateItems = computed(() => getQuickActionsForScope(page));
const searchConfig = computed(() => getSearchConfigForScope(page));

function logout() {
    requestGuardedAction(() => router.post('/logout'));
}

function updateLanguage(language) {
    if (language === page.props.app?.language) {
        return;
    }

    router.patch('/settings/language', { language }, { preserveScroll: true });
}
</script>

<template>
    <header class="app-topbar" data-testid="app-topbar">
        <button
            class="btn btn-icon topbar-menu-btn"
            type="button"
            :title="t('open_menu', 'Open menu')"
            data-testid="mobile-menu-button"
            @click="emit('toggle-sidebar')"
        >
            <Menu :size="22" />
        </button>

        <ScopeSwitcher :payload="page.props.availableScopes" />

        <div v-if="searchConfig" class="topbar-search d-none d-xl-flex">
            <Search :size="16" />
            <span>{{ t(searchConfig.titleKey, searchConfig.fallback) }}</span>
        </div>

        <div class="ms-auto d-flex align-items-center gap-2">
            <div v-if="quickCreateItems.length" class="dropdown">
                <button class="btn btn-primary btn-sm d-flex align-items-center gap-2 text-nowrap" data-bs-toggle="dropdown" type="button" data-testid="quick-create-menu">
                    <Plus :size="16" />
                    <span>{{ t('scope_actions', 'Tác vụ') }}</span>
                </button>
                <div class="dropdown-menu dropdown-menu-end shadow-sm">
                    <Link
                        v-for="item in quickCreateItems"
                        :key="item.key"
                        class="dropdown-item d-flex align-items-center gap-2"
                        :href="item.href"
                        :data-testid="`quick-create-${item.key}`"
                    >
                        <component :is="item.icon" :size="16" />
                        {{ t(item.titleKey, item.fallback) }}
                    </Link>
                </div>
            </div>

            <div class="dropdown">
                <button
                    class="btn btn-icon btn-topbar btn-ghost-secondary rounded-circle"
                    data-bs-toggle="dropdown"
                    type="button"
                    data-testid="language-menu"
                    :aria-label="t('language', 'Language')"
                    :title="t('language', 'Language')"
                >
                    <span class="language-flag">{{ currentLanguage.short }}</span>
                </button>
                <div class="dropdown-menu dropdown-menu-end shadow-sm language-menu">
                    <button
                        v-for="language in languages"
                        :key="language.code"
                        class="dropdown-item notify-item language d-flex align-items-center gap-2 py-2"
                        type="button"
                        :data-testid="`language-option-${language.code}`"
                        @click="updateLanguage(language.code)"
                    >
                        <span class="language-flag language-flag-sm">{{ language.short }}</span>
                        <span class="align-middle flex-grow-1">{{ t(language.titleKey) }}</span>
                        <Check v-if="currentLanguage.code === language.code" :size="15" class="text-success" />
                    </button>
                </div>
            </div>

            <div class="dropdown">
                <button class="btn btn-light topbar-user" data-bs-toggle="dropdown" type="button" data-testid="user-menu" :title="t('profile', 'Hồ sơ')">
                    <span class="header-profile-user">
                        <UserRound :size="17" />
                    </span>
                    <span class="d-none d-sm-inline text-start">
                        <span class="d-block fw-medium">{{ user?.name || user?.email }}</span>
                        <small class="text-muted">{{ user?.email }}</small>
                    </span>
                </button>
                <div class="dropdown-menu dropdown-menu-end shadow-sm">
                    <h6 class="dropdown-header">{{ t('welcome', 'Xin chào') }} {{ user?.name || user?.email }}</h6>
                    <Link class="dropdown-item d-flex align-items-center gap-2" href="/settings/profile" data-testid="user-menu-profile">
                        <UserRound :size="16" class="text-muted" />
                        <span>{{ t('profile', 'Hồ sơ') }}</span>
                    </Link>
                    <Link v-if="can('settings.view')" class="dropdown-item d-flex align-items-center gap-2" href="/settings" data-testid="user-menu-settings">
                        <Settings :size="16" class="text-muted" />
                        <span>{{ t('settings', 'Cài đặt') }}</span>
                    </Link>
                    <div v-if="can('settings.view')" class="dropdown-divider"></div>
                    <button class="dropdown-item d-flex align-items-center gap-2" type="button" data-testid="user-menu-logout" @click="logout">
                        <LogOut :size="16" class="text-muted" />
                        {{ t('logout', 'Đăng xuất') }}
                    </button>
                </div>
            </div>
        </div>
    </header>
</template>
