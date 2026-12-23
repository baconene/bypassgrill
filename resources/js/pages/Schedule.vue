<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CalendarClock,
    CalendarDays,
    ChevronLeft,
    ChevronRight,
    List,
    Pencil,
    Plus,
    Trash2,
    Users,
    X,
} from 'lucide-vue-next';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import api from '@/utils/api';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Scheduler', href: '/schedule' },
        ],
    },
});

type EntryType = 'leave' | 'out' | 'shift';
type ApprovalStatus = 'pending' | 'approved' | 'rejected';
const approvalLabels: Record<ApprovalStatus, string> = {
    pending: 'Pending approval',
    approved: 'Approved',
    rejected: 'Rejected',
};
interface Entry {
    id: number;
    user_id: number;
    user_name: string | null;
    type: EntryType;
    start_date: string;
    end_date: string;
    start_time: string | null;
    end_time: string | null;
    note: string | null;
    approval_status: ApprovalStatus;
    approval_version: number;
}
interface DayStatus {
    is_open: boolean;
    note: string | null;
}
interface Person {
    id: number;
    name: string;
}
interface Summary {
    from: string;
    to: string;
    days: Record<string, DayStatus>;
    entries: Entry[];
    roster: Person[];
}

const typeLabels: Record<EntryType, string> = {
    leave: 'Leave',
    out: 'Out',
    shift: 'Working',
};
const typeHints: Record<EntryType, string> = {
    leave: 'Away for the whole day or days',
    out: 'Out for part of a day, or unavailable',
    shift: 'The hours you will work',
};
const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

// ── Dates (all as Y-m-d strings in local time) ───────────────────────────────
const ymd = (d: Date) =>
    `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const parseYmd = (s: string) => new Date(s + 'T00:00:00');
const today = ymd(new Date());
const monthKey = (d: Date) =>
    `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
const fmtLong = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', {
        weekday: 'long',
        month: 'long',
        day: 'numeric',
        year: 'numeric',
    });
// Compact hours for the roster cells: 10a–6p, 1:30p–3p
const fmtTimeTiny = (t: string | null) => {
    if (!t) {
        return '';
    }

    const [h, m] = t.split(':').map(Number);

    return `${h % 12 || 12}${m ? `:${String(m).padStart(2, '0')}` : ''}${h < 12 ? 'a' : 'p'}`;
};
const firstName = (n: string | null) => (n ?? '?').split(' ')[0];
const fmtShort = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
const fmtTime = (t: string | null) => {
    if (!t) {
        return '';
    }

    const [h, m] = t.split(':').map(Number);

    return `${h % 12 || 12}${m ? `:${String(m).padStart(2, '0')}` : ''} ${h < 12 ? 'AM' : 'PM'}`;
};
const entryWhen = (e: Entry) => {
    const days =
        e.start_date === e.end_date
            ? ''
            : `${fmtShort(e.start_date)} – ${fmtShort(e.end_date)} · `;

    return (
        days +
        (e.start_time
            ? `${fmtTime(e.start_time)} – ${fmtTime(e.end_time)}`
            : 'All day')
    );
};

// ── State ─────────────────────────────────────────────────────────────────────
const month = ref(monthKey(new Date()));
const loading = ref(true);
const days = ref<Record<string, DayStatus>>({});
const entries = ref<Entry[]>([]);
const people = ref<Person[]>([]);
const canManageDays = ref(false);
const me = ref<number | null>(null);
const selected = ref<string>(today);
const onlyMine = ref(false);
const summary = ref<Summary | null>(null);
const pendingApprovals = ref<Entry[]>([]);
const reviewingId = ref<number | null>(null);

// Phones read better as a list; the toggle is there on every screen size
const view = ref<'month' | 'agenda'>('month');

// ── Tabs ─────────────────────────────────────────────────────────────────────
// Overview (admins), Calendar, and on narrow screens the selected Day on its own tab,
// so nobody has to scroll past one section to reach the next.
type Tab = 'overview' | 'calendar' | 'day';
const tab = ref<Tab>('calendar');
let tabChosen = false;
const wideQuery =
    typeof window !== 'undefined'
        ? window.matchMedia('(min-width: 981px)')
        : null;
const isWide = ref(wideQuery?.matches ?? true);
wideQuery?.addEventListener('change', (ev) => {
    isWide.value = ev.matches;

    // The day sits beside the calendar on wide screens
    if (ev.matches && tab.value === 'day') {
        tab.value = 'calendar';
    }
});
const setTab = (t: Tab) => {
    tabChosen = true;
    tab.value = t;
    window.scrollTo({ top: 0, behavior: 'smooth' });
};
// Day tab: step to the previous or next day, following into the next month
const stepDay = (delta: number) => {
    const d = parseYmd(selected.value);
    const next = ymd(
        new Date(d.getFullYear(), d.getMonth(), d.getDate() + delta),
    );

    if (next.slice(0, 7) !== month.value) {
        month.value = next.slice(0, 7);
    }

    selected.value = next;
};
// Picking a date: on phones and tablets, open its details tab straight away
const pickDay = (date: string) => {
    selected.value = date;

    if (!isWide.value) {
        setTab('day');
    }
};

const load = async () => {
    loading.value = true;

    try {
        const { data } = await api.get('/api/v1/schedule', {
            params: { month: month.value },
        });
        days.value = Array.isArray(data.days) ? {} : data.days;
        entries.value = data.entries;
        people.value = data.people;
        canManageDays.value = data.can_manage_days;
        me.value = data.me;
        summary.value = data.summary ?? null;
        pendingApprovals.value = data.pending_approvals ?? [];

        // Admins land on the team overview the first time the page loads
        if (!tabChosen && summary.value) {
            tab.value = 'overview';
            tabChosen = true;
        }
    } catch {
        toast.error('Couldn’t load the schedule.');
    } finally {
        loading.value = false;
    }
};

const shiftMonth = (delta: number) => {
    const [y, m] = month.value.split('-').map(Number);
    month.value = monthKey(new Date(y, m - 1 + delta, 1));
};
const goToday = () => {
    month.value = monthKey(new Date());
    selected.value = today;
};
watch(month, load);
onMounted(load);

const monthLabel = computed(() => {
    const [y, m] = month.value.split('-').map(Number);

    return new Date(y, m - 1, 1).toLocaleDateString('en-PH', {
        month: 'long',
        year: 'numeric',
    });
});

const visibleEntries = computed(() =>
    onlyMine.value
        ? entries.value.filter((e) => e.user_id === me.value)
        : entries.value,
);
const entriesOn = (date: string) =>
    visibleEntries.value.filter(
        (e) => e.start_date <= date && e.end_date >= date,
    );

const grid = computed(() => {
    const [y, m] = month.value.split('-').map(Number);
    const first = new Date(y, m - 1, 1);
    const start = new Date(y, m - 1, 1 - first.getDay());
    const last = new Date(y, m, 0);
    const end = new Date(y, m - 1, last.getDate() + (6 - last.getDay()));
    const cells: {
        date: string;
        day: number;
        inMonth: boolean;
        status: DayStatus | null;
        entries: Entry[];
    }[] = [];

    for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
        const key = ymd(d);
        cells.push({
            date: key,
            day: d.getDate(),
            inMonth: d.getMonth() === m - 1,
            status: days.value[key] ?? null,
            entries: entriesOn(key),
        });
    }

    return cells;
});

const selectedStatus = computed(() => days.value[selected.value] ?? null);
const selectedEntries = computed(() => entriesOn(selected.value));
const canEdit = (e: Entry) => canManageDays.value || e.user_id === me.value;
const canRemove = (e: Entry) =>
    canManageDays.value ||
    (e.user_id === me.value && e.approval_status !== 'approved');
const review = async (e: Entry, decision: 'approved' | 'rejected') => {
    if (!canManageDays.value || reviewingId.value !== null) {
        return;
    }

    reviewingId.value = e.id;

    try {
        await api.patch(`/api/v1/schedule/entries/${e.id}/decision`, {
            approval_status: decision,
            approval_version: e.approval_version,
        });
        toast.success(
            decision === 'approved'
                ? 'Schedule approved.'
                : 'Schedule rejected.',
        );
        await load();
    } catch (err: any) {
        toast.error(
            err.response?.data?.message ?? 'Could not review the schedule.',
        );

        if (err.response?.status === 409) {
            await load();
        }
    } finally {
        reviewingId.value = null;
    }
};

const monthCounts = computed(() => {
    const inMonth = grid.value.filter((c) => c.inMonth);

    return {
        closed: inMonth.filter((c) => c.status?.is_open === false).length,
        open: inMonth.filter((c) => c.status?.is_open === true).length,
        leave: entries.value.filter(
            (e) =>
                e.type === 'leave' &&
                e.approval_status === 'approved' &&
                e.start_date.slice(0, 7) <= month.value &&
                e.end_date.slice(0, 7) >= month.value,
        ).length,
    };
});

// ── Operating day (admin) ────────────────────────────────────────────────────
const dayNote = ref('');
const savingDay = ref(false);
watch(
    [selected, selectedStatus],
    () => {
        dayNote.value = selectedStatus.value?.note ?? '';
    },
    { immediate: true },
);

const setDay = async (isOpen: boolean | null) => {
    savingDay.value = true;
    const date = selected.value;

    try {
        if (isOpen === null) {
            await api.delete(`/api/v1/schedule/days/${date}`);
            const next = { ...days.value };
            delete next[date];
            days.value = next;
            toast.success(`${fmtShort(date)} cleared.`);
        } else {
            const { data } = await api.put(`/api/v1/schedule/days/${date}`, {
                is_open: isOpen,
                note: dayNote.value.trim() || null,
            });
            days.value = {
                ...days.value,
                [date]: { is_open: data.is_open, note: data.note },
            };
            toast.success(
                `${fmtShort(date)} marked ${isOpen ? 'open' : 'closed'}.`,
            );
        }
    } catch (err: any) {
        toast.error(err.response?.data?.message ?? 'Couldn’t save the day.');
    } finally {
        savingDay.value = false;
    }
};

// ── Entry form ────────────────────────────────────────────────────────────────
const formOpen = ref(false);
const editingId = ref<number | null>(null);
const saving = ref(false);
const errors = ref<Record<string, string>>({});
const blank = () => ({
    user_id: me.value,
    type: 'leave' as EntryType,
    start_date: selected.value,
    end_date: selected.value,
    all_day: true,
    start_time: '09:00',
    end_time: '17:00',
    note: '',
});
const form = ref(blank());

watch(
    () => form.value.type,
    (t) => {
        if (t === 'shift') {
            form.value.all_day = false;
        }
    },
);
watch(
    () => form.value.start_date,
    (s) => {
        if (form.value.end_date < s) {
            form.value.end_date = s;
        }
    },
);

const openNew = (prefill: Partial<ReturnType<typeof blank>> = {}) => {
    editingId.value = null;
    errors.value = {};
    form.value = { ...blank(), ...prefill };
    formOpen.value = true;
};
const openEdit = (e: Entry) => {
    editingId.value = e.id;
    errors.value = {};
    form.value = {
        user_id: e.user_id,
        type: e.type,
        start_date: e.start_date,
        end_date: e.end_date,
        all_day: !e.start_time,
        start_time: e.start_time ?? '09:00',
        end_time: e.end_time ?? '17:00',
        note: e.note ?? '',
    };
    formOpen.value = true;
};

const save = async () => {
    saving.value = true;
    errors.value = {};
    const f = form.value;
    const payload = {
        user_id: canManageDays.value ? f.user_id : undefined,
        type: f.type,
        start_date: f.start_date,
        end_date: f.end_date,
        start_time: f.all_day ? null : f.start_time,
        end_time: f.all_day ? null : f.end_time,
        note: f.note.trim() || null,
    };

    try {
        if (editingId.value) {
            await api.put(
                `/api/v1/schedule/entries/${editingId.value}`,
                payload,
            );
            toast.success('Changes submitted for admin approval.');
        } else {
            await api.post('/api/v1/schedule/entries', payload);
            toast.success('Submitted for admin approval.');
        }

        formOpen.value = false;
        selected.value = f.start_date;

        if (f.start_date.slice(0, 7) !== month.value) {
            month.value = f.start_date.slice(0, 7);
        } else {
            await load();
        }
    } catch (err: any) {
        const errs = err.response?.data?.errors;

        if (errs) {
            errors.value = Object.fromEntries(
                Object.entries(errs).map(([k, v]) => [k, (v as string[])[0]]),
            );
        } else {
            toast.error(err.response?.data?.message ?? 'Couldn’t save.');
        }
    } finally {
        saving.value = false;
    }
};

// ── Team summary (admins) ────────────────────────────────────────────────────
const weekDates = computed(() => {
    if (!summary.value) {
        return [];
    }

    const start = parseYmd(summary.value.from);

    return Array.from({ length: 7 }, (_, i) =>
        ymd(
            new Date(
                start.getFullYear(),
                start.getMonth(),
                start.getDate() + i,
            ),
        ),
    );
});
const summaryOn = (date: string) =>
    (summary.value?.entries ?? []).filter(
        (e) => e.start_date <= date && e.end_date >= date,
    );
const confirmedOn = (date: string) =>
    summaryOn(date).filter((e) => e.approval_status === 'approved');
const summaryDay = (date: string) => summary.value?.days[date] ?? null;
const todayStatus = computed(() => summaryDay(today));
const workingToday = computed(() =>
    confirmedOn(today).filter((e) => e.type === 'shift'),
);
const awayToday = computed(() =>
    confirmedOn(today).filter((e) => e.type !== 'shift'),
);
const unplotted = computed(() => {
    const busy = new Set(
        (summary.value?.entries ?? [])
            .filter((e) => e.approval_status === 'approved')
            .map((e) => e.user_id),
    );

    return (summary.value?.roster ?? []).filter((p) => !busy.has(p.id));
});
const coverage = computed(() => {
    const max = Math.max(1, summary.value?.roster.length ?? 1);

    return weekDates.value.map((date) => {
        const list = confirmedOn(date);
        const working = list.filter((e) => e.type === 'shift').length;
        const status = summaryDay(date);

        return {
            date,
            status,
            working,
            away: list.length - working,
            fill: Math.min(100, (working / max) * 100),
            // An open (or undecided) day with nobody plotted to work needs attention
            gap: status?.is_open !== false && working === 0,
        };
    });
});
const gapCount = computed(() => coverage.value.filter((c) => c.gap).length);
const rosterRows = computed(() =>
    (summary.value?.roster ?? []).map((person) => ({
        person,
        cells: weekDates.value.map((date) => ({
            date,
            closed: summaryDay(date)?.is_open === false,
            entries: summaryOn(date).filter((e) => e.user_id === person.id),
        })),
    })),
);
const weekdayShort = (d: string) =>
    parseYmd(d).toLocaleDateString('en-PH', { weekday: 'short' });
const cellLabel = (e: Entry) =>
    e.type === 'shift'
        ? `${fmtTimeTiny(e.start_time)}–${fmtTimeTiny(e.end_time)}`
        : e.start_time
          ? `Out ${fmtTimeTiny(e.start_time)}`
          : typeLabels[e.type];

// From the summary: open that day (beside the calendar on wide screens, its own tab otherwise)
const jumpTo = async (date: string) => {
    if (date.slice(0, 7) !== month.value) {
        month.value = date.slice(0, 7);
    }

    selected.value = date;
    await nextTick();
    setTab(isWide.value ? 'calendar' : 'day');
};
// Tapping a roster cell edits what is there, or plots a shift for that person and day
const plotCell = (personId: number, date: string, existing: Entry[]) => {
    if (existing.length) {
        openEdit(existing[0]);

        return;
    }

    openNew({
        user_id: personId,
        type: 'shift',
        all_day: false,
        start_date: date,
        end_date: date,
    });
};

// ── Phone niceties ───────────────────────────────────────────────────────────
// Swipe the calendar sideways to change month
let touchX = 0;
let touchY = 0;
const onTouchStart = (ev: TouchEvent) => {
    touchX = ev.touches[0].clientX;
    touchY = ev.touches[0].clientY;
};
const onTouchEnd = (ev: TouchEvent) => {
    const dx = ev.changedTouches[0].clientX - touchX;
    const dy = ev.changedTouches[0].clientY - touchY;

    if (Math.abs(dx) > 60 && Math.abs(dx) > Math.abs(dy) * 1.5) {
        shiftMonth(dx < 0 ? 1 : -1);
    }
};

// Agenda: the month's days that have something on them, in order
const agenda = computed(() =>
    grid.value.filter((c) => c.inMonth && (c.entries.length || c.status)),
);

const remove = async (e: Entry) => {
    if (
        !confirm(
            `Remove ${typeLabels[e.type].toLowerCase()} for ${e.user_name}?`,
        )
    ) {
        return;
    }

    try {
        await api.delete(`/api/v1/schedule/entries/${e.id}`);
        await load();
        toast.success('Removed from the schedule.');
    } catch (err: any) {
        toast.error(err.response?.data?.message ?? 'Couldn’t remove it.');
    }
};
</script>

<template>
    <Head title="Scheduler" />

    <div class="schedule-page">
        <header class="page-heading">
            <div>
                <p class="eyebrow">
                    <CalendarClock :size="14" aria-hidden="true" /> BYPASS GRILL
                    / SCHEDULER
                </p>
                <h1>Team <em>schedule.</em></h1>
                <p class="intro">
                    Submit your leave, time out and working hours for admin
                    approval.
                    <template v-if="canManageDays"
                        >Mark which days the grill is operating.</template
                    >
                    <template v-else
                        >Admins mark which days the grill is
                        operating.</template
                    >
                </p>
            </div>
            <button type="button" class="primary-action" @click="openNew()">
                <Plus :size="17" aria-hidden="true" />Plot my time
            </button>
        </header>

        <!-- ── Tabs ─────────────────────────────────────────────────── -->
        <nav class="tabs" role="tablist" aria-label="Scheduler sections">
            <button
                v-if="summary"
                type="button"
                role="tab"
                :aria-selected="tab === 'overview'"
                @click="setTab('overview')"
            >
                <Users :size="15" aria-hidden="true" />Overview
                <span
                    v-if="gapCount"
                    class="tab-badge"
                    :title="`${gapCount} days with nobody working`"
                    >{{ gapCount }}</span
                >
            </button>
            <button
                type="button"
                role="tab"
                :aria-selected="tab === 'calendar' || (isWide && tab === 'day')"
                @click="setTab('calendar')"
            >
                <CalendarDays :size="15" aria-hidden="true" />Calendar
            </button>
            <button
                v-if="!isWide"
                type="button"
                role="tab"
                :aria-selected="tab === 'day'"
                @click="setTab('day')"
            >
                <CalendarClock :size="15" aria-hidden="true" />{{
                    selected === today ? 'Today' : fmtShort(selected)
                }}
                <span v-if="selectedEntries.length" class="tab-count">{{
                    selectedEntries.length
                }}</span>
            </button>
        </nav>

        <!-- ── Team summary (admins) ─────────────────────────────────── -->
        <section
            v-if="summary"
            v-show="tab === 'overview'"
            class="team-summary tab-pane"
            aria-labelledby="summary-title"
        >
            <h2 id="summary-title" class="sr-only">Team summary</h2>

            <section
                class="panel approval-panel"
                aria-label="Pending schedule approvals"
            >
                <div class="approval-heading">
                    <div>
                        <p class="eyebrow">ADMIN REVIEW</p>
                        <h3>
                            Pending approvals
                            <span class="approval-count">{{
                                pendingApprovals.length
                            }}</span>
                        </h3>
                    </div>
                    <span class="approval-hint"
                        >Only approved entries count toward staffing.</span
                    >
                </div>
                <div v-if="pendingApprovals.length" class="approval-list">
                    <article
                        v-for="e in pendingApprovals"
                        :key="e.id"
                        class="approval-request"
                    >
                        <div class="entry-main">
                            <strong
                                >{{ e.user_name }}
                                <span class="entry-type">{{
                                    typeLabels[e.type]
                                }}</span></strong
                            >
                            <small
                                >{{ fmtLong(e.start_date)
                                }}<template v-if="e.start_date !== e.end_date">
                                    – {{ fmtLong(e.end_date) }}</template
                                >
                                ·
                                {{
                                    e.start_time
                                        ? fmtTime(e.start_time) +
                                          ' – ' +
                                          fmtTime(e.end_time)
                                        : 'All day'
                                }}</small
                            >
                            <small v-if="e.note" class="entry-note">{{
                                e.note
                            }}</small>
                        </div>
                        <div class="approval-actions">
                            <button
                                type="button"
                                class="ghost-button reject-action"
                                :disabled="reviewingId !== null"
                                @click="review(e, 'rejected')"
                            >
                                Reject
                            </button>
                            <button
                                type="button"
                                class="primary-action approve-action"
                                :disabled="reviewingId !== null"
                                @click="review(e, 'approved')"
                            >
                                {{
                                    reviewingId === e.id
                                        ? 'Reviewing…'
                                        : 'Approve'
                                }}
                            </button>
                        </div>
                    </article>
                </div>
                <p v-else class="empty">No requests awaiting approval.</p>
            </section>

            <div class="glance">
                <article
                    class="glance-card store"
                    :class="
                        todayStatus
                            ? todayStatus.is_open
                                ? 'is-open'
                                : 'is-closed'
                            : ''
                    "
                >
                    <p>Store today</p>
                    <strong>{{
                        todayStatus
                            ? todayStatus.is_open
                                ? 'Operating'
                                : 'Closed'
                            : 'Not set'
                    }}</strong>
                    <span>{{
                        todayStatus?.note ??
                        (todayStatus
                            ? fmtShort(today)
                            : 'Mark it in the calendar')
                    }}</span>
                </article>
                <article class="glance-card">
                    <p>Working today</p>
                    <strong>{{ workingToday.length }}</strong>
                    <ul v-if="workingToday.length" class="people">
                        <li
                            v-for="e in workingToday"
                            :key="e.id"
                            class="is-shift"
                        >
                            <b>{{ firstName(e.user_name) }}</b>
                            {{ fmtTimeTiny(e.start_time) }}–{{
                                fmtTimeTiny(e.end_time)
                            }}
                        </li>
                    </ul>
                    <span v-else class="warn">No approved shifts</span>
                </article>
                <article class="glance-card">
                    <p>Away today</p>
                    <strong>{{ awayToday.length }}</strong>
                    <ul v-if="awayToday.length" class="people">
                        <li
                            v-for="e in awayToday"
                            :key="e.id"
                            :class="`is-${e.type} status-${e.approval_status}`"
                        >
                            <b>{{ firstName(e.user_name) }}</b>
                            {{
                                e.type === 'leave'
                                    ? 'Leave'
                                    : `Out ${e.start_time ? fmtTimeTiny(e.start_time) : ''}`
                            }}
                        </li>
                    </ul>
                    <span v-else>No approved leave or time out</span>
                </article>
                <article class="glance-card">
                    <p>No approved schedule this week</p>
                    <strong>{{ unplotted.length }}</strong>
                    <ul v-if="unplotted.length" class="people">
                        <li v-for="p in unplotted.slice(0, 6)" :key="p.id">
                            <button
                                type="button"
                                class="plot-chip"
                                :aria-label="`Plot a shift for ${p.name}`"
                                @click="
                                    openNew({
                                        user_id: p.id,
                                        type: 'shift',
                                        all_day: false,
                                        start_date: today,
                                        end_date: today,
                                    })
                                "
                            >
                                <Plus :size="11" aria-hidden="true" />{{
                                    firstName(p.name)
                                }}
                            </button>
                        </li>
                        <li v-if="unplotted.length > 6" class="more">
                            +{{ unplotted.length - 6 }}
                        </li>
                    </ul>
                    <span v-else>Everyone has something plotted</span>
                </article>
            </div>

            <div class="panel week-panel">
                <div class="week-head">
                    <div>
                        <p class="eyebrow">NEXT 7 DAYS</p>
                        <h3>Who's on, who's off</h3>
                    </div>
                    <p v-if="gapCount" class="gap-note">
                        <AlertTriangle :size="14" aria-hidden="true" />
                        {{ gapCount }} day{{ gapCount === 1 ? '' : 's' }} with
                        nobody working
                    </p>
                </div>

                <!-- Coverage strip: tap a day to open it in the calendar -->
                <div class="coverage" role="list">
                    <button
                        v-for="c in coverage"
                        :key="c.date"
                        type="button"
                        role="listitem"
                        class="cov-day"
                        :class="{
                            'is-today': c.date === today,
                            'is-closed': c.status?.is_open === false,
                            'has-gap': c.gap,
                            'is-selected': c.date === selected,
                        }"
                        :aria-label="`${fmtLong(c.date)}: ${c.status?.is_open === false ? 'closed' : `${c.working} working, ${c.away} away`}`"
                        @click="jumpTo(c.date)"
                    >
                        <span class="cov-wd">{{
                            c.date === today ? 'Today' : weekdayShort(c.date)
                        }}</span>
                        <span class="cov-num">{{
                            parseYmd(c.date).getDate()
                        }}</span>
                        <template v-if="c.status?.is_open === false">
                            <span class="cov-closed">Closed</span>
                        </template>
                        <template v-else>
                            <span class="cov-bar" aria-hidden="true"
                                ><i :style="{ height: `${c.fill}%` }"
                            /></span>
                            <span class="cov-count">{{ c.working }} on</span>
                            <span v-if="c.away" class="cov-away"
                                >{{ c.away }} off</span
                            >
                        </template>
                    </button>
                </div>

                <!-- Roster: person × day. Tap a cell to plot or edit -->
                <div v-if="rosterRows.length" class="roster-scroll">
                    <table class="roster">
                        <thead>
                            <tr>
                                <th scope="col" class="name-col">Team</th>
                                <th
                                    v-for="d in weekDates"
                                    :key="d"
                                    scope="col"
                                    :class="{ 'is-today': d === today }"
                                >
                                    {{ weekdayShort(d) }}
                                    <span>{{ parseYmd(d).getDate() }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rosterRows" :key="row.person.id">
                                <th scope="row" class="name-col">
                                    {{ row.person.name }}
                                </th>
                                <td
                                    v-for="cell in row.cells"
                                    :key="cell.date"
                                    :class="{ 'is-closed': cell.closed }"
                                >
                                    <button
                                        type="button"
                                        class="slot"
                                        :class="
                                            cell.entries.length
                                                ? `is-${cell.entries[0].type} status-${cell.entries[0].approval_status}`
                                                : 'is-empty'
                                        "
                                        :aria-label="`${row.person.name}, ${fmtLong(cell.date)}: ${cell.entries.length ? cell.entries.map((e) => `${typeLabels[e.type]} ${entryWhen(e)}, ${approvalLabels[e.approval_status]}`).join(', ') : 'nothing plotted, tap to add a shift'}`"
                                        @click="
                                            plotCell(
                                                row.person.id,
                                                cell.date,
                                                cell.entries,
                                            )
                                        "
                                    >
                                        <template v-if="cell.entries.length">
                                            {{ cellLabel(cell.entries[0]) }}
                                            <small
                                                v-if="
                                                    cell.entries[0]
                                                        .approval_status !==
                                                    'approved'
                                                "
                                                >{{
                                                    approvalLabels[
                                                        cell.entries[0]
                                                            .approval_status
                                                    ]
                                                }}</small
                                            >
                                            <small
                                                v-if="cell.entries.length > 1"
                                                >+{{
                                                    cell.entries.length - 1
                                                }}</small
                                            >
                                        </template>
                                        <Plus
                                            v-else
                                            :size="13"
                                            aria-hidden="true"
                                        />
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="empty">
                    No one holds a staff, cashier or kitchen role yet, so
                    there's no roster to show.
                </p>
            </div>
        </section>

        <div v-show="tab !== 'overview'" class="layout tab-pane">
            <!-- ── Calendar ─────────────────────────────────────────── -->
            <section
                v-show="tab === 'calendar' || isWide"
                class="panel calendar"
                aria-labelledby="month-title"
            >
                <div class="toolbar">
                    <div class="month-nav">
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Previous month"
                            @click="shiftMonth(-1)"
                        >
                            <ChevronLeft :size="18" />
                        </button>
                        <h2 id="month-title">{{ monthLabel }}</h2>
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Next month"
                            @click="shiftMonth(1)"
                        >
                            <ChevronRight :size="18" />
                        </button>
                        <button
                            type="button"
                            class="ghost-button"
                            @click="goToday"
                        >
                            Today
                        </button>
                    </div>
                    <div class="toolbar-right">
                        <div class="view-toggle" role="group" aria-label="View">
                            <button
                                type="button"
                                :aria-pressed="view === 'month'"
                                @click="view = 'month'"
                            >
                                <CalendarDays
                                    :size="14"
                                    aria-hidden="true"
                                />Month
                            </button>
                            <button
                                type="button"
                                :aria-pressed="view === 'agenda'"
                                @click="view = 'agenda'"
                            >
                                <List :size="14" aria-hidden="true" />Agenda
                            </button>
                        </div>
                        <label class="mine-toggle">
                            <input v-model="onlyMine" type="checkbox" />
                            Only mine
                        </label>
                    </div>
                </div>

                <ul class="legend" aria-label="Legend">
                    <li><i class="chip-dot is-leave" />Leave</li>
                    <li><i class="chip-dot is-out" />Out</li>
                    <li><i class="chip-dot is-shift" />Working</li>
                    <li>
                        <i class="chip-dot status-pending" />Pending approval
                    </li>
                    <li><i class="chip-dot status-rejected" />Rejected</li>
                    <li><i class="day-flag is-closed" />Closed</li>
                    <li><i class="day-flag is-open" />Operating</li>
                </ul>

                <Transition name="swap" mode="out-in">
                    <div
                        v-if="view === 'month'"
                        :key="`m-${month}`"
                        class="grid"
                        :class="{ 'is-loading': loading }"
                        @touchstart.passive="onTouchStart"
                        @touchend.passive="onTouchEnd"
                    >
                        <div
                            v-for="w in weekdays"
                            :key="w"
                            class="weekday"
                            aria-hidden="true"
                        >
                            {{ w }}
                        </div>
                        <button
                            v-for="cell in grid"
                            :key="cell.date"
                            type="button"
                            class="cell"
                            :class="{
                                'is-out-month': !cell.inMonth,
                                'is-today': cell.date === today,
                                'is-selected': cell.date === selected,
                                'is-closed': cell.status?.is_open === false,
                                'is-open': cell.status?.is_open === true,
                            }"
                            :aria-pressed="cell.date === selected"
                            :aria-label="`${fmtLong(cell.date)}${cell.status ? (cell.status.is_open ? ', operating' : ', closed') : ''}, ${cell.entries.length} schedule entries, ${cell.entries.filter((e) => e.approval_status === 'pending').length} pending`"
                            @click="pickDay(cell.date)"
                        >
                            <span class="cell-top">
                                <span class="cell-day">{{ cell.day }}</span>
                                <span
                                    v-if="cell.status"
                                    class="cell-flag"
                                    :class="
                                        cell.status.is_open
                                            ? 'is-open'
                                            : 'is-closed'
                                    "
                                    >{{
                                        cell.status.is_open ? 'Open' : 'Closed'
                                    }}</span
                                >
                            </span>
                            <span class="cell-entries">
                                <span
                                    v-for="e in cell.entries.slice(0, 3)"
                                    :key="e.id"
                                    class="entry-chip"
                                    :class="`is-${e.type} status-${e.approval_status}`"
                                    :title="approvalLabels[e.approval_status]"
                                    >{{ e.user_name?.split(' ')[0]
                                    }}<template
                                        v-if="e.approval_status !== 'approved'"
                                    >
                                        ·
                                        {{
                                            e.approval_status === 'pending'
                                                ? 'Pending'
                                                : 'Rejected'
                                        }}</template
                                    ></span
                                >
                                <span
                                    v-if="cell.entries.length > 3"
                                    class="entry-more"
                                    >+{{ cell.entries.length - 3 }}</span
                                >
                            </span>
                            <span class="cell-dots" aria-hidden="true">
                                <i
                                    v-for="e in cell.entries.slice(0, 4)"
                                    :key="e.id"
                                    class="chip-dot"
                                    :class="`is-${e.type} status-${e.approval_status}`"
                                />
                            </span>
                        </button>
                    </div>

                    <ol
                        v-else
                        :key="`a-${month}`"
                        class="agenda"
                        :class="{ 'is-loading': loading }"
                        @touchstart.passive="onTouchStart"
                        @touchend.passive="onTouchEnd"
                    >
                        <li v-for="c in agenda" :key="c.date">
                            <button
                                type="button"
                                class="agenda-day"
                                :class="{
                                    'is-today': c.date === today,
                                    'is-selected': c.date === selected,
                                    'is-closed': c.status?.is_open === false,
                                }"
                                @click="pickDay(c.date)"
                            >
                                <span class="agenda-date">
                                    <small>{{ weekdayShort(c.date) }}</small>
                                    <strong>{{ c.day }}</strong>
                                </span>
                                <span class="agenda-body">
                                    <span
                                        v-if="c.status"
                                        class="cell-flag"
                                        :class="
                                            c.status.is_open
                                                ? 'is-open'
                                                : 'is-closed'
                                        "
                                        >{{
                                            c.status.is_open
                                                ? 'Operating'
                                                : 'Closed'
                                        }}{{
                                            c.status.note
                                                ? ` · ${c.status.note}`
                                                : ''
                                        }}</span
                                    >
                                    <span
                                        v-for="e in c.entries"
                                        :key="e.id"
                                        class="agenda-entry"
                                    >
                                        <i
                                            class="chip-dot"
                                            :class="`is-${e.type} status-${e.approval_status}`"
                                            aria-hidden="true"
                                        />
                                        <b>{{ e.user_name }}</b>
                                        {{ typeLabels[e.type] }} ·
                                        <span
                                            class="approval-badge"
                                            :class="`status-${e.approval_status}`"
                                            >{{
                                                approvalLabels[
                                                    e.approval_status
                                                ]
                                            }}</span
                                        >
                                        ·
                                        {{
                                            e.start_time
                                                ? `${fmtTime(e.start_time)} – ${fmtTime(e.end_time)}`
                                                : 'All day'
                                        }}
                                    </span>
                                </span>
                            </button>
                        </li>
                        <li v-if="!agenda.length" class="empty">
                            Nothing plotted this month yet.
                        </li>
                    </ol>
                </Transition>
                <p class="swipe-hint" aria-hidden="true">
                    Swipe to change month
                </p>

                <p class="month-summary">
                    {{ monthCounts.closed }} closed day{{
                        monthCounts.closed === 1 ? '' : 's'
                    }}
                    · {{ monthCounts.open }} marked operating ·
                    {{ monthCounts.leave }} approved leave
                    {{ monthCounts.leave === 1 ? 'entry' : 'entries' }} this
                    month
                </p>
            </section>

            <!-- ── Selected day ─────────────────────────────────────── -->
            <aside
                v-show="tab === 'day' || isWide"
                class="panel day-panel"
                aria-labelledby="day-title"
            >
                <div class="day-nav">
                    <button
                        type="button"
                        class="ghost-button"
                        @click="setTab('calendar')"
                    >
                        <ChevronLeft :size="14" aria-hidden="true" />Calendar
                    </button>
                    <div class="day-steps">
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Previous day"
                            @click="stepDay(-1)"
                        >
                            <ChevronLeft :size="16" />
                        </button>
                        <button
                            type="button"
                            class="icon-button"
                            aria-label="Next day"
                            @click="stepDay(1)"
                        >
                            <ChevronRight :size="16" />
                        </button>
                    </div>
                </div>
                <p class="eyebrow">SELECTED DAY</p>
                <h2 id="day-title">{{ fmtLong(selected) }}</h2>

                <div
                    class="day-status"
                    :class="
                        selectedStatus
                            ? selectedStatus.is_open
                                ? 'is-open'
                                : 'is-closed'
                            : ''
                    "
                >
                    <strong>{{
                        selectedStatus
                            ? selectedStatus.is_open
                                ? 'Operating'
                                : 'Closed — no operation'
                            : 'Not set'
                    }}</strong>
                    <span v-if="selectedStatus?.note">{{
                        selectedStatus.note
                    }}</span>
                    <span v-else-if="!selectedStatus"
                        >No decision yet for this day.</span
                    >
                </div>

                <div v-if="canManageDays" class="day-admin">
                    <p class="field-label">Is the grill operating this day?</p>
                    <div
                        class="segmented"
                        role="group"
                        aria-label="Operating status"
                    >
                        <button
                            type="button"
                            :aria-pressed="selectedStatus?.is_open === true"
                            :disabled="savingDay"
                            @click="setDay(true)"
                        >
                            Operating
                        </button>
                        <button
                            type="button"
                            :aria-pressed="selectedStatus?.is_open === false"
                            :disabled="savingDay"
                            @click="setDay(false)"
                        >
                            Closed
                        </button>
                        <button
                            type="button"
                            :aria-pressed="!selectedStatus"
                            :disabled="savingDay || !selectedStatus"
                            @click="setDay(null)"
                        >
                            Not set
                        </button>
                    </div>
                    <label class="field">
                        <span
                            >Note
                            <small
                                >(optional, saved with the status)</small
                            ></span
                        >
                        <input
                            v-model="dayNote"
                            type="text"
                            maxlength="160"
                            placeholder="e.g. Christmas Day, private event"
                            @keydown.enter.prevent="
                                selectedStatus && setDay(selectedStatus.is_open)
                            "
                        />
                    </label>
                </div>

                <div class="day-entries">
                    <div class="day-entries-head">
                        <h3>Schedule requests</h3>
                        <button
                            type="button"
                            class="ghost-button"
                            @click="openNew()"
                        >
                            <Plus :size="14" aria-hidden="true" />Add
                        </button>
                    </div>
                    <ul v-if="selectedEntries.length" class="entry-list">
                        <li v-for="e in selectedEntries" :key="e.id">
                            <i
                                class="chip-dot"
                                :class="`is-${e.type} status-${e.approval_status}`"
                                aria-hidden="true"
                            />
                            <div class="entry-main">
                                <strong
                                    >{{ e.user_name }}
                                    <span class="entry-type">{{
                                        typeLabels[e.type]
                                    }}</span></strong
                                >
                                <span
                                    class="approval-badge"
                                    :class="`status-${e.approval_status}`"
                                    >{{
                                        approvalLabels[e.approval_status]
                                    }}</span
                                >
                                <small>{{ entryWhen(e) }}</small>
                                <div
                                    v-if="
                                        canManageDays &&
                                        e.approval_status === 'pending'
                                    "
                                    class="approval-actions day-review"
                                >
                                    <button
                                        type="button"
                                        class="ghost-button reject-action"
                                        :disabled="reviewingId !== null"
                                        @click="review(e, 'rejected')"
                                    >
                                        Reject
                                    </button>
                                    <button
                                        type="button"
                                        class="primary-action approve-action"
                                        :disabled="reviewingId !== null"
                                        @click="review(e, 'approved')"
                                    >
                                        Approve
                                    </button>
                                </div>
                                <small v-if="e.note" class="entry-note">{{
                                    e.note
                                }}</small>
                            </div>
                            <div v-if="canEdit(e)" class="entry-tools">
                                <button
                                    type="button"
                                    class="icon-button"
                                    :aria-label="`Edit ${e.user_name}'s ${typeLabels[e.type].toLowerCase()}`"
                                    @click="openEdit(e)"
                                >
                                    <Pencil :size="14" />
                                </button>
                                <button
                                    type="button"
                                    v-if="canRemove(e)"
                                    class="icon-button danger"
                                    :aria-label="`Remove ${e.user_name}'s ${typeLabels[e.type].toLowerCase()}`"
                                    @click="remove(e)"
                                >
                                    <Trash2 :size="14" />
                                </button>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="empty">
                        Nobody has plotted anything for this day.
                    </p>
                </div>
            </aside>
        </div>

        <!-- Thumb-reach add button on phones -->
        <button
            type="button"
            class="fab"
            aria-label="Plot time"
            @click="openNew()"
        >
            <Plus :size="24" aria-hidden="true" />
        </button>

        <!-- ── Entry form ───────────────────────────────────────────── -->
        <Teleport to="body">
            <Transition name="sheet">
                <div
                    v-if="formOpen"
                    class="schedule-backdrop"
                    @click.self="formOpen = false"
                >
                    <form
                        class="schedule-dialog"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="form-title"
                        @submit.prevent="save"
                        @keydown.esc="formOpen = false"
                    >
                        <div class="dialog-head">
                            <h2 id="form-title">
                                {{ editingId ? 'Edit schedule' : 'Plot time' }}
                            </h2>
                            <button
                                type="button"
                                class="icon-button"
                                aria-label="Close"
                                @click="formOpen = false"
                            >
                                <X :size="18" />
                            </button>
                        </div>

                        <label v-if="canManageDays" class="field">
                            <span>Person</span>
                            <select v-model.number="form.user_id">
                                <option
                                    v-for="p in people"
                                    :key="p.id"
                                    :value="p.id"
                                >
                                    {{ p.name
                                    }}{{ p.id === me ? ' (you)' : '' }}
                                </option>
                            </select>
                        </label>

                        <fieldset class="type-grid">
                            <legend class="field-label">What is it?</legend>
                            <label
                                v-for="t in [
                                    'leave',
                                    'out',
                                    'shift',
                                ] as EntryType[]"
                                :key="t"
                                class="type-option"
                                :class="[
                                    `is-${t}`,
                                    { 'is-on': form.type === t },
                                ]"
                            >
                                <input
                                    v-model="form.type"
                                    type="radio"
                                    :value="t"
                                    class="sr-only"
                                />
                                <strong>{{ typeLabels[t] }}</strong>
                                <small>{{ typeHints[t] }}</small>
                            </label>
                        </fieldset>

                        <div class="field-row">
                            <label class="field">
                                <span>From</span>
                                <input
                                    v-model="form.start_date"
                                    type="date"
                                    required
                                />
                            </label>
                            <label class="field">
                                <span>To</span>
                                <input
                                    v-model="form.end_date"
                                    type="date"
                                    :min="form.start_date"
                                    required
                                />
                                <em v-if="errors.end_date" class="error">{{
                                    errors.end_date
                                }}</em>
                            </label>
                        </div>

                        <label v-if="form.type !== 'shift'" class="check">
                            <input v-model="form.all_day" type="checkbox" />
                            All day
                        </label>
                        <div v-if="!form.all_day" class="field-row">
                            <label class="field">
                                <span>{{
                                    form.type === 'shift'
                                        ? 'Starts'
                                        : 'Out from'
                                }}</span>
                                <input
                                    v-model="form.start_time"
                                    type="time"
                                    required
                                />
                                <em v-if="errors.start_time" class="error">{{
                                    errors.start_time
                                }}</em>
                            </label>
                            <label class="field">
                                <span>{{
                                    form.type === 'shift' ? 'Ends' : 'Back at'
                                }}</span>
                                <input
                                    v-model="form.end_time"
                                    type="time"
                                    required
                                />
                                <em v-if="errors.end_time" class="error">{{
                                    errors.end_time
                                }}</em>
                            </label>
                        </div>

                        <label class="field">
                            <span>Note <small>(optional)</small></span>
                            <input
                                v-model="form.note"
                                type="text"
                                maxlength="255"
                                placeholder="e.g. Family event, doctor's appointment"
                            />
                        </label>

                        <p class="approval-hint">
                            New requests and edits stay pending until an admin
                            approves them.
                        </p>
                        <div class="dialog-actions">
                            <button
                                type="button"
                                class="ghost-button"
                                @click="formOpen = false"
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                class="primary-action"
                                :disabled="saving"
                            >
                                {{
                                    saving
                                        ? 'Saving…'
                                        : editingId
                                          ? 'Resubmit for approval'
                                          : 'Submit for approval'
                                }}
                            </button>
                        </div>
                    </form>
                </div>
            </Transition>
        </Teleport>
    </div>
</template>

<style scoped>
.approval-panel {
    display: grid;
    gap: 12px;
}
.approval-heading {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}
.approval-heading h3 {
    font-size: 18px;
    font-weight: 800;
}
.approval-count {
    display: inline-block;
    background: #fbf1d8;
    color: #6e5210;
    padding: 2px 8px;
    border-radius: 99px;
    font-size: 12px;
}
.approval-hint {
    font-size: 12px;
    color: #68665f;
}
.approval-list {
    display: grid;
    gap: 8px;
}
.approval-request {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    border: 1px solid #ece5da;
    border-radius: 8px;
    padding: 12px;
    background: #fff;
}
.approval-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}
.approval-actions button {
    min-height: 40px;
}
.approve-action {
    background: #376229;
}
.reject-action {
    color: #a03015;
}
.approval-badge {
    display: inline-block;
    align-self: flex-start;
    width: fit-content;
    border-radius: 99px;
    padding: 3px 7px;
    font-size: 10px;
    font-weight: 800;
    background: #e7f1e2;
    color: #2b4e1f;
}
.status-pending {
    background: #fbf1d8 !important;
    color: #6e5210 !important;
    border: 1px dashed #af8830 !important;
}
.status-rejected {
    background: #f1eae5 !important;
    color: #765348 !important;
    border: 1px solid #d6c8bf !important;
}
.chip-dot.status-pending {
    background: #d6a531 !important;
}
.chip-dot.status-rejected {
    background: #c1b4ac !important;
}
.day-review {
    margin-top: 5px;
}
@media (max-width: 640px) {
    .approval-request {
        align-items: stretch;
        flex-direction: column;
    }
    .approval-actions button {
        flex: 1;
        justify-content: center;
        min-height: 44px;
    }
}

.schedule-page {
    background: #f6f2e9;
    color: #24231e;
    min-height: 100%;
    padding: 34px clamp(16px, 3vw, 44px);
    font-family: Arial, Helvetica, sans-serif;
    color-scheme: light;
}
button {
    font: inherit;
    color: inherit;
    cursor: pointer;
}
button:disabled {
    cursor: not-allowed;
    opacity: 0.55;
}
:focus-visible {
    outline: 2px solid #c3441c;
    outline-offset: 2px;
}
.sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
}
.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    margin-bottom: 22px;
}
.eyebrow {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.6px;
    color: #ad3b19;
    text-transform: uppercase;
}
.page-heading h1 {
    font-size: clamp(32px, 3.5vw, 48px);
    font-weight: 850;
    letter-spacing: -1.8px;
    line-height: 1.1;
    margin: 12px 0;
}
.page-heading h1 em {
    font-family: Georgia, serif;
    font-weight: 400;
    color: #ad3b19;
}
.intro {
    font-size: 13px;
    line-height: 1.6;
    color: #68665f;
}
.primary-action {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    padding: 12px 16px;
    border: 0;
    border-radius: 4px;
    background: #c3441c;
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    white-space: nowrap;
}
.primary-action:hover:not(:disabled) {
    background: #a73513;
}
.ghost-button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 34px;
    padding: 7px 11px;
    border: 1px solid #24231e;
    border-radius: 4px;
    background: #24231e;
    color: #f6f2e9;
    font-size: 11px;
    font-weight: 700;
    box-shadow: 0 4px 10px -6px rgba(36, 35, 30, 0.6);
    transition:
        background 0.15s,
        transform 0.1s;
}
.ghost-button:hover {
    background: #3a3832;
}
.ghost-button:active,
.icon-button:active {
    transform: scale(0.95);
}
/* Cancel beside the orange save stays quiet */
.dialog-actions .ghost-button {
    background: transparent;
    color: #24231e;
    border-color: #d4cdbf;
    box-shadow: none;
}
.dialog-actions .ghost-button:hover {
    background: #f3ede3;
}
.icon-button {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border: 1px solid #24231e;
    border-radius: 4px;
    background: #24231e;
    color: #f6f2e9;
    box-shadow: 0 4px 10px -6px rgba(36, 35, 30, 0.6);
    transition:
        background 0.15s,
        transform 0.1s;
}
.icon-button:hover {
    background: #3a3832;
}
.icon-button.danger {
    border-color: #c3441c;
    background: #c3441c;
    color: #fff;
    box-shadow: 0 4px 10px -6px rgba(195, 68, 28, 0.7);
}
.icon-button.danger:hover {
    background: #a73513;
}

.layout {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 340px;
    gap: 20px;
    align-items: start;
}
.panel {
    background: #fffcf6;
    border: 1px solid #ded7cb;
    border-radius: 6px;
    padding: 20px;
    min-width: 0;
}
.toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.month-nav {
    display: flex;
    align-items: center;
    gap: 8px;
}
.month-nav h2 {
    min-width: 150px;
    text-align: center;
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.4px;
}
.mine-toggle,
.check {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
input[type='checkbox'] {
    width: 16px;
    height: 16px;
    accent-color: #c3441c;
}
.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 14px;
    list-style: none;
    margin: 14px 0 12px;
    padding: 0;
    font-size: 11px;
    color: #68665f;
}
.legend li {
    display: flex;
    align-items: center;
    gap: 6px;
}
.chip-dot {
    display: inline-block;
    width: 9px;
    height: 9px;
    border-radius: 50%;
    flex-shrink: 0;
}
.is-leave.chip-dot,
.chip-dot.is-leave {
    background: #c3441c;
}
.chip-dot.is-out {
    background: #d6a531;
}
.chip-dot.is-shift {
    background: #376229;
}
.day-flag {
    display: inline-block;
    width: 14px;
    height: 9px;
    border-radius: 2px;
}
.day-flag.is-closed {
    background: #24231e;
}
.day-flag.is-open {
    background: #cfe3c6;
    border: 1px solid #8db07c;
}

.grid {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 4px;
    transition: opacity 0.2s;
}
.grid.is-loading {
    opacity: 0.5;
}
.weekday {
    padding: 4px 0;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1px;
    text-transform: uppercase;
    text-align: center;
    color: #777268;
}
.cell {
    display: flex;
    flex-direction: column;
    gap: 5px;
    min-height: 92px;
    padding: 7px;
    border: 1px solid #ece5da;
    border-radius: 5px;
    background: #fff;
    text-align: left;
    min-width: 0;
}
.cell:hover {
    border-color: #d4cdbf;
}
.cell.is-out-month {
    background: #f9f5ee;
    color: #a8a192;
}
.cell.is-open {
    background: #f1f7ed;
}
.cell.is-closed {
    background: repeating-linear-gradient(
        -45deg,
        #efe9df 0 6px,
        #e7e0d4 6px 12px
    );
}
.cell.is-selected {
    border-color: #c3441c;
    box-shadow: 0 0 0 2px #c3441c33;
}
.cell-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 4px;
}
.cell-day {
    font-size: 13px;
    font-weight: 800;
}
.cell.is-today .cell-day {
    display: grid;
    place-items: center;
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: #c3441c;
    color: #fff;
}
.cell-flag {
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    border-radius: 3px;
    padding: 2px 5px;
}
.cell-flag.is-closed {
    background: #24231e;
    color: #f6f2e9;
}
.cell-flag.is-open {
    background: #cfe3c6;
    color: #2b4e1f;
}
.cell-entries {
    display: flex;
    flex-direction: column;
    gap: 3px;
    min-width: 0;
}
.entry-chip {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    border-radius: 3px;
    padding: 2px 5px;
    font-size: 10px;
    font-weight: 700;
    border-left: 3px solid;
}
.entry-chip.is-leave {
    background: #fbe9e4;
    border-color: #c3441c;
    color: #8f2c10;
}
.entry-chip.is-out {
    background: #fbf1d8;
    border-color: #d6a531;
    color: #6e5210;
}
.entry-chip.is-shift {
    background: #e7f1e2;
    border-color: #376229;
    color: #2b4e1f;
}
.entry-more {
    font-size: 10px;
    font-weight: 700;
    color: #777268;
}
.cell-dots {
    display: none;
}
.month-summary {
    margin-top: 12px;
    font-size: 11px;
    color: #777268;
}

/* Day panel */
.day-panel h2 {
    margin: 8px 0 14px;
    font-size: 17px;
    font-weight: 800;
    line-height: 1.3;
}
.day-status {
    display: flex;
    flex-direction: column;
    gap: 3px;
    padding: 12px 14px;
    border-radius: 5px;
    background: #f3ede3;
    font-size: 12px;
    color: #68665f;
}
.day-status strong {
    font-size: 14px;
    color: #24231e;
}
.day-status.is-open {
    background: #e7f1e2;
}
.day-status.is-open strong {
    color: #2b4e1f;
}
.day-status.is-closed {
    background: #24231e;
    color: #c3bfb3;
}
.day-status.is-closed strong {
    color: #f6f2e9;
}
.day-admin {
    margin-top: 16px;
    display: grid;
    gap: 10px;
}
.field-label {
    font-size: 11px;
    font-weight: 700;
    color: #68665f;
    padding: 0;
}
.segmented {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 4px;
    padding: 4px;
    border-radius: 7px;
    background: #24231e;
}
.segmented button {
    min-height: 40px;
    border: 0;
    border-radius: 4px;
    background: transparent;
    color: #d8d0c2;
    font-size: 12px;
    font-weight: 800;
    transition:
        background 0.15s,
        color 0.15s;
}
.segmented button:hover:not(:disabled) {
    background: #3a3832;
    color: #fff;
}
.segmented button[aria-pressed='true'] {
    background: #c3441c;
    color: #fff;
    opacity: 1;
    box-shadow: 0 4px 10px -4px rgba(195, 68, 28, 0.8);
}
/* Operating = green, Closed = orange, Not set = cream */
.segmented button:nth-child(1)[aria-pressed='true'] {
    background: #376229;
    box-shadow: 0 4px 10px -4px rgba(55, 98, 41, 0.8);
}
.segmented button:nth-child(3)[aria-pressed='true'] {
    background: #f6f2e9;
    color: #24231e;
    box-shadow: none;
}
.field {
    display: grid;
    gap: 6px;
    font-size: 11px;
    font-weight: 700;
    color: #68665f;
    min-width: 0;
}
.field small {
    font-weight: 400;
}
.field input,
.field select {
    height: 40px;
    width: 100%;
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    padding: 0 10px;
    background: #fff;
    font-size: 13px;
    color: #24231e;
}
.field input:focus,
.field select:focus {
    outline: 2px solid #c3441c;
    outline-offset: 0;
}
.error {
    font-style: normal;
    font-weight: 700;
    color: #a03015;
}
.day-entries {
    margin-top: 20px;
    border-top: 1px solid #ece5da;
    padding-top: 14px;
}
.day-entries-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 10px;
}
.day-entries-head h3 {
    font-size: 13px;
    font-weight: 800;
}
.entry-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 10px;
}
.entry-list li {
    display: grid;
    grid-template-columns: 9px minmax(0, 1fr) auto;
    gap: 10px;
    align-items: start;
}
.entry-list .chip-dot {
    margin-top: 5px;
}
.entry-main {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}
.entry-main strong {
    font-size: 13px;
}
.entry-type {
    margin-left: 4px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    color: #777268;
}
.entry-main small {
    font-size: 11px;
    color: #68665f;
}
.entry-note {
    font-style: italic;
}
.entry-tools {
    display: flex;
    gap: 6px;
}
.empty {
    font-size: 12px;
    color: #777268;
}

/* Dialog */
.schedule-backdrop {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: grid;
    place-items: center;
    padding: 16px;
    background: #24231e99;
}
.schedule-dialog {
    width: min(520px, 100%);
    max-height: calc(100vh - 32px);
    overflow: auto;
    display: grid;
    gap: 14px;
    padding: 22px;
    border-radius: 8px;
    background: #fffcf6;
    color: #24231e;
    font-family: Arial, Helvetica, sans-serif;
    box-shadow: 0 24px 60px #0006;
}
.dialog-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
}
.dialog-head h2 {
    font-size: 19px;
    font-weight: 800;
}
.type-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    border: 0;
    padding: 0;
    margin: 0;
}
.type-grid legend {
    margin-bottom: 6px;
}
.type-option {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 10px;
    border: 1px solid #d4cdbf;
    border-top-width: 4px;
    border-radius: 5px;
    background: #fff;
    cursor: pointer;
}
.type-option.is-leave {
    border-top-color: #c3441c;
}
.type-option.is-out {
    border-top-color: #d6a531;
}
.type-option.is-shift {
    border-top-color: #376229;
}
.type-option.is-on {
    background: #24231e;
    color: #f6f2e9;
    border-color: #24231e;
}
.type-option:focus-within {
    outline: 2px solid #c3441c;
    outline-offset: 2px;
}
.type-option strong {
    font-size: 13px;
}
.type-option small {
    font-size: 10px;
    line-height: 1.35;
    opacity: 0.8;
}
.field-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.dialog-actions {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 4px;
}

/* ── Tabs ── */
.tabs {
    position: sticky;
    top: 0;
    z-index: 20;
    display: flex;
    gap: 4px;
    width: fit-content;
    max-width: 100%;
    margin-bottom: 18px;
    padding: 4px;
    border-radius: 99px;
    background: #ebe4d8;
    box-shadow: 0 6px 16px -10px #24231e55;
}
.tabs button {
    position: relative;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 40px;
    padding: 0 18px;
    border: 0;
    border-radius: 99px;
    background: transparent;
    font-size: 13px;
    font-weight: 800;
    color: #68665f;
    white-space: nowrap;
    transition:
        background 0.15s,
        color 0.15s;
}
.tabs button[aria-selected='true'] {
    background: #24231e;
    color: #f6f2e9;
}
.tab-badge,
.tab-count {
    display: grid;
    place-items: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 99px;
    font-size: 10px;
    font-weight: 850;
}
.tab-badge {
    background: #c3441c;
    color: #fff;
}
.tab-count {
    background: #d4cdbf;
    color: #24231e;
}
.tabs button[aria-selected='true'] .tab-count {
    background: #4a4840;
    color: #f6f2e9;
}
.tab-pane {
    animation: pane-in 0.22s ease both;
}
@keyframes pane-in {
    from {
        opacity: 0;
        transform: translateY(6px);
    }
}
.team-summary.tab-pane {
    margin-bottom: 0;
}
.day-nav {
    display: none;
}

/* ── Team summary ── */
.team-summary {
    display: grid;
    gap: 14px;
    margin-bottom: 22px;
}
.glance {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
}
.glance-card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    min-width: 0;
    padding: 16px;
    border: 1px solid #ded7cb;
    border-radius: 8px;
    background: #fffcf6;
    animation: rise 0.35s ease both;
}
.glance-card:nth-child(2) {
    animation-delay: 0.05s;
}
.glance-card:nth-child(3) {
    animation-delay: 0.1s;
}
.glance-card:nth-child(4) {
    animation-delay: 0.15s;
}
@keyframes rise {
    from {
        opacity: 0;
        transform: translateY(6px);
    }
}
.glance-card p {
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    color: #68665f;
}
.glance-card > strong {
    font-size: 30px;
    font-weight: 850;
    letter-spacing: -1px;
    line-height: 1.1;
}
.glance-card > span {
    font-size: 11px;
    color: #777268;
}
.glance-card .warn {
    color: #a03015;
    font-weight: 700;
}
.glance-card.store.is-open {
    background: #e7f1e2;
    border-color: #b9d3ad;
}
.glance-card.store.is-open > strong {
    color: #2b4e1f;
}
.glance-card.store.is-closed {
    background: #24231e;
    border-color: #24231e;
    color: #f6f2e9;
}
.glance-card.store.is-closed p,
.glance-card.store.is-closed > span {
    color: #c3bfb3;
}
.people {
    display: flex;
    flex-wrap: wrap;
    gap: 5px;
    list-style: none;
    margin: 2px 0 0;
    padding: 0;
}
.people li {
    padding: 3px 7px;
    border-radius: 99px;
    background: #f3ede3;
    font-size: 11px;
    color: #4d4b44;
    white-space: nowrap;
}
.people li.is-shift {
    background: #e7f1e2;
    color: #2b4e1f;
}
.people li.is-leave {
    background: #fbe9e4;
    color: #8f2c10;
}
.people li.is-out {
    background: #fbf1d8;
    color: #6e5210;
}
.people li.more {
    background: none;
    color: #777268;
}
.people li:has(.plot-chip) {
    padding: 0;
    background: none;
}
.plot-chip {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 3px 8px;
    border: 1px dashed #c9bfae;
    border-radius: 99px;
    background: #fff;
    font-size: 11px;
    font-weight: 700;
}
.plot-chip:hover {
    border-color: #c3441c;
    color: #ad3b19;
}

.week-panel {
    display: grid;
    gap: 14px;
}
.week-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 12px;
    flex-wrap: wrap;
}
.week-head h3 {
    margin-top: 6px;
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.4px;
}
.gap-note {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-radius: 99px;
    background: #fbe9e4;
    color: #8f2c10;
    font-size: 11px;
    font-weight: 800;
}

.coverage {
    display: grid;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 8px;
}
.cov-day {
    display: grid;
    justify-items: center;
    align-content: start;
    gap: 4px;
    min-width: 0;
    padding: 10px 4px;
    border: 1px solid #ece5da;
    border-radius: 8px;
    background: #fff;
    transition:
        transform 0.15s,
        border-color 0.15s;
}
.cov-day:hover {
    border-color: #d4cdbf;
    transform: translateY(-2px);
}
.cov-day:active {
    transform: scale(0.97);
}
.cov-day.is-selected {
    border-color: #c3441c;
    box-shadow: 0 0 0 2px #c3441c33;
}
.cov-day.is-today .cov-num {
    background: #c3441c;
    color: #fff;
}
.cov-day.is-closed {
    background: repeating-linear-gradient(
        -45deg,
        #efe9df 0 6px,
        #e7e0d4 6px 12px
    );
}
.cov-day.has-gap {
    border-color: #e7b3a3;
    background: #fdf3ef;
}
.cov-wd {
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    color: #777268;
}
.cov-num {
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    font-size: 15px;
    font-weight: 850;
}
.cov-bar {
    display: flex;
    align-items: flex-end;
    width: 10px;
    height: 34px;
    border-radius: 99px;
    background: #ece5da;
    overflow: hidden;
}
.cov-bar i {
    display: block;
    width: 100%;
    background: #376229;
    border-radius: inherit;
    animation: fill-up 0.6s 0.2s ease-out both;
    transform-origin: bottom;
}
@keyframes fill-up {
    from {
        transform: scaleY(0);
    }
}
.cov-day.has-gap .cov-count {
    color: #a03015;
}
.cov-count {
    font-size: 11px;
    font-weight: 800;
    color: #2b4e1f;
}
.cov-away {
    font-size: 10px;
    color: #8f2c10;
}
.cov-closed {
    margin-top: 8px;
    padding: 2px 6px;
    border-radius: 3px;
    background: #24231e;
    color: #f6f2e9;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.5px;
    text-transform: uppercase;
}

.roster-scroll {
    overflow-x: auto;
    border: 1px solid #ece5da;
    border-radius: 8px;
    -webkit-overflow-scrolling: touch;
}
.roster {
    width: 100%;
    border-collapse: separate;
    border-spacing: 0;
    font-size: 12px;
}
.roster th,
.roster td {
    padding: 5px;
    border-bottom: 1px solid #f0ebe1;
    text-align: center;
}
.roster tr:last-child th,
.roster tr:last-child td {
    border-bottom: 0;
}
.roster thead th {
    padding: 9px 5px;
    background: #f9f5ee;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    color: #777268;
    white-space: nowrap;
}
.roster thead th span {
    color: #24231e;
}
.roster thead th.is-today {
    color: #ad3b19;
}
.roster thead th.is-today span {
    color: #ad3b19;
}
.name-col {
    position: sticky;
    left: 0;
    z-index: 1;
    min-width: 116px;
    max-width: 150px;
    padding-left: 12px !important;
    background: #fffcf6;
    text-align: left !important;
    font-weight: 800;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    box-shadow: 1px 0 0 #ece5da;
}
.roster thead .name-col {
    background: #f9f5ee;
}
.roster td.is-closed {
    background: repeating-linear-gradient(
        -45deg,
        #f6f1e8 0 5px,
        #efe9df 5px 10px
    );
}
.slot {
    display: grid;
    place-items: center;
    width: 100%;
    min-width: 66px;
    min-height: 38px;
    padding: 4px;
    border: 1px solid transparent;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.2;
    white-space: nowrap;
    transition:
        transform 0.12s,
        background 0.15s;
}
.slot:active {
    transform: scale(0.94);
}
.slot small {
    font-size: 9px;
    opacity: 0.75;
}
.slot.is-shift {
    background: #e7f1e2;
    color: #2b4e1f;
    border-color: #c9dfbf;
}
.slot.is-leave {
    background: #fbe9e4;
    color: #8f2c10;
    border-color: #f0c9bd;
}
.slot.is-out {
    background: #fbf1d8;
    color: #6e5210;
    border-color: #ecd9a6;
}
.slot.is-empty {
    color: #c9bfae;
    background: transparent;
    border-style: dashed;
    border-color: #e6dfd2;
}
.slot.is-empty:hover {
    color: #c3441c;
    border-color: #c3441c;
    background: #fff;
}

/* View toggle + agenda */
.toolbar-right {
    display: flex;
    align-items: center;
    gap: 12px;
}
.view-toggle {
    display: inline-flex;
    padding: 3px;
    border-radius: 99px;
    background: #efe9df;
}
.view-toggle button {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    min-height: 32px;
    padding: 0 12px;
    border: 0;
    border-radius: 99px;
    background: transparent;
    font-size: 11px;
    font-weight: 800;
    color: #68665f;
}
.view-toggle button[aria-pressed='true'] {
    background: #fff;
    color: #24231e;
    box-shadow: 0 1px 3px #24231e22;
}
.agenda {
    display: grid;
    gap: 8px;
    list-style: none;
    margin: 0;
    padding: 0;
    transition: opacity 0.2s;
}
.agenda.is-loading {
    opacity: 0.5;
}
.agenda-day {
    display: grid;
    grid-template-columns: 50px minmax(0, 1fr);
    gap: 12px;
    width: 100%;
    padding: 10px 12px;
    border: 1px solid #ece5da;
    border-radius: 8px;
    background: #fff;
    text-align: left;
}
.agenda-day.is-selected {
    border-color: #c3441c;
    box-shadow: 0 0 0 2px #c3441c33;
}
.agenda-day.is-closed {
    background: #f6f1e8;
}
.agenda-date {
    display: grid;
    justify-items: center;
    align-content: start;
}
.agenda-date small {
    font-size: 10px;
    font-weight: 800;
    text-transform: uppercase;
    color: #777268;
}
.agenda-date strong {
    font-size: 20px;
    font-weight: 850;
}
.agenda-day.is-today .agenda-date strong {
    color: #c3441c;
}
.agenda-body {
    display: grid;
    gap: 5px;
    min-width: 0;
    align-content: center;
}
.agenda-body .cell-flag {
    justify-self: start;
}
.agenda-entry {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
    font-size: 12px;
    color: #4d4b44;
}
.swipe-hint {
    display: none;
}
.swap-enter-active,
.swap-leave-active {
    transition:
        opacity 0.18s,
        transform 0.18s;
}
.swap-enter-from {
    opacity: 0;
    transform: translateX(10px);
}
.swap-leave-to {
    opacity: 0;
    transform: translateX(-10px);
}

/* Floating add button (phones only) */
.fab {
    display: none;
}

/* Bottom sheet transition for the form */
.sheet-enter-active,
.sheet-leave-active {
    transition: opacity 0.2s;
}
.sheet-enter-active .schedule-dialog,
.sheet-leave-active .schedule-dialog {
    transition: transform 0.25s cubic-bezier(0.3, 0.9, 0.4, 1);
}
.sheet-enter-from,
.sheet-leave-to {
    opacity: 0;
}
.sheet-enter-from .schedule-dialog,
.sheet-leave-to .schedule-dialog {
    transform: translateY(24px);
}

@media (max-width: 1100px) {
    .glance {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 980px) {
    .tabs {
        width: 100%;
    }
    .tabs button {
        flex: 1;
        padding: 0 10px;
    }
    .day-nav {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 14px;
    }
    .day-steps {
        display: flex;
        gap: 6px;
    }

    .layout {
        grid-template-columns: 1fr;
    }
}
@media (prefers-reduced-motion: reduce) {
    .tab-pane,
    .glance-card,
    .cov-bar i {
        animation: none;
    }
}
@media (max-width: 640px) {
    .page-heading {
        flex-direction: column;
    }
    .panel {
        padding: 14px;
    }
    .month-nav h2 {
        min-width: 0;
        font-size: 15px;
    }
    .grid {
        gap: 2px;
    }
    .cell {
        min-height: 52px;
        padding: 4px;
        align-items: center;
    }
    .cell-top {
        flex-direction: column;
    }
    .cell-flag {
        font-size: 7px;
        padding: 1px 3px;
    }
    .cell-entries {
        display: none;
    }
    .cell-dots {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 2px;
    }
    .cell-dots .chip-dot {
        width: 6px;
        height: 6px;
    }

    /* Summary on phones */
    .glance {
        gap: 8px;
    }
    .glance-card {
        padding: 12px;
    }
    .glance-card > strong {
        font-size: 24px;
    }
    .coverage {
        display: flex;
        overflow-x: auto;
        scroll-snap-type: x proximity;
        margin: 0 -14px;
        padding: 2px 14px 6px;
        scrollbar-width: none;
    }
    .coverage::-webkit-scrollbar {
        display: none;
    }
    .cov-day {
        flex: 0 0 64px;
        scroll-snap-align: start;
    }
    .roster-scroll {
        margin: 0 -14px;
        border-radius: 0;
        border-left: 0;
        border-right: 0;
    }
    .name-col {
        min-width: 92px;
        max-width: 110px;
    }
    .slot {
        min-width: 60px;
        min-height: 42px;
    }

    /* Calendar on phones */
    .page-heading .primary-action {
        display: none;
    }
    .toolbar-right {
        width: 100%;
        justify-content: space-between;
    }
    .swipe-hint {
        display: block;
        margin-top: 8px;
        text-align: center;
        font-size: 10px;
        color: #a8a192;
    }
    .fab {
        position: fixed;
        right: 18px;
        bottom: calc(18px + env(safe-area-inset-bottom));
        z-index: 40;
        display: grid;
        place-items: center;
        width: 58px;
        height: 58px;
        border: 0;
        border-radius: 50%;
        background: #c3441c;
        color: #fff;
        box-shadow: 0 12px 24px -6px #c3441caa;
        transition: transform 0.15s;
    }
    .fab:active {
        transform: scale(0.92);
    }
    .schedule-page {
        padding-bottom: 96px;
    }

    /* The form becomes a bottom sheet */
    .schedule-backdrop {
        place-items: end stretch;
        padding: 0;
    }
    .schedule-dialog {
        width: 100%;
        max-height: 92vh;
        padding: 12px 18px calc(18px + env(safe-area-inset-bottom));
        border-radius: 18px 18px 0 0;
    }
    .schedule-dialog::before {
        content: '';
        justify-self: center;
        width: 40px;
        height: 4px;
        border-radius: 99px;
        background: #d4cdbf;
    }
    .sheet-enter-from .schedule-dialog,
    .sheet-leave-to .schedule-dialog {
        transform: translateY(100%);
    }
    .dialog-actions {
        position: sticky;
        bottom: 0;
        background: #fffcf6;
        padding-top: 8px;
    }
    .dialog-actions button {
        flex: 1;
        justify-content: center;
    }
    .type-grid {
        grid-template-columns: 1fr;
    }
    .type-option {
        border-top-width: 1px;
        border-left-width: 4px;
    }
    .type-option.is-leave {
        border-left-color: #c3441c;
    }
    .type-option.is-out {
        border-left-color: #d6a531;
    }
    .type-option.is-shift {
        border-left-color: #376229;
    }
}
</style>
