<script setup>
import { computed, ref } from 'vue';
import AuthenticatedLayout from '../../Layouts/AuthenticatedLayout.vue';
import FinanceCalendar from '../../Components/Calendar/FinanceCalendar.vue';
import MoneyText from '../../Components/MoneyText.vue';
import ContentCard from '../../Components/Ui/ContentCard.vue';
import EmptyState from '../../Components/Ui/EmptyState.vue';
import StatusBadge from '../../Components/Ui/StatusBadge.vue';
import { useI18nText } from '../../i18n';

const props = defineProps({ events: Array });
const { t } = useI18nText();
const selectedEvent = ref(null);

const typeMeta = computed(() => ({
    income: { label: t('income', 'Thu'), color: '#0ab39c', tone: 'success' },
    expense: { label: t('expense', 'Chi'), color: '#f06548', tone: 'danger' },
    upcoming_income: { label: t('upcoming_income', 'Thu sắp tới'), color: '#299cdb', tone: 'info' },
    upcoming_expense: { label: t('upcoming_expense', 'Chi sắp tới'), color: '#f7b84b', tone: 'warning' },
}));

function selectEvent(event) {
    selectedEvent.value = event;
}
</script>

<template>
    <AuthenticatedLayout :title="t('calendar', 'Lịch giao dịch')" :subtitle="t('calendar_subtitle', 'Theo dõi ngày ghi nhận và các khoản sắp tới')">
        <div class="row g-3">
            <div class="col-xl-9">
                <ContentCard :title="t('month_calendar', 'Lịch tháng')" :subtitle="t('calendar_card_subtitle', 'Click vào sự kiện để xem chi tiết')">
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <span v-for="meta in typeMeta" :key="meta.label" class="d-inline-flex align-items-center gap-1 small">
                            <i class="legend-dot" :style="{ backgroundColor: meta.color }" />
                            {{ meta.label }}
                        </span>
                    </div>
                    <FinanceCalendar :events="events" @event-click="selectEvent" />
                </ContentCard>
            </div>
            <div class="col-xl-3">
                <ContentCard :title="t('details', 'Chi tiết')" :subtitle="t('selected_event_subtitle', 'Thông tin sự kiện đang chọn')">
                    <div v-if="selectedEvent" class="d-grid gap-3">
                        <div>
                            <strong>{{ selectedEvent.title }}</strong>
                            <div class="small text-muted">{{ selectedEvent.start || selectedEvent.date }}</div>
                        </div>
                        <div class="fs-5 fw-bold"><MoneyText :amount="selectedEvent.amount" :currency="selectedEvent.currency" /></div>
                        <StatusBadge :tone="typeMeta[selectedEvent.type]?.tone || 'neutral'">
                            {{ typeMeta[selectedEvent.type]?.label || selectedEvent.type }}
                        </StatusBadge>
                        <div class="small">
                            <div class="text-muted">{{ t('account', 'Tài khoản') }}</div>
                            <div>{{ selectedEvent.account }}</div>
                        </div>
                        <div class="small">
                            <div class="text-muted">{{ t('category', 'Hạng mục') }}</div>
                            <div>{{ selectedEvent.category }} / {{ selectedEvent.sub_category }}</div>
                        </div>
                    </div>
                    <EmptyState v-else :title="t('select_transaction', 'Chọn một giao dịch')" :message="t('select_transaction_message', 'Chi tiết sẽ hiển thị tại đây sau khi bạn chọn sự kiện trên lịch.')" />
                </ContentCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
