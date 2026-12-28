/** Dates are supplied by the server's scope clock, never inferred from a device timezone. */
export function scopeBusinessToday(scope) {
    return typeof scope?.businessToday === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(scope.businessToday)
        ? scope.businessToday : '';
}

export function scopeMonthStart(scope) {
    const today = scopeBusinessToday(scope);
    return today ? `${today.slice(0, 7)}-01` : '';
}

export function formatScopeInstant(value, scope, locale = 'vi-VN') {
    if (!value || !scope?.businessTimezone) return '—';
    const instant = new Date(value);
    if (Number.isNaN(instant.getTime())) return '—';
    try {
        return new Intl.DateTimeFormat(locale, { dateStyle: 'short', timeStyle: 'short', timeZone: scope.businessTimezone }).format(instant);
    } catch {
        return '—';
    }
}

export function scopeInstantDate(value, scope) {
    if (!value || !scope?.businessTimezone) return '—';
    const instant = new Date(value);
    if (Number.isNaN(instant.getTime())) return '—';
    try {
        const parts = Object.fromEntries(new Intl.DateTimeFormat('en-CA', {
            timeZone: scope.businessTimezone, year: 'numeric', month: '2-digit', day: '2-digit',
        }).formatToParts(instant).map(({ type, value: part }) => [type, part]));
        return `${parts.year}-${parts.month}-${parts.day}`;
    } catch {
        return '—';
    }
}
