<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import {
    CalendarClock,
    ChevronLeft,
    ChevronRight,
    Pencil,
    Plus,
    Trash2,
    X,
} from 'lucide-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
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
}
interface DayStatus {
    is_open: boolean;
    note: string | null;
}
interface Person {
    id: number;
    name: string;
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

const monthCounts = computed(() => {
    const inMonth = grid.value.filter((c) => c.inMonth);

    return {
        closed: inMonth.filter((c) => c.status?.is_open === false).length,
        open: inMonth.filter((c) => c.status?.is_open === true).length,
        leave: entries.value.filter(
            (e) => e.type === 'leave' && e.start_date.slice(0, 7) <= month.value && e.end_date.slice(0, 7) >= month.value,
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

const openNew = () => {
    editingId.value = null;
    errors.value = {};
    form.value = blank();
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
            await api.put(`/api/v1/schedule/entries/${editingId.value}`, payload);
            toast.success('Schedule updated.');
        } else {
            await api.post('/api/v1/schedule/entries', payload);
            toast.success('Added to the schedule.');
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

const remove = async (e: Entry) => {
    if (!confirm(`Remove ${typeLabels[e.type].toLowerCase()} for ${e.user_name}?`)) {
        return;
    }

    try {
        await api.delete(`/api/v1/schedule/entries/${e.id}`);
        entries.value = entries.value.filter((x) => x.id !== e.id);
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
                    Plot your leave, time out and working hours.
                    <template v-if="canManageDays"
                        >Mark which days the grill is operating.</template
                    >
                    <template v-else
                        >Admins mark which days the grill is operating.</template
                    >
                </p>
            </div>
            <button type="button" class="primary-action" @click="openNew">
                <Plus :size="17" aria-hidden="true" />Plot my time
            </button>
        </header>

        <div class="layout">
            <!-- ── Calendar ─────────────────────────────────────────── -->
            <section class="panel calendar" aria-labelledby="month-title">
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
                        <button type="button" class="ghost-button" @click="goToday">
                            Today
                        </button>
                    </div>
                    <label class="mine-toggle">
                        <input v-model="onlyMine" type="checkbox" />
                        Only mine
                    </label>
                </div>

                <ul class="legend" aria-label="Legend">
                    <li><i class="chip-dot is-leave" />Leave</li>
                    <li><i class="chip-dot is-out" />Out</li>
                    <li><i class="chip-dot is-shift" />Working</li>
                    <li><i class="day-flag is-closed" />Closed</li>
                    <li><i class="day-flag is-open" />Operating</li>
                </ul>

                <div class="grid" :class="{ 'is-loading': loading }">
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
                        :aria-label="`${fmtLong(cell.date)}${cell.status ? (cell.status.is_open ? ', operating' : ', closed') : ''}, ${cell.entries.length} schedule entries`"
                        @click="selected = cell.date"
                    >
                        <span class="cell-top">
                            <span class="cell-day">{{ cell.day }}</span>
                            <span
                                v-if="cell.status"
                                class="cell-flag"
                                :class="cell.status.is_open ? 'is-open' : 'is-closed'"
                                >{{ cell.status.is_open ? 'Open' : 'Closed' }}</span
                            >
                        </span>
                        <span class="cell-entries">
                            <span
                                v-for="e in cell.entries.slice(0, 3)"
                                :key="e.id"
                                class="entry-chip"
                                :class="`is-${e.type}`"
                                >{{ e.user_name?.split(' ')[0] }}</span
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
                                :class="`is-${e.type}`"
                            />
                        </span>
                    </button>
                </div>

                <p class="month-summary">
                    {{ monthCounts.closed }} closed day{{
                        monthCounts.closed === 1 ? '' : 's'
                    }}
                    · {{ monthCounts.open }} marked operating ·
                    {{ monthCounts.leave }} leave
                    {{ monthCounts.leave === 1 ? 'entry' : 'entries' }} this
                    month
                </p>
            </section>

            <!-- ── Selected day ─────────────────────────────────────── -->
            <aside class="panel day-panel" aria-labelledby="day-title">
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
                    <div class="segmented" role="group" aria-label="Operating status">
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
                        <span>Note <small>(optional, saved with the status)</small></span>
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
                        <h3>Who's away or working</h3>
                        <button type="button" class="ghost-button" @click="openNew">
                            <Plus :size="14" aria-hidden="true" />Add
                        </button>
                    </div>
                    <ul v-if="selectedEntries.length" class="entry-list">
                        <li v-for="e in selectedEntries" :key="e.id">
                            <i class="chip-dot" :class="`is-${e.type}`" aria-hidden="true" />
                            <div class="entry-main">
                                <strong
                                    >{{ e.user_name }}
                                    <span class="entry-type">{{
                                        typeLabels[e.type]
                                    }}</span></strong
                                >
                                <small>{{ entryWhen(e) }}</small>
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
                                    class="icon-button danger"
                                    :aria-label="`Remove ${e.user_name}'s ${typeLabels[e.type].toLowerCase()}`"
                                    @click="remove(e)"
                                >
                                    <Trash2 :size="14" />
                                </button>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="empty">Nobody has plotted anything for this day.</p>
                </div>
            </aside>
        </div>

        <!-- ── Entry form ───────────────────────────────────────────── -->
        <Teleport to="body">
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
                            <option v-for="p in people" :key="p.id" :value="p.id">
                                {{ p.name }}{{ p.id === me ? ' (you)' : '' }}
                            </option>
                        </select>
                    </label>

                    <fieldset class="type-grid">
                        <legend class="field-label">What is it?</legend>
                        <label
                            v-for="t in (['leave', 'out', 'shift'] as EntryType[])"
                            :key="t"
                            class="type-option"
                            :class="[`is-${t}`, { 'is-on': form.type === t }]"
                        >
                            <input v-model="form.type" type="radio" :value="t" class="sr-only" />
                            <strong>{{ typeLabels[t] }}</strong>
                            <small>{{ typeHints[t] }}</small>
                        </label>
                    </fieldset>

                    <div class="field-row">
                        <label class="field">
                            <span>From</span>
                            <input v-model="form.start_date" type="date" required />
                        </label>
                        <label class="field">
                            <span>To</span>
                            <input
                                v-model="form.end_date"
                                type="date"
                                :min="form.start_date"
                                required
                            />
                            <em v-if="errors.end_date" class="error">{{ errors.end_date }}</em>
                        </label>
                    </div>

                    <label v-if="form.type !== 'shift'" class="check">
                        <input v-model="form.all_day" type="checkbox" />
                        All day
                    </label>
                    <div v-if="!form.all_day" class="field-row">
                        <label class="field">
                            <span>{{ form.type === 'shift' ? 'Starts' : 'Out from' }}</span>
                            <input v-model="form.start_time" type="time" required />
                            <em v-if="errors.start_time" class="error">{{ errors.start_time }}</em>
                        </label>
                        <label class="field">
                            <span>{{ form.type === 'shift' ? 'Ends' : 'Back at' }}</span>
                            <input v-model="form.end_time" type="time" required />
                            <em v-if="errors.end_time" class="error">{{ errors.end_time }}</em>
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

                    <div class="dialog-actions">
                        <button type="button" class="ghost-button" @click="formOpen = false">
                            Cancel
                        </button>
                        <button type="submit" class="primary-action" :disabled="saving">
                            {{ saving ? 'Saving…' : editingId ? 'Save changes' : 'Add to schedule' }}
                        </button>
                    </div>
                </form>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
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
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    background: transparent;
    font-size: 11px;
    font-weight: 700;
}
.ghost-button:hover {
    background: #f3ede3;
}
.icon-button {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    background: #fffcf6;
}
.icon-button:hover {
    background: #fff;
}
.icon-button.danger:hover {
    color: #a03015;
    border-color: #edc4b7;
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
    background: repeating-linear-gradient(-45deg, #efe9df 0 6px, #e7e0d4 6px 12px);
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
    border: 1px solid #d4cdbf;
    border-radius: 5px;
    overflow: hidden;
}
.segmented button {
    min-height: 40px;
    border: 0;
    border-right: 1px solid #d4cdbf;
    background: #fff;
    font-size: 12px;
    font-weight: 800;
}
.segmented button:last-child {
    border-right: 0;
}
.segmented button[aria-pressed='true'] {
    background: #24231e;
    color: #f6f2e9;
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

@media (max-width: 980px) {
    .layout {
        grid-template-columns: 1fr;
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
