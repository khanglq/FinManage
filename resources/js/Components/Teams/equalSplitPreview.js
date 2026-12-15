export function equalSplitPreview(amount, currency, participantIds, creatorId) {
    const scale = { VND: 0, USD: 2 }[String(currency || '').toUpperCase()];
    const members = participantIds.map(String);
    const match = String(amount ?? '').trim().match(/^(\d+)(?:\.(\d+))?$/);
    if (scale === undefined || !match || members.length === 0 || new Set(members).size !== members.length) return null;

    const fraction = match[2] || '';
    if (/[1-9]/.test(fraction.slice(scale))) return null;
    const multiplier = 10n ** BigInt(scale);
    const total = BigInt(match[1]) * multiplier + BigInt((fraction.slice(0, scale).padEnd(scale, '0')) || '0');
    if (total < BigInt(members.length)) return null;

    const count = BigInt(members.length);
    const base = total / count;
    const remainder = Number(total % count);
    const creator = String(creatorId ?? '');
    const priority = members.includes(creator) ? [creator, ...members.filter((id) => id !== creator)] : members;
    const bonuses = new Set(priority.slice(0, remainder));
    return Object.fromEntries(members.map((id) => {
        const units = base + (bonuses.has(id) ? 1n : 0n);
        const whole = units / multiplier;
        const decimal = scale === 0 ? '000' : `${String(units % multiplier).padStart(scale, '0')}0`;
        return [id, `${whole}.${decimal}`];
    }));
}
