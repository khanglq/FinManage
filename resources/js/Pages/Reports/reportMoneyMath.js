const SCALE = 1000n;

function units(value) {
    const match = String(value).match(/^([+-]?)(\d+)(?:\.(\d{1,3}))?$/);
    if (!match) throw new Error('Invalid report amount');
    const magnitude = BigInt(match[2]) * SCALE + BigInt((match[3] || '').padEnd(3, '0') || '0');
    return match[1] === '-' ? -magnitude : magnitude;
}

function format(value) {
    const negative = value < 0n;
    const magnitude = negative ? -value : value;
    return `${negative ? '-' : ''}${magnitude / SCALE}.${String(magnitude % SCALE).padStart(3, '0')}`;
}

export function sumReportAmounts(values) {
    return format(values.reduce((total, value) => total + units(value), 0n));
}

export function subtractReportAmounts(left, right) {
    return format(units(left) - units(right));
}
