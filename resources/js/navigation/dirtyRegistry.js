export function createDirtyRegistry() {
    const entries = new Set();
    return {
        register(entry) {
            entries.add(entry);
            return () => entries.delete(entry);
        },
        activate(entry) {
            if (entries.has(entry)) {
                entries.delete(entry);
                entries.add(entry);
            }
        },
        isDirty() { return [...entries].some(entry => entry.isDirty()); },
        focusLast() { [...entries].reverse().find(entry => entry.isDirty())?.focus?.(); },
    };
}

export const dirtyRegistry = createDirtyRegistry();
