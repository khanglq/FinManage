export function personalReportDrilldown(filters, selection) {
    const params = new URLSearchParams({ report_view: '1', report_currency: selection.currency });
    let from = filters.date_from || '';
    let to = filters.date_to || '';
    if (selection.month) {
        const [year, month] = selection.month.split('-').map(Number);
        const start = `${selection.month}-01`;
        const end = new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10);
        from = from && from > start ? from : start;
        to = to && to < end ? to : end;
    }
    if (from) params.set('date_from', from);
    if (to) params.set('date_to', to);
    if (filters.type) params.set('report_direction', filters.type);
    if (filters.account_id) params.set('account_id', String(filters.account_id));
    const hasSelection = Object.prototype.hasOwnProperty.call(selection, 'subCategoryId');
    const category = hasSelection ? selection.subCategoryId : filters.sub_category_id;
    if (category) params.set('sub_category_id', String(category));
    else if (hasSelection) params.set('report_uncategorized', '1');
    return `/personal/finance/transactions?${params}`;
}

function scopeReportDrilldown(basePath, filters, selection) {
    const params = new URLSearchParams();
    let from = filters.date_from || '';
    let to = filters.date_to || '';
    if (selection.month) {
        const [year, month] = selection.month.split('-').map(Number);
        const start = `${selection.month}-01`;
        const end = new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10);
        from = from && from > start ? from : start;
        to = to && to < end ? to : end;
    }
    if (from) params.set('date_from', from);
    if (to) params.set('date_to', to);
    if (filters.type) params.set('type', filters.type);
    if (filters.account_id) params.set('account_id', String(filters.account_id));
    const hasSelection = Object.prototype.hasOwnProperty.call(selection, 'subCategoryId');
    const category = hasSelection ? selection.subCategoryId : filters.sub_category_id;
    if (category) params.set('sub_category_id', String(category));
    else if (hasSelection) params.set('report_uncategorized', '1');
    if (selection.currency) params.set('report_currency', selection.currency);
    return `${basePath}/reports/transactions/all?${params}`;
}

export function projectReportDrilldown(code, filters, selection) {
    return scopeReportDrilldown(`/projects/${encodeURIComponent(code)}`, filters, selection);
}

export function teamReportDrilldown(code, filters, selection) {
    return scopeReportDrilldown(`/teams/${encodeURIComponent(code)}`, filters, selection);
}
