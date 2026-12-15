import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

export function useI18nText() {
    const page = usePage();
    const translations = computed(() => page.props.translations || {});

    function t(key, fallback = '') {
        return translations.value[key] || fallback || key;
    }

    return { t };
}
