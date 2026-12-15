<script setup>
import { Clipboard, FileDown, FileText, Printer } from '@lucide/vue';
import { useI18nText } from '../../i18n';

const props = defineProps({
    csvUrl: { type: String, default: '' },
    csvTestid: { type: String, default: 'export-csv' },
    copyText: { type: String, default: '' },
});
const { t } = useI18nText();

async function copyRows() {
    if (! props.copyText || ! navigator.clipboard) {
        return;
    }

    await navigator.clipboard.writeText(props.copyText);
}

function printPage() {
    window.print();
}
</script>

<template>
    <div class="export-actions" :aria-label="t('export_actions', 'Export actions')">
        <button class="btn btn-outline-secondary btn-sm" type="button" data-testid="export-copy" :title="t('copy', 'Copy')" @click="copyRows">
            <Clipboard :size="15" />
            <span>{{ t('copy', 'Copy') }}</span>
        </button>
        <a v-if="csvUrl" class="btn btn-outline-secondary btn-sm" :href="csvUrl" :data-testid="csvTestid" :title="t('export_csv', 'Export CSV')">
            <FileDown :size="15" />
            <span>{{ t('export_csv_short', 'CSV') }}</span>
        </a>
        <button class="btn btn-outline-secondary btn-sm" type="button" data-testid="export-pdf" :title="t('export_pdf', 'Export PDF')" @click="printPage">
            <FileText :size="15" />
            <span>{{ t('export_pdf_short', 'PDF') }}</span>
        </button>
        <button class="btn btn-outline-secondary btn-sm" type="button" data-testid="export-print" :title="t('print', 'Print')" @click="printPage">
            <Printer :size="15" />
            <span>{{ t('print', 'Print') }}</span>
        </button>
    </div>
</template>
