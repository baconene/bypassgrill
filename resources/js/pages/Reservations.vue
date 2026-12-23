<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CalendarDays, ChevronLeft, ChevronRight, ChevronRight as Go, Eye, EyeOff, MapPin, Plus, RefreshCw, StickyNote, Users } from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import type { OrderTypeFilter, Reservation } from '@/components/reservations/reservations';
import { dateKey, dayLabel, deliveryAddress, isActive, matchesOrderType, normalizeOrderTypeFilter, orderTypeFilters, peso, reservationNote, statusClass, statusLabel, timeLabel, totalOf, typeLabel } from '@/components/reservations/reservations';
import '@/components/reservations/grill-page.css';
import api from '@/utils/api';

defineOptions({ layout: { breadcrumbs: [{ title: 'Reservations', href: '/reservations' }] } });

// The selected day lives in the URL, so Back from a reservation returns to the same day
const initial = new URLSearchParams(window.location.search).get('date');
const selected = ref(initial && /^\d{4}-\d{2}-\d{2}$/.test(initial) ? initial : dateKey(new Date()));
const month = ref(new Date(selected.value + 'T00:00:00'));
month.value.setDate(1);
const rows = ref<Reservation[]>([]);
const busy = ref(false);
const todayKey = dateKey(new Date());

// Screenshot mode for social posts: hides counts, guests, money, addresses and notes; keeps the
// booked days shaded, and shortens names to "Maria S." so no customer's full
// name is posted. Remembered on this device only.
const HIDE_KEY = 'reservations.hideNumbers';
const readHide = () => {
    try {
        return localStorage.getItem(HIDE_KEY) === '1';
    } catch {
        return false;
    }
};
const hideNumbers = ref(readHide());
const FILTER_KEY = 'reservations.orderTypeFilter';
const readFilter = () => {
    try {
        return normalizeOrderTypeFilter(sessionStorage.getItem(FILTER_KEY));
    } catch {
        return 'all' as const;
    }
};
const orderFilter = ref<OrderTypeFilter>(readFilter());
watch(orderFilter, (value) => {
    try {
        sessionStorage.setItem(FILTER_KEY, value);
    } catch {
        // The filter still works if storage is blocked.
    }
});
watch(hideNumbers, (on) => {
    try {
        localStorage.setItem(HIDE_KEY, on ? '1' : '0');
    } catch {
        // Storage blocked: the toggle still works for this visit.
    }
});
const shortName = (name: string) => {
    const parts = (name || '').trim().split(/\s+/);

    return parts.length > 1 ? `${parts[0]} ${parts[parts.length - 1][0]}.` : parts[0] || 'Guest';
};

const activeRows = computed(() => rows.value.filter(isActive));
const toConfirm = computed(() => rows.value.filter((r) => r.status === 'pending').length);
const unpaid = computed(() => activeRows.value.filter((r) => !r.order_id).reduce((n, r) => n + Number(r.planned_total || 0), 0));
const byDay = computed(() => {
    const map = new Map<string, Reservation[]>();
    rows.value.forEach((r) => {
        const k = r.reserved_local.slice(0, 10);
        map.set(k, [...(map.get(k) ?? []), r]);
    });

    return map;
});
const cells = computed(() => {
    const y = month.value.getFullYear(), m = month.value.getMonth();
    const out: ({ day: number; key: string; count: number; pending: boolean } | null)[] = Array(new Date(y, m, 1).getDay()).fill(null);

    for (let d = 1; d <= new Date(y, m + 1, 0).getDate(); d++) {
        const key = dateKey(new Date(y, m, d));
        const day = (byDay.value.get(key) ?? []).filter(isActive);
        out.push({ day: d, key, count: day.length, pending: day.some((r) => r.status === 'pending') });
    }

    return out;
});
const dayRows = computed(() => [...(byDay.value.get(selected.value) ?? [])].sort((a, b) => a.reserved_local.localeCompare(b.reserved_local)));
// Cancelled and no-show bookings stay out of a screenshot.
const visibleDayRows = computed(() => hideNumbers.value ? dayRows.value.filter(isActive) : dayRows.value);
const shownRows = computed(() => visibleDayRows.value.filter((r) => matchesOrderType(r, orderFilter.value)));
const filters = computed(() => orderTypeFilters
    .filter((filter) => filter.value !== 'unassigned' || orderFilter.value === 'unassigned' || visibleDayRows.value.some((r) => !r.order_type))
    .map((filter) => ({ ...filter, count: visibleDayRows.value.filter((r) => matchesOrderType(r, filter.value)).length })));
const dayGuests = computed(() => shownRows.value.filter(isActive).reduce((n, r) => n + Number(r.party_size || 0), 0));

function remember() {
    history.replaceState(history.state, '', `/reservations?date=${selected.value}`);
}
async function load() {
    busy.value = true;

    try {
        const y = month.value.getFullYear(), m = month.value.getMonth();
        rows.value = (await api.get('/api/v1/reservations', {
            params: { from: dateKey(new Date(y, m, 1)) + ' 00:00:00', to: dateKey(new Date(y, m + 1, 0)) + ' 23:59:59' },
        })).data;
    } catch {
        toast.error('Could not load reservations.');
    } finally {
        busy.value = false;
    }
}
function move(n: number) {
    month.value = new Date(month.value.getFullYear(), month.value.getMonth() + n, 1);
    load();
}
function goToday() {
    selected.value = todayKey;
    month.value = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
    remember();
    load();
}
function choose(key: string) {
    selected.value = key;
    remember();
}
onMounted(load);
</script>

<template>
    <Head title="Reservations" />
    <div class="grill-page flex flex-col">
    <div class="mx-auto flex w-full min-w-0 max-w-3xl flex-1 flex-col gap-3 p-3 sm:p-6">
        <header class="flex items-center justify-between gap-2">
            <div>
                <p class="grill-eyebrow"><CalendarDays class="size-3.5" /> BYPASS GRILL / RESERVATIONS</p>
                <h1 class="grill-title mt-1.5">{{ month.toLocaleDateString('en-PH', { month: 'long' }) }} <em>{{ month.getFullYear() }}.</em></h1>
            </div>
            <div class="flex items-center gap-2">
                <button
                    type="button"
                    class="flex h-10 items-center gap-1.5 rounded-lg border px-3 text-xs font-bold transition active:scale-95"
                    :class="hideNumbers ? 'border-[#24231e] bg-[#24231e] text-white' : 'border-[#ded7cb] bg-[#fffcf6]'"
                    :aria-pressed="hideNumbers"
                    :title="hideNumbers ? 'Show numbers' : 'Hide numbers for a screenshot'"
                    @click="hideNumbers = !hideNumbers"
                >
                    <EyeOff v-if="hideNumbers" class="size-4" /><Eye v-else class="size-4" />
                    <span class="hidden sm:inline">{{ hideNumbers ? 'Show numbers' : 'Hide numbers' }}</span>
                </button>
                <button v-if="!hideNumbers" type="button" class="grid size-10 place-items-center rounded-lg border border-[#ded7cb] bg-[#fffcf6]" :disabled="busy" aria-label="Refresh" @click="load">
                    <RefreshCw class="size-4" :class="{ 'animate-spin': busy }" />
                </button>
                <Link v-if="!hideNumbers" :href="`/reservations/new?date=${selected}`" class="flex h-10 items-center gap-1.5 rounded-lg bg-[#c3441c] px-3.5 text-sm font-bold text-white hover:bg-[#a73513]">
                    <Plus class="size-4" /> New
                </Link>
            </div>
        </header>

        <dl v-if="!hideNumbers" class="grid grid-cols-[repeat(3,minmax(0,1fr))] gap-2">
            <div class="rounded-lg border border-[#e4c4ab] bg-[#f2e5d8] px-3 py-2">
                <dt class="text-[11px] font-semibold text-[#68665f]">This month</dt>
                <dd class="text-xl font-extrabold text-[#ad3b19]">{{ activeRows.length }}</dd>
            </div>
            <div class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] px-3 py-2">
                <dt class="text-[11px] font-semibold text-[#68665f]">To confirm</dt>
                <dd class="text-xl font-extrabold">{{ toConfirm }}</dd>
            </div>
            <div class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] px-3 py-2">
                <dt class="text-[11px] font-semibold text-[#68665f]">Unpaid orders</dt>
                <dd class="truncate text-xl font-extrabold">{{ peso(unpaid).replace('.00', '') }}</dd>
            </div>
        </dl>

        <section class="rounded-xl border border-[#ded7cb] bg-[#fffcf6] p-3" aria-label="Calendar">
            <div class="mb-2 flex items-center justify-between">
                <button type="button" class="grid size-9 place-items-center rounded-lg border border-[#ded7cb]" aria-label="Previous month" @click="move(-1)"><ChevronLeft class="size-4" /></button>
                <button type="button" class="rounded-lg border border-[#ded7cb] px-3 py-1.5 text-xs font-bold" @click="goToday">Today</button>
                <button type="button" class="grid size-9 place-items-center rounded-lg border border-[#ded7cb]" aria-label="Next month" @click="move(1)"><ChevronRight class="size-4" /></button>
            </div>
            <div class="grid grid-cols-[repeat(7,minmax(0,1fr))] text-center text-[10px] font-bold tracking-wider text-[#777268]">
                <span v-for="(d, i) in ['S', 'M', 'T', 'W', 'T', 'F', 'S']" :key="i" class="py-1">{{ d }}</span>
            </div>
            <div class="grid grid-cols-[repeat(7,minmax(0,1fr))] gap-1">
                <template v-for="(cell, i) in cells" :key="i">
                    <span v-if="!cell" aria-hidden="true"></span>
                    <button
                        v-else
                        type="button"
                        :aria-pressed="selected === cell.key"
                        :aria-label="`${dayLabel(cell.key)}, ${cell.count} reservation${cell.count === 1 ? '' : 's'}`"
                        class="relative flex h-11 flex-col items-center justify-center rounded-lg text-sm font-bold transition sm:h-14"
                        :class="[
                            selected === cell.key ? 'bg-[#24231e] text-white' : cell.count ? 'bg-[#f2e5d8] text-[#24231e]' : 'hover:bg-[#f6f2e9]',
                            cell.key === todayKey && selected !== cell.key ? 'ring-1 ring-[#c3441c]' : '',
                        ]"
                        @click="choose(cell.key)"
                    >
                        {{ cell.day }}
                        <span v-if="cell.count && !hideNumbers" class="mt-0.5 text-[10px] font-extrabold leading-none" :class="selected === cell.key ? 'text-[#ffb35c]' : 'text-[#ad3b19]'">
                            {{ cell.count }}
                        </span>
                        <i v-if="cell.pending && !hideNumbers" class="absolute right-1 top-1 size-1.5 rounded-full bg-amber-500" aria-hidden="true"></i>
                    </button>
                </template>
            </div>
            <p v-if="hideNumbers" class="mt-2 flex items-center gap-1.5 text-[11px] text-[#777268]"><i class="inline-block size-2.5 rounded-sm bg-[#f2e5d8] ring-1 ring-[#e4c4ab]"></i> Booked days</p>
            <p v-else class="mt-2 text-[11px] text-[#777268]">Numbers show reservations per day · <i class="inline-block size-1.5 rounded-full bg-amber-500"></i> has one to confirm</p>
        </section>

        <section class="rounded-xl border border-[#ded7cb] bg-[#fffcf6]" aria-live="polite">
            <div class="flex items-baseline justify-between gap-2 border-b border-[#ece5da] px-3 py-2.5">
                <h2 class="font-extrabold">{{ dayLabel(selected) }}</h2>
                <span v-if="!hideNumbers" class="shrink-0 text-right text-xs text-[#68665f]">{{ shownRows.length }}<template v-if="orderFilter !== 'all'"> of {{ dayRows.length }}</template> booking{{ dayRows.length === 1 ? '' : 's' }}<template v-if="dayGuests"> · {{ dayGuests }} guests</template></span>
            </div>
            <div class="border-b border-[#ece5da] px-3 py-2.5">
                <p class="mb-1.5 text-[11px] font-semibold text-[#68665f]">Order type</p>
                <div role="group" aria-label="Filter selected day by order type" class="flex flex-wrap gap-1.5">
                    <button
                        v-for="filter in filters"
                        :key="filter.value"
                        type="button"
                        class="inline-flex min-h-11 items-center gap-1.5 rounded-lg border px-2.5 text-xs font-bold transition focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#ad3b19]"
                        :class="orderFilter === filter.value ? 'border-[#24231e] bg-[#24231e] text-white' : 'border-[#ded7cb] bg-[#fffcf6] text-[#24231e] hover:bg-[#f2e5d8]'"
                        :aria-pressed="orderFilter === filter.value"
                        @click="orderFilter = filter.value"
                    >
                        {{ filter.label }}
                        <span v-if="!hideNumbers" class="rounded px-1 py-0.5 text-[10px] tabular-nums" :class="orderFilter === filter.value ? 'bg-white/15 text-white' : 'bg-[#f2e5d8] text-[#ad3b19]'">{{ filter.count }}</span>
                    </button>
                </div>
            </div>
            <ul v-if="shownRows.length" class="divide-y divide-[#ece5da]">
                <li v-for="r in shownRows" :key="r.id">
                    <Link :href="`/reservations/${r.id}`" class="flex flex-col gap-2 px-3 py-3 hover:bg-[#f9f5ee]" :class="{ 'opacity-60': !isActive(r) }">
                        <span class="flex min-w-0 items-center gap-3">
                            <span class="w-16 shrink-0 text-sm font-extrabold">{{ timeLabel(r.reserved_local) }}</span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-bold">{{ hideNumbers ? shortName(r.contact_name) : r.contact_name }}</span>
                                <span v-if="hideNumbers" class="block truncate text-xs text-[#68665f]">{{ typeLabel(r.order_type) }}</span>
                                <span v-else class="block truncate text-xs text-[#68665f]">
                                    {{ typeLabel(r.order_type) }} · {{ r.party_size }} pax<template v-if="r.items.length"> · {{ r.items.reduce((n, i) => n + i.quantity, 0) }} items {{ peso(totalOf(r)) }}</template>
                                </span>
                            </span>
                            <span class="flex shrink-0 flex-col items-end gap-1">
                                <span v-if="!hideNumbers" class="rounded-full px-2 py-0.5 text-[10px] font-extrabold" :class="statusClass[r.status]">{{ statusLabel(r.status) }}</span>
                                <span v-if="r.order_id && !hideNumbers" class="text-[10px] font-extrabold text-emerald-800">Paid</span>
                                <span v-else-if="!hideNumbers && r.source === 'online'" class="text-[10px] font-bold text-[#ad3b19]">Homepage</span>
                            </span>
                            <Go class="size-4 shrink-0 text-[#a8a192]" />
                        </span>
                        <span v-if="deliveryAddress(r, hideNumbers)" class="flex min-w-0 items-start gap-1.5 rounded-lg bg-[#f6f2e9] px-2.5 py-2 text-xs leading-relaxed text-[#4c4942] sm:ml-[4.75rem]">
                            <MapPin class="mt-0.5 size-3.5 shrink-0 text-[#ad3b19]" aria-hidden="true" />
                            <span class="min-w-0 whitespace-pre-line break-words"><span class="font-bold">Deliver to:</span> {{ deliveryAddress(r, hideNumbers) }}</span>
                        </span>
                        <span v-if="reservationNote(r, hideNumbers)" class="flex min-w-0 items-start gap-2 rounded-lg border border-[#dfaa70] border-l-4 border-l-[#ad3b19] bg-[#fff1d9] px-2.5 py-2 text-xs leading-relaxed text-[#573213] sm:ml-[4.75rem]">
                            <StickyNote class="mt-0.5 size-4 shrink-0 text-[#ad3b19]" aria-hidden="true" />
                            <span class="min-w-0 flex-1">
                                <span class="block font-extrabold text-[#983814]">Reservation note</span>
                                <span class="block whitespace-pre-wrap [overflow-wrap:anywhere]">{{ reservationNote(r, hideNumbers) }}</span>
                            </span>
                        </span>
                    </Link>
                </li>
            </ul>
            <div v-else class="flex flex-col items-center gap-2 px-4 py-8 text-center text-sm text-[#68665f]">
                <Users class="size-6 text-[#ad3b19]" />
                <template v-if="visibleDayRows.length">
                    No {{ orderTypeFilters.find((filter) => filter.value === orderFilter)?.label.toLowerCase() }} reservations on this day.
                    <button type="button" class="min-h-11 font-bold text-[#ad3b19] underline" @click="orderFilter = 'all'">Show all reservations</button>
                </template>
                <template v-else>
                    No reservations on this day.
                    <Link v-if="!hideNumbers" :href="`/reservations/new?date=${selected}`" class="font-bold text-[#ad3b19] underline">Add one</Link>
                </template>
            </div>
        </section>
        </div>
    </div>
</template>
