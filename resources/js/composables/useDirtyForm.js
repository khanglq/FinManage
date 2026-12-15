import { onBeforeUnmount } from 'vue';
import { dirtyRegistry } from '../navigation/dirtyRegistry';

export function useDirtyForm(form, active = () => true) {
    let lastFocused = null;
    const guard = {
        isDirty: () => active() && form.isDirty,
        focus: () => { if (lastFocused?.isConnected) lastFocused.focus(); },
    };
    const unregister = dirtyRegistry.register(guard);
    onBeforeUnmount(unregister);
    return event => { lastFocused = event.target; dirtyRegistry.activate(guard); };
}
