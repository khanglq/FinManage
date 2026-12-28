import { formatCurrencyAmount } from '../moneyDisplay.js';

export function formatMoney(value, currency = 'VND', language = 'vi') {
    return `${formatCurrencyAmount(value, currency, language)} ${currency}`;
}
