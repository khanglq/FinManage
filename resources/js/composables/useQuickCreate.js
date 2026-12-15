import { router, usePage } from '@inertiajs/vue3';
import { watch } from 'vue';

export function useQuickCreate(parameter, allowedValues, open) {
    const page = usePage();

    watch(() => page.url, (url) => {
        const target = new URL(url, window.location.origin);
        const value = target.searchParams.get(parameter);
        if (!allowedValues.includes(value)) return;

        open(value);
        target.searchParams.delete(parameter);
        router.replace({
            url: target.pathname + target.search + target.hash,
            preserveState: true,
            preserveScroll: true,
        });
    }, { immediate: true });
}
