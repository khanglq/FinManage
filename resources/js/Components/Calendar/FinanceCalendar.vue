<script setup>
import { computed } from 'vue';
import FullCalendar from '@fullcalendar/vue3';
import dayGridPlugin from '@fullcalendar/daygrid';
import viLocale from '@fullcalendar/core/locales/vi';
import { formatCurrencyAmount } from '../moneyDisplay';
import { useI18nText } from '../../i18n';

const props = defineProps({
    events: { type: Array, default: () => [] },
    compact: { type: Boolean, default: false },
});
const emit = defineEmits(['eventClick']);
const { t } = useI18nText();

const typeMeta = computed(() => ({
    income: { color: '#0ab39c' },
    expense: { color: '#f06548' },
    upcoming_income: { color: '#299cdb' },
    upcoming_expense: { color: '#f7b84b' },
}));

const calendarEvents = computed(() => props.events.map((event) => ({
    ...event,
    start: event.start || event.date,
    backgroundColor: typeMeta.value[event.type]?.color || '#405189',
    borderColor: 'transparent',
    extendedProps: {
        ...event,
        start: event.start || event.date,
    },
})));

function eventContent(info) {
    const wrapper = document.createElement('span');
    wrapper.className = 'finance-calendar-event';

    const title = document.createElement('span');
    title.className = 'finance-calendar-event-title';
    title.textContent = info.event.title;
    wrapper.appendChild(title);

    if (! props.compact && info.event.extendedProps.amount != null) {
        const amount = document.createElement('span');
        amount.className = 'finance-calendar-event-amount';
        const currency = info.event.extendedProps.currency || 'UNKNOWN';
        const language = t('calendar_locale', 'vi');
        const label = currency === 'UNKNOWN' ? t('currency_unknown') : currency;
        amount.textContent = `${formatCurrencyAmount(info.event.extendedProps.amount, currency, language)} ${label}`;
        amount.title = t('money_format_explanation');
        wrapper.appendChild(amount);
    }

    return { domNodes: [wrapper] };
}

const options = computed(() => ({
    plugins: [dayGridPlugin],
    locale: t('calendar_locale', 'vi') === 'vi' ? viLocale : 'en',
    initialView: 'dayGridMonth',
    events: calendarEvents.value,
    height: 'auto',
    dayMaxEvents: props.compact ? 2 : true,
    fixedWeekCount: true,
    headerToolbar: props.compact
        ? { left: 'title', center: '', right: 'prev,next today' }
        : { left: 'prev,next today', center: 'title', right: '' },
    eventContent,
    eventClick(info) {
        emit('eventClick', info.event.extendedProps);
    },
}));
</script>

<template>
    <div class="finance-calendar" :class="{ 'finance-calendar-compact': compact }">
        <FullCalendar :options="options" />
    </div>
</template>
