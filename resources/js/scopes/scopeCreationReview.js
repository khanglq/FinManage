export function resolveCreationChoices(draft, defaultTimezone, defaultCurrency) {
    return {
        business_timezone: draft.business_timezone || defaultTimezone || '',
        currency: draft.currency || defaultCurrency || '',
    };
}
