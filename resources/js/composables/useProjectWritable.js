import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

export function useProjectWritable(project) {
    const page = usePage();
    return computed(() => project()?.status === 'active'
        && page.props.activeScope?.kind === 'project'
        && page.props.activeScope?.writable === true);
}
