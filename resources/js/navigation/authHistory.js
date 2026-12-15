import { router } from '@inertiajs/vue3';

let channel;

export function installAuthHistorySync() {
    if (typeof window === 'undefined' || !('BroadcastChannel' in window)) return;
    channel = new BroadcastChannel('finmanage-auth-history');
    channel.addEventListener('message', (event) => {
        if (event.data?.type !== 'session-ended') return;
        router.clearHistory();
        if (window.location.pathname !== '/login') window.location.replace('/login');
    });
}

export function broadcastSessionEnded() {
    channel?.postMessage({ type: 'session-ended' });
}
