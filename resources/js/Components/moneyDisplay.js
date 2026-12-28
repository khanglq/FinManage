export function formatMoneyAmount(amount, decimals = 3) {
    const digits = Number(decimals);
    const text = String(amount || 0).trim();
    const match = text.match(/^([+-]?)(\d+)(?:\.(\d+))?$/);
    if (!match || !Number.isInteger(digits) || digits < 0 || digits > 20) {
        return Number(amount || 0).toLocaleString('vi-VN', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals,
        });
    }

    const fraction = match[3] || '';
    const scale = 10n ** BigInt(digits);
    let units = BigInt(match[2]) * scale + BigInt(fraction.slice(0, digits).padEnd(digits, '0') || '0');
    if (fraction.length > digits && fraction[digits] >= '5') units += 1n;
    const whole = (units / scale).toLocaleString('vi-VN');
    const decimal = digits ? `,${String(units % scale).padStart(digits, '0')}` : '';
    const sign = match[1] === '-' ? '-' : '';
    return `${sign}${whole}${decimal}`;
}

// Preserve meaningful fractions (including legacy values) rather than rounding them away.
export function formatCurrencyAmount(amount, currency, language = 'vi') {
    const locale = language === 'en' ? 'en-US' : 'vi-VN';
    const minimum = String(currency || '').toUpperCase() === 'USD' ? 2 : 0;
    const text = String(amount ?? '0').trim();
    const match = text.match(/^([+-]?)(\d+)(?:\.(\d+))?$/);
    if (!match) return text;
    const whole = BigInt(match[2]).toLocaleString(locale);
    const fraction = (match[3] || '').replace(/0+$/, '').padEnd(minimum, '0');
    const separator = locale === 'en-US' ? '.' : ',';
    return `${match[1] === '-' ? '-' : ''}${whole}${fraction ? separator + fraction : ''}`;
}
