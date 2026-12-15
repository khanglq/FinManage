import { reactive } from 'vue';
import { router } from '@inertiajs/vue3';
import { dirtyRegistry } from './dirtyRegistry';

export const dirtyNavigation = reactive({ pending: null });
let allowNextVisit = false;

export function requestGuardedAction(action, isDirty = () => dirtyRegistry.isDirty()) {
    if (!isDirty()) {
        action();
        return;
    }
    dirtyNavigation.pending = action;
}

export function stayOnPage() {
    dirtyNavigation.pending = null;
    requestAnimationFrame(() => dirtyRegistry.focusLast());
}

export function leavePage() {
    const action = dirtyNavigation.pending;
    dirtyNavigation.pending = null;
    if (action) {
        allowNextVisit = true;
        action();
        queueMicrotask(() => { allowNextVisit = false; });
    }
}

export function installDirtyNavigationGuard(message) {
    let allowHistoryTraversal = false;
    const removeBefore = router.on('before', event => {
        if (allowNextVisit || event.detail.visit.method !== 'get' || !dirtyRegistry.isDirty()) return;
        if (!window.confirm(message())) {
            requestAnimationFrame(() => dirtyRegistry.focusLast());
            return false;
        }
    });
    const beforeUnload = event => {
        if (!dirtyRegistry.isDirty()) return;
        event.preventDefault();
        event.returnValue = '';
    };
    window.addEventListener('beforeunload', beforeUnload);
    const onNavigate = event => {
        if (allowHistoryTraversal || event.navigationType !== 'traverse' || !event.cancelable || !event.destination.sameDocument || !event.destination.key || !dirtyRegistry.isDirty()) return;
        const key = event.destination.key;
        event.preventDefault();
        requestGuardedAction(() => {
            allowHistoryTraversal = true;
            window.navigation.traverseTo(key).finished.catch(() => {}).finally(() => { allowHistoryTraversal = false; });
        });
    };
    window.navigation?.addEventListener('navigate', onNavigate);
    return () => {
        removeBefore();
        window.removeEventListener('beforeunload', beforeUnload);
        window.navigation?.removeEventListener('navigate', onNavigate);
    };
}
