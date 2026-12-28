import { scopeBusinessToday } from './scopeDate.js';

export function newGoalProgressIntent(scope) {
    const key = crypto.randomUUID ? crypto.randomUUID() : Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('');
    return { idempotency_key: key, recorded_on: scopeBusinessToday(scope) };
}
