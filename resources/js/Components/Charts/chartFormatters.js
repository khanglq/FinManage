export function formatMoney(value, currency = 'VND', decimals = 3) {
    return `${Number(value || 0).toLocaleString('vi-VN', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    })} ${currency}`;
}
