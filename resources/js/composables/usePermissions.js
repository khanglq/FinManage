import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

export function permissionAvailableForScope(permission, scope) {
    if (scope?.kind !== 'organization' || scope.writable !== false) return true;
    return permission.endsWith('.view') || permission.endsWith('.export');
}

export function usePermissions() {
    const page = usePage();
    const permissions = computed(() => new Set(page.props.auth?.permissions || []));

    function can(permission) {
        return permissions.value.has(permission) && permissionAvailableForScope(permission, page.props.activeScope);
    }

    function canAll(requiredPermissions) {
        return requiredPermissions.every(can);
    }

    function canAny(requiredPermissions) {
        return requiredPermissions.some(can);
    }

    return { can, canAll, canAny, permissions };
}
