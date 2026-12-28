// ECharts uses JavaScript numbers. Keep exact strings for the table and suppress
// the chart if converting a stored thousandth to Number would change its value.
function isChartSafe(value) {
    const match = String(value).match(/^([+-]?)(\d+)(?:\.(\d{0,3}))?$/);
    if (!match) return false;
    const scaled = BigInt(match[2]) * 1000n + BigInt((match[3] || '').padEnd(3, '0'));
    const signed = match[1] === '-' ? -scaled : scaled;
    const numeric = Number(value);
    const converted = Math.round(numeric * 1000);
    return Number.isFinite(numeric) && Number.isSafeInteger(converted) && BigInt(converted) === signed;
}

export function monthlyCashflowTrends(rows) {
    const groups = new Map();
    for (const row of rows) {
        const currency = row.currency || 'UNKNOWN';
        if (!groups.has(currency)) groups.set(currency, { currency, safe: true, rows: [] });
        const group = groups.get(currency);
        const income = row.income_total ?? '0.000';
        const expense = row.expense_total ?? '0.000';
        group.safe &&= isChartSafe(income) && isChartSafe(expense);
        group.rows.push({ month: row.month, income, expense });
    }
    return [...groups.values()];
}
