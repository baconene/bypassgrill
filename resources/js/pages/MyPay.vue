<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    CalendarClock,
    CalendarPlus,
    ChevronRight,
    IdCard,
    Printer,
    Wallet,
} from 'lucide-vue-next';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'My Pay & Schedule', href: '/my-pay' },
        ],
    },
});

interface Employee {
    id: number;
    name: string;
    position: string | null;
    employment_type: 'full_time' | 'part_time' | 'contractual';
    salary_type: 'monthly' | 'daily' | 'hourly';
    base_rate: number;
    is_active: boolean;
    hired_at: string | null;
}
interface Payroll {
    id: number;
    employee_id: number;
    employee_name: string | null;
    position: string | null;
    period_start: string;
    period_end: string;
    days_worked: number;
    gross_pay: number;
    deductions: number;
    net_pay: number;
    status: 'pending' | 'approved' | 'paid';
    notes: string | null;
    paid_at: string | null;
}
interface ScheduleEntry {
    id: number;
    type: 'leave' | 'out' | 'shift';
    approval_status: 'pending' | 'approved' | 'rejected';
    start_date: string;
    end_date: string;
    start_time: string | null;
    end_time: string | null;
    note: string | null;
}

const props = defineProps<{
    employees: Employee[];
    payroll: Payroll[];
    totals: {
        year_net_paid: number;
        pending_net: number;
        last_paid: string | null;
    };
    schedule: ScheduleEntry[];
    closedDays: { date: string; note: string | null }[];
}>();

// ── Formatting ───────────────────────────────────────────────────────────────
const money = (v: number) =>
    '₱' +
    (v || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
const moneyShort = (v: number) =>
    v >= 1000
        ? `₱${(v / 1000).toFixed(v >= 10000 ? 0 : 1)}k`
        : `₱${Math.round(v)}`;
const pad = (n: number) => String(n).padStart(2, '0');
// Local dates (not UTC) so "today" is right before 8 AM in Manila too
const ymd = (d: Date) =>
    `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const parseYmd = (s: string) => new Date(s.slice(0, 10) + 'T00:00:00');
const fmtDate = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
const fmtShort = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
    });
const fmtMonthDay = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
const fmtWeekday = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', { weekday: 'short' });
const fmtTime = (t: string | null) => {
    if (!t) {
        return '';
    }

    const [h, m] = t.split(':').map(Number);

    return `${h % 12 || 12}${m ? `:${pad(m)}` : ''} ${h < 12 ? 'AM' : 'PM'}`;
};
const rateLabel: Record<Employee['salary_type'], string> = {
    monthly: 'a month',
    daily: 'a day',
    hourly: 'an hour',
};
const typeLabel: Record<Employee['employment_type'], string> = {
    full_time: 'Full-time',
    part_time: 'Part-time',
    contractual: 'Contractual',
};
const statusLabel: Record<Payroll['status'], string> = {
    pending: 'Pending',
    approved: 'Approved',
    paid: 'Paid',
};
const scheduleApprovalLabel = {
    pending: 'Pending approval',
    approved: 'Approved',
    rejected: 'Rejected',
} as const;
const scheduleLabel: Record<ScheduleEntry['type'], string> = {
    leave: 'Leave',
    out: 'Out',
    shift: 'Working',
};

const year = new Date().getFullYear();
const today = ymd(new Date());
const multiple = computed(() => props.employees.length > 1);
const recordName = (r: Payroll) => r.position ?? r.employee_name ?? 'Payslip';

// ── Tabs (remembered in the URL hash so a link can open the schedule) ────────
type Tab = 'pay' | 'schedule';
const tab = ref<Tab>(
    typeof window !== 'undefined' && window.location.hash === '#schedule'
        ? 'schedule'
        : 'pay',
);
watch(tab, (t) => {
    history.replaceState(null, '', t === 'schedule' ? '#schedule' : '#pay');
});
const pendingCount = computed(
    () => props.payroll.filter((r) => r.status !== 'paid').length,
);

// ── Count-up for the headline figures ────────────────────────────────────────
const shown = ref({ year: 0, pending: 0 });
let raf = 0;
const countUp = () => {
    const target = {
        year: props.totals.year_net_paid,
        pending: props.totals.pending_net,
    };

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        shown.value = target;

        return;
    }

    const start = performance.now();
    const step = (t: number) => {
        const k = Math.min(1, (t - start) / 900);
        const e = 1 - Math.pow(1 - k, 3);
        shown.value = { year: target.year * e, pending: target.pending * e };

        if (k < 1) {
            raf = requestAnimationFrame(step);
        }
    };
    raf = requestAnimationFrame(step);
};

// ── Payslips ─────────────────────────────────────────────────────────────────
const statusFilter = ref<'all' | 'paid' | 'unpaid'>('all');
const recordFilter = ref<number | 'all'>('all');
const filtered = computed(() =>
    props.payroll.filter(
        (r) =>
            (statusFilter.value === 'all' ||
                (statusFilter.value === 'paid'
                    ? r.status === 'paid'
                    : r.status !== 'paid')) &&
            (recordFilter.value === 'all' ||
                r.employee_id === recordFilter.value),
    ),
);
const selectedId = ref<number | null>(props.payroll[0]?.id ?? null);
const slip = computed(
    () => props.payroll.find((r) => r.id === selectedId.value) ?? null,
);
const slipBreakdown = computed(() => {
    const s = slip.value;

    if (!s || s.gross_pay <= 0) {
        return { net: 100, ded: 0 };
    }

    const ded = Math.min(100, (s.deductions / s.gross_pay) * 100);

    return { net: 100 - ded, ded };
});
const slipCard = ref<HTMLElement | null>(null);
const selectSlip = (id: number, scroll = false) => {
    selectedId.value = id;

    if (scroll) {
        slipCard.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
};

// Pay history chart: the last 12 payslips, oldest on the left
const chart = computed(() => {
    const rows = [...props.payroll]
        .sort((a, b) => a.period_start.localeCompare(b.period_start))
        .slice(-12);
    const max = Math.max(1, ...rows.map((r) => r.net_pay));

    return rows.map((r) => ({
        ...r,
        h: Math.max(4, (r.net_pay / max) * 100),
    }));
});
const paidThisYear = computed(() =>
    props.payroll.filter(
        (r) =>
            r.status === 'paid' && (r.paid_at ?? '').startsWith(String(year)),
    ),
);
const averageNet = computed(() =>
    paidThisYear.value.length
        ? paidThisYear.value.reduce((s, r) => s + r.net_pay, 0) /
          paidThisYear.value.length
        : 0,
);

// Print one payslip on its own page
const printSlip = (r: Payroll) => {
    const w = window.open('', '_blank', 'width=480,height=720');

    if (!w) {
        return;
    }

    const entities: Record<string, string> = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
    };
    const esc = (v: string) => v.replace(/[&<>"]/g, (c) => entities[c]);
    const row = (a: string, b: string, cls = '') =>
        `<tr class="${cls}"><td>${esc(a)}</td><td>${esc(b)}</td></tr>`;
    w.document
        .write(`<!doctype html><html><head><meta charset="utf-8"><title>Payslip ${esc(fmtDate(r.period_start))}</title>
<style>body{font-family:ui-monospace,Menlo,Consolas,monospace;padding:28px;color:#24231e}h1{font-size:18px;letter-spacing:4px;text-align:center;margin:0}
p{text-align:center;margin:4px 0 18px;font-size:11px;letter-spacing:1px;color:#68665f}table{width:100%;border-collapse:collapse;font-size:13px}
td{padding:6px 0;border-bottom:1px dashed #cfc7b8}td:last-child{text-align:right}.net td{font-weight:800;font-size:16px;border-top:2px solid #24231e;border-bottom:2px solid #24231e}</style>
</head><body><h1>BYPASS GRILL</h1><p>PAYSLIP</p><table>
${row('Name', r.employee_name ?? '')}${row('Position', r.position ?? '—')}
${row('Period', `${fmtDate(r.period_start)} – ${fmtDate(r.period_end)}`)}${row('Days worked', String(r.days_worked))}
${row('Gross pay', money(r.gross_pay))}${row('Deductions', `− ${money(r.deductions)}`)}${row('Net pay', money(r.net_pay), 'net')}
${row('Status', statusLabel[r.status])}${r.paid_at ? row('Paid on', fmtDate(r.paid_at)) : ''}${r.notes ? row('Notes', r.notes) : ''}
</table></body></html>`);
    w.document.close();
    w.focus();
    w.print();
};

// ── "What would I earn" calculator on each salary card ──────────────────────
const calcUnit: Record<
    Employee['salary_type'],
    { label: string; max: number; def: number }
> = {
    daily: { label: 'days', max: 31, def: 13 },
    hourly: { label: 'hours', max: 240, def: 80 },
    monthly: { label: 'months', max: 12, def: 1 },
};
const calc = ref<Record<number, number>>(
    Object.fromEntries(
        props.employees.map((e) => [e.id, calcUnit[e.salary_type].def]),
    ),
);

// ── Schedule ─────────────────────────────────────────────────────────────────
const now = ref(Date.now());
let ticker: ReturnType<typeof setInterval> | undefined;

const closedMap = computed(
    () => new Map(props.closedDays.map((d) => [d.date.slice(0, 10), d.note])),
);
const entriesOn = (date: string) =>
    props.schedule.filter((e) => e.start_date <= date && e.end_date >= date);

// Every shift is a daily window across its date range
const shiftOccurrences = computed(() => {
    const out: {
        start: number;
        end: number;
        date: string;
        e: ScheduleEntry;
    }[] = [];

    for (const e of props.schedule) {
        if (
            e.approval_status !== 'approved' ||
            e.type !== 'shift' ||
            !e.start_time ||
            !e.end_time
        ) {
            continue;
        }

        for (
            let d = parseYmd(e.start_date);
            ymd(d) <= e.end_date;
            d = new Date(d.getFullYear(), d.getMonth(), d.getDate() + 1)
        ) {
            const date = ymd(d);
            out.push({
                date,
                e,
                start: new Date(`${date}T${e.start_time}`).getTime(),
                end: new Date(`${date}T${e.end_time}`).getTime(),
            });
        }
    }

    return out.sort((a, b) => a.start - b.start);
});
const onShift = computed(() =>
    shiftOccurrences.value.find(
        (o) => o.start <= now.value && o.end > now.value,
    ),
);
const nextShift = computed(() =>
    shiftOccurrences.value.find((o) => o.start > now.value),
);
const span = (ms: number) => {
    const mins = Math.max(0, Math.round(ms / 60000));
    const d = Math.floor(mins / 1440);
    const h = Math.floor((mins % 1440) / 60);
    const m = mins % 60;

    if (d) {
        return `${d} day${d === 1 ? '' : 's'}${h ? ` ${h} hr` : ''}`;
    }

    return h ? `${h} hr${m ? ` ${m} min` : ''}` : `${m} min`;
};
const shiftProgress = computed(() => {
    const o = onShift.value;

    return o ? ((now.value - o.start) / (o.end - o.start)) * 100 : 0;
});

// The next 14 days as a strip
const strip = computed(() => {
    const base = parseYmd(today);

    return Array.from({ length: 14 }, (_, i) => {
        const date = ymd(
            new Date(base.getFullYear(), base.getMonth(), base.getDate() + i),
        );
        const list = entriesOn(date);
        const closed = closedMap.value.has(date);
        const approved = list.filter((e) => e.approval_status === 'approved');

        return {
            date,
            closed,
            closedNote: closedMap.value.get(date) ?? null,
            list,
            kind: closed
                ? 'closed'
                : (approved.find((e) => e.type !== 'shift')?.type ??
                  (approved.length
                      ? 'shift'
                      : list.some((e) => e.approval_status === 'pending')
                        ? 'pending'
                        : 'none')),
        };
    });
});
const pickedDate = ref(today);
const picked = computed(
    () =>
        strip.value.find((d) => d.date === pickedDate.value) ?? strip.value[0],
);
const weekEnd = (() => {
    const d = parseYmd(today);

    return ymd(new Date(d.getFullYear(), d.getMonth(), d.getDate() + 7));
})();
const weekHours = computed(() =>
    shiftOccurrences.value
        .filter((o) => o.date >= today && o.date < weekEnd)
        .reduce((s, o) => s + (o.end - o.start) / 3600000, 0),
);
const daysOffSoon = computed(
    () =>
        strip.value
            .slice(0, 7)
            .filter((d) =>
                d.list.some(
                    (e) =>
                        e.type === 'leave' && e.approval_status === 'approved',
                ),
            ).length,
);
const upcoming = computed(() =>
    props.schedule.filter((e) => e.end_date >= today),
);
const recent = computed(() =>
    props.schedule.filter((e) => e.end_date < today).reverse(),
);
const when = (e: ScheduleEntry) =>
    (e.start_date === e.end_date
        ? fmtShort(e.start_date)
        : `${fmtShort(e.start_date)} – ${fmtShort(e.end_date)}`) +
    (e.start_time
        ? ` · ${fmtTime(e.start_time)} – ${fmtTime(e.end_time)}`
        : ' · All day');

onMounted(() => {
    countUp();
    ticker = setInterval(() => (now.value = Date.now()), 30_000);
});
onUnmounted(() => {
    cancelAnimationFrame(raf);
    clearInterval(ticker);
});
</script>

<template>
    <Head title="My Pay & Schedule" />

    <div class="my-page">
        <header class="heading">
            <p class="eyebrow">
                <IdCard :size="14" aria-hidden="true" /> BYPASS GRILL / MY PAY
            </p>
            <h1>My pay &amp; <em>schedule.</em></h1>
            <p class="intro">
                Your salary details, payslips and the schedule plotted for you.
                Only you and the admins can see this.
            </p>
        </header>

        <section v-if="!employees.length" class="panel empty">
            <IdCard :size="30" aria-hidden="true" />
            <h2>Your login isn't linked to an employee record yet.</h2>
            <p>
                Ask an admin to open HRIS → Employees and set your login as the
                linked account. Your pay details will show here once they do.
            </p>
            <Link href="/schedule" class="text-link">Open the scheduler</Link>
        </section>

        <template v-else>
            <nav class="tabs" role="tablist" aria-label="My pay sections">
                <button
                    type="button"
                    role="tab"
                    :aria-selected="tab === 'pay'"
                    @click="tab = 'pay'"
                >
                    <Wallet :size="15" aria-hidden="true" />Pay
                    <span v-if="pendingCount" class="tab-badge">{{
                        pendingCount
                    }}</span>
                </button>
                <button
                    type="button"
                    role="tab"
                    :aria-selected="tab === 'schedule'"
                    @click="tab = 'schedule'"
                >
                    <CalendarClock :size="15" aria-hidden="true" />Schedule
                    <span v-if="onShift" class="tab-live">On shift</span>
                </button>
            </nav>

            <!-- ══════════════ PAY ══════════════ -->
            <div v-show="tab === 'pay'" class="pane">
                <section class="metrics" aria-label="Pay summary">
                    <article class="metric featured">
                        <p>Net pay received in {{ year }}</p>
                        <strong>{{ money(shown.year) }}</strong>
                        <span>{{
                            totals.last_paid
                                ? `Last paid ${fmtDate(totals.last_paid)}`
                                : 'No payouts yet'
                        }}</span>
                    </article>
                    <article class="metric">
                        <p>Not yet released</p>
                        <strong>{{ money(shown.pending) }}</strong>
                        <span
                            >{{ pendingCount }} payslip{{
                                pendingCount === 1 ? '' : 's'
                            }}
                            pending or approved</span
                        >
                    </article>
                    <article class="metric">
                        <p>Average payslip</p>
                        <strong>{{
                            averageNet ? money(averageNet) : '—'
                        }}</strong>
                        <span
                            >Across {{ paidThisYear.length }} paid this
                            year</span
                        >
                    </article>
                </section>

                <div class="pay-grid">
                    <!-- Pay stub for the selected payslip -->
                    <section ref="slipCard" class="stub" aria-live="polite">
                        <template v-if="slip">
                            <header class="stub-head">
                                <div>
                                    <p class="mono">Payslip</p>
                                    <h2>
                                        {{ fmtMonthDay(slip.period_start) }} –
                                        {{ fmtDate(slip.period_end) }}
                                    </h2>
                                    <small
                                        >{{ recordName(slip) }} ·
                                        {{ slip.days_worked }} day{{
                                            slip.days_worked === 1 ? '' : 's'
                                        }}
                                        worked</small
                                    >
                                </div>
                                <span
                                    class="chip"
                                    :class="`chip-${slip.status}`"
                                    >{{ statusLabel[slip.status] }}</span
                                >
                            </header>
                            <div class="stub-body">
                                <p class="mono">Take-home</p>
                                <Transition name="pop" mode="out-in">
                                    <strong :key="slip.id" class="net">{{
                                        money(slip.net_pay)
                                    }}</strong>
                                </Transition>
                                <div
                                    class="split"
                                    role="img"
                                    :aria-label="`Gross ${money(slip.gross_pay)}, deductions ${money(slip.deductions)}`"
                                >
                                    <i
                                        class="split-net"
                                        :style="{
                                            width: `${slipBreakdown.net}%`,
                                        }"
                                    />
                                    <i
                                        class="split-ded"
                                        :style="{
                                            width: `${slipBreakdown.ded}%`,
                                        }"
                                    />
                                </div>
                                <dl class="lines">
                                    <div>
                                        <dt>Gross pay</dt>
                                        <dd>{{ money(slip.gross_pay) }}</dd>
                                    </div>
                                    <div>
                                        <dt><i class="key ded" />Deductions</dt>
                                        <dd>− {{ money(slip.deductions) }}</dd>
                                    </div>
                                    <div class="total">
                                        <dt><i class="key net" />Net pay</dt>
                                        <dd>{{ money(slip.net_pay) }}</dd>
                                    </div>
                                    <div v-if="slip.paid_at">
                                        <dt>Paid on</dt>
                                        <dd>{{ fmtDate(slip.paid_at) }}</dd>
                                    </div>
                                </dl>
                                <p v-if="slip.notes" class="slip-note">
                                    {{ slip.notes }}
                                </p>
                                <button
                                    type="button"
                                    class="ghost-btn"
                                    @click="printSlip(slip)"
                                >
                                    <Printer :size="14" aria-hidden="true" />
                                    Print payslip
                                </button>
                            </div>
                        </template>
                        <div v-else class="stub-empty">
                            <Wallet :size="26" aria-hidden="true" />
                            <p>No payroll has been recorded for you yet.</p>
                        </div>
                    </section>

                    <!-- Pay history chart -->
                    <section class="panel chart-panel">
                        <p class="eyebrow">PAY HISTORY</p>
                        <h2>Tap a bar to open it</h2>
                        <div
                            v-if="chart.length"
                            class="chart"
                            role="list"
                            aria-label="Payslips by period"
                        >
                            <button
                                v-for="(b, i) in chart"
                                :key="b.id"
                                type="button"
                                role="listitem"
                                class="bar"
                                :class="[
                                    `is-${b.status}`,
                                    { on: b.id === selectedId },
                                ]"
                                :style="{ '--h': `${b.h}%`, '--i': i }"
                                :aria-label="`${fmtDate(b.period_start)} to ${fmtDate(b.period_end)}: ${money(b.net_pay)}, ${statusLabel[b.status]}`"
                                @click="selectSlip(b.id)"
                            >
                                <span class="bar-val">{{
                                    moneyShort(b.net_pay)
                                }}</span>
                                <span class="bar-track"
                                    ><span class="bar-fill"
                                /></span>
                                <span class="bar-label">{{
                                    fmtMonthDay(b.period_end)
                                }}</span>
                            </button>
                        </div>
                        <p v-else class="muted">Nothing to chart yet.</p>
                        <ul class="legend">
                            <li><i class="key net" />Paid</li>
                            <li><i class="key pend" />Pending / approved</li>
                        </ul>
                    </section>
                </div>

                <!-- Salary records with a pay calculator -->
                <section class="panel">
                    <p class="eyebrow">SALARY DETAILS</p>
                    <h2>
                        {{
                            multiple
                                ? 'Your employee records'
                                : 'Your employee record'
                        }}
                    </h2>
                    <div class="emp-deck">
                        <article
                            v-for="e in employees"
                            :key="e.id"
                            class="emp"
                            :class="{ inactive: !e.is_active }"
                        >
                            <div class="emp-head">
                                <strong>{{ e.position ?? e.name }}</strong>
                                <span
                                    class="chip"
                                    :class="e.is_active ? 'chip-paid' : ''"
                                    >{{
                                        e.is_active ? 'Active' : 'Inactive'
                                    }}</span
                                >
                            </div>
                            <p class="rate">
                                {{ money(e.base_rate) }}
                                <small>{{ rateLabel[e.salary_type] }}</small>
                            </p>
                            <dl class="lines">
                                <div>
                                    <dt>Name on record</dt>
                                    <dd>{{ e.name }}</dd>
                                </div>
                                <div>
                                    <dt>Employment</dt>
                                    <dd>{{ typeLabel[e.employment_type] }}</dd>
                                </div>
                                <div v-if="e.hired_at">
                                    <dt>Hired</dt>
                                    <dd>{{ fmtDate(e.hired_at) }}</dd>
                                </div>
                            </dl>
                            <div class="calc">
                                <label :for="`calc-${e.id}`">
                                    If I work
                                    <b
                                        >{{ calc[e.id] }}
                                        {{ calcUnit[e.salary_type].label }}</b
                                    >
                                </label>
                                <input
                                    :id="`calc-${e.id}`"
                                    v-model.number="calc[e.id]"
                                    type="range"
                                    min="1"
                                    :max="calcUnit[e.salary_type].max"
                                />
                                <p>
                                    <strong>{{
                                        money(e.base_rate * (calc[e.id] || 0))
                                    }}</strong>
                                    <small>gross, before deductions</small>
                                </p>
                            </div>
                        </article>
                    </div>
                </section>

                <!-- Payslip list -->
                <section v-if="payroll.length" class="panel">
                    <div class="list-head">
                        <div>
                            <p class="eyebrow">PAYSLIPS</p>
                            <h2>All payslips</h2>
                        </div>
                        <div class="filters">
                            <div
                                class="seg"
                                role="group"
                                aria-label="Filter by status"
                            >
                                <button
                                    type="button"
                                    :aria-pressed="statusFilter === 'all'"
                                    @click="statusFilter = 'all'"
                                >
                                    All
                                </button>
                                <button
                                    type="button"
                                    :aria-pressed="statusFilter === 'paid'"
                                    @click="statusFilter = 'paid'"
                                >
                                    Paid
                                </button>
                                <button
                                    type="button"
                                    :aria-pressed="statusFilter === 'unpaid'"
                                    @click="statusFilter = 'unpaid'"
                                >
                                    Not yet paid
                                </button>
                            </div>
                            <select
                                v-if="multiple"
                                v-model="recordFilter"
                                aria-label="Filter by record"
                            >
                                <option value="all">All records</option>
                                <option
                                    v-for="e in employees"
                                    :key="e.id"
                                    :value="e.id"
                                >
                                    {{ e.position ?? e.name }}
                                </option>
                            </select>
                        </div>
                    </div>
                    <TransitionGroup tag="ul" name="list" class="slips">
                        <li v-for="r in filtered" :key="r.id">
                            <button
                                type="button"
                                class="slip-row"
                                :class="{ on: r.id === selectedId }"
                                @click="selectSlip(r.id, true)"
                            >
                                <span class="slip-main">
                                    <strong
                                        >{{ fmtMonthDay(r.period_start) }} –
                                        {{ fmtDate(r.period_end) }}</strong
                                    >
                                    <small
                                        >{{
                                            multiple
                                                ? `${recordName(r)} · `
                                                : ''
                                        }}{{ r.days_worked }} day{{
                                            r.days_worked === 1 ? '' : 's'
                                        }}</small
                                    >
                                </span>
                                <span
                                    class="chip"
                                    :class="`chip-${r.status}`"
                                    >{{ statusLabel[r.status] }}</span
                                >
                                <span class="slip-net">{{
                                    money(r.net_pay)
                                }}</span>
                                <ChevronRight
                                    :size="16"
                                    class="chev"
                                    aria-hidden="true"
                                />
                            </button>
                        </li>
                    </TransitionGroup>
                    <p v-if="!filtered.length" class="muted">
                        No payslips match this filter.
                    </p>
                </section>
            </div>

            <!-- ══════════════ SCHEDULE ══════════════ -->
            <div v-show="tab === 'schedule'" class="pane">
                <!-- Live shift card -->
                <section
                    class="shift-hero"
                    :class="{ live: onShift }"
                    aria-live="polite"
                >
                    <template v-if="onShift">
                        <p class="mono">On shift now</p>
                        <strong>Ends in {{ span(onShift.end - now) }}</strong>
                        <span
                            >{{ fmtTime(onShift.e.start_time) }} –
                            {{ fmtTime(onShift.e.end_time) }}</span
                        >
                        <div class="progress" aria-hidden="true">
                            <i :style="{ width: `${shiftProgress}%` }" />
                        </div>
                    </template>
                    <template v-else-if="nextShift">
                        <p class="mono">Next shift</p>
                        <strong
                            >Starts in {{ span(nextShift.start - now) }}</strong
                        >
                        <span
                            >{{ fmtShort(nextShift.date) }} ·
                            {{ fmtTime(nextShift.e.start_time) }} –
                            {{ fmtTime(nextShift.e.end_time) }}</span
                        >
                    </template>
                    <template v-else>
                        <p class="mono">Next shift</p>
                        <strong>No approved shifts yet</strong>
                        <span>Your approved shifts will count down here.</span>
                    </template>
                    <div class="hero-stats">
                        <div>
                            <b>{{ Math.round(weekHours * 10) / 10 }}</b>
                            <small>approved hours in the next 7 days</small>
                        </div>
                        <div>
                            <b>{{ daysOffSoon }}</b>
                            <small>approved leave days this week</small>
                        </div>
                    </div>
                </section>

                <!-- 14-day strip -->
                <section class="panel">
                    <div class="list-head">
                        <div>
                            <p class="eyebrow">NEXT 14 DAYS</p>
                            <h2>Tap a day</h2>
                        </div>
                        <Link href="/schedule" class="cta">
                            <CalendarPlus :size="15" aria-hidden="true" />Plot
                            leave or time out
                        </Link>
                    </div>
                    <div class="strip" role="list">
                        <button
                            v-for="d in strip"
                            :key="d.date"
                            type="button"
                            role="listitem"
                            class="day"
                            :class="[
                                `k-${d.kind}`,
                                {
                                    on: d.date === pickedDate,
                                    today: d.date === today,
                                },
                            ]"
                            :aria-pressed="d.date === pickedDate"
                            :aria-label="`${fmtShort(d.date)}: ${d.closed ? 'store closed' : d.list.length ? d.list.map((e) => scheduleLabel[e.type] + ' (' + scheduleApprovalLabel[e.approval_status] + ')').join(', ') : 'nothing plotted'}`"
                            @click="pickedDate = d.date"
                        >
                            <small>{{
                                d.date === today ? 'Today' : fmtWeekday(d.date)
                            }}</small>
                            <b>{{ parseYmd(d.date).getDate() }}</b>
                            <i class="mark" />
                        </button>
                    </div>
                    <ul class="legend">
                        <li><i class="key net" />Working</li>
                        <li><i class="key leave" />Leave</li>
                        <li><i class="key out" />Out</li>
                        <li>
                            <i class="key pending-schedule" />Pending approval
                        </li>
                        <li><i class="key closed" />Store closed</li>
                    </ul>

                    <Transition name="pop" mode="out-in">
                        <div v-if="picked" :key="picked.date" class="day-card">
                            <h3>{{ fmtShort(picked.date) }}</h3>
                            <p v-if="picked.closed" class="closed-line">
                                Store closed{{
                                    picked.closedNote
                                        ? ` · ${picked.closedNote}`
                                        : ''
                                }}
                            </p>
                            <ul v-if="picked.list.length" class="sched">
                                <li v-for="e in picked.list" :key="e.id">
                                    <i
                                        class="dot"
                                        :class="`is-${e.type} status-${e.approval_status}`"
                                        aria-hidden="true"
                                    />
                                    <span>
                                        <strong>{{
                                            scheduleLabel[e.type]
                                        }}</strong>
                                        <small
                                            :class="`schedule-status status-${e.approval_status}`"
                                            >{{
                                                scheduleApprovalLabel[
                                                    e.approval_status
                                                ]
                                            }}</small
                                        >
                                        <small>{{
                                            e.start_time
                                                ? `${fmtTime(e.start_time)} – ${fmtTime(e.end_time)}`
                                                : 'All day'
                                        }}</small>
                                        <small v-if="e.note" class="note">{{
                                            e.note
                                        }}</small>
                                    </span>
                                </li>
                            </ul>
                            <p v-else-if="!picked.closed" class="muted">
                                Nothing plotted for this day.
                            </p>
                        </div>
                    </Transition>
                </section>

                <!-- Everything coming up -->
                <section class="panel">
                    <p class="eyebrow">NEXT 60 DAYS</p>
                    <h2>Coming up</h2>
                    <ul v-if="upcoming.length" class="sched">
                        <li v-for="e in upcoming" :key="e.id">
                            <i
                                class="dot"
                                :class="`is-${e.type} status-${e.approval_status}`"
                                aria-hidden="true"
                            />
                            <span>
                                <strong>{{ scheduleLabel[e.type] }}</strong>
                                <small
                                    :class="`schedule-status status-${e.approval_status}`"
                                    >{{
                                        scheduleApprovalLabel[e.approval_status]
                                    }}</small
                                >
                                <small>{{ when(e) }}</small>
                                <small v-if="e.note" class="note">{{
                                    e.note
                                }}</small>
                            </span>
                        </li>
                    </ul>
                    <p v-else class="muted">Nothing plotted for you yet.</p>

                    <template v-if="closedDays.length">
                        <h3>Store closed</h3>
                        <ul class="closed">
                            <li v-for="d in closedDays" :key="d.date">
                                <strong>{{ fmtShort(d.date) }}</strong>
                                <span v-if="d.note"> · {{ d.note }}</span>
                            </li>
                        </ul>
                    </template>

                    <details v-if="recent.length" class="recent">
                        <summary>Last two weeks ({{ recent.length }})</summary>
                        <ul class="sched">
                            <li v-for="e in recent" :key="e.id">
                                <i
                                    class="dot"
                                    :class="`is-${e.type} status-${e.approval_status}`"
                                    aria-hidden="true"
                                />
                                <span>
                                    <strong>{{ scheduleLabel[e.type] }}</strong>
                                    <small
                                        :class="`schedule-status status-${e.approval_status}`"
                                        >{{
                                            scheduleApprovalLabel[
                                                e.approval_status
                                            ]
                                        }}</small
                                    >
                                    <small>{{ when(e) }}</small>
                                </span>
                            </li>
                        </ul>
                    </details>
                </section>
            </div>
        </template>
    </div>
</template>

<style scoped>
.schedule-status {
    font-weight: 800;
}
.schedule-status.status-pending {
    color: #755714;
}
.schedule-status.status-approved {
    color: #376229;
}
.schedule-status.status-rejected {
    color: #a03015;
}
.day.k-pending .mark,
.key.pending-schedule,
.dot.status-pending {
    background: #d6a531 !important;
}
.dot.status-rejected {
    background: #9f8c83 !important;
}

.my-page {
    --ink: #24231e;
    --muted: #68665f;
    --soft: #8a857a;
    --line: #ded7cb;
    --paper: #fffcf6;
    --accent: #ad3b19;
    --accent-strong: #c3441c;
    --good: #376229;
    --amber: #d6a531;
    --mono: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
    background: #f6f2e9;
    color: var(--ink);
    min-height: 100%;
    padding: 34px clamp(16px, 3vw, 44px) 48px;
    font-family: Arial, Helvetica, sans-serif;
    color-scheme: light;
}
button {
    font: inherit;
    color: inherit;
    cursor: pointer;
}
:focus-visible {
    outline: 2px solid var(--accent-strong);
    outline-offset: 2px;
}
.heading {
    margin-bottom: 20px;
}
.eyebrow {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.6px;
    color: var(--accent);
    text-transform: uppercase;
}
.mono {
    font-family: var(--mono);
    font-size: 10px;
    letter-spacing: 1.6px;
    text-transform: uppercase;
    color: var(--soft);
}
.heading h1 {
    font-size: clamp(32px, 3.5vw, 48px);
    font-weight: 850;
    letter-spacing: -1.8px;
    line-height: 1.1;
    margin: 12px 0;
}
.heading h1 em {
    font-family: Georgia, serif;
    font-weight: 400;
    color: var(--accent);
}
.intro,
.muted {
    font-size: 13px;
    line-height: 1.6;
    color: var(--muted);
}
.panel {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: 10px;
    padding: 22px;
    min-width: 0;
}
.panel h2 {
    margin: 8px 0 16px;
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.4px;
}
.panel h3 {
    margin: 20px 0 8px;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.4px;
    text-transform: uppercase;
}
.empty {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    color: var(--accent);
}
.empty h2 {
    margin: 0;
    color: var(--ink);
}
.empty p {
    font-size: 13px;
    color: var(--muted);
    max-width: 560px;
    line-height: 1.6;
}
.text-link {
    font-size: 12px;
    font-weight: 800;
    color: var(--accent);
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
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 42px;
    padding: 0 20px;
    border: 0;
    border-radius: 99px;
    background: transparent;
    font-size: 13px;
    font-weight: 800;
    color: var(--muted);
    white-space: nowrap;
    transition:
        background 0.15s,
        color 0.15s;
}
.tabs button[aria-selected='true'] {
    background: var(--ink);
    color: #f6f2e9;
}
.tab-badge {
    display: grid;
    place-items: center;
    min-width: 18px;
    height: 18px;
    padding: 0 5px;
    border-radius: 99px;
    background: var(--accent-strong);
    color: #fff;
    font-size: 10px;
}
.tab-live {
    padding: 2px 7px;
    border-radius: 99px;
    background: var(--good);
    color: #fff;
    font-size: 9px;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    animation: pulse 1.6s ease-in-out infinite;
}
@keyframes pulse {
    50% {
        opacity: 0.55;
    }
}
.pane {
    display: grid;
    gap: 16px;
    animation: pane-in 0.22s ease both;
}
@keyframes pane-in {
    from {
        opacity: 0;
        transform: translateY(6px);
    }
}

/* ── Metrics ── */
.metrics {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
}
.metric {
    background: var(--paper);
    border: 1px solid var(--line);
    border-radius: 10px;
    padding: 18px;
    min-width: 0;
}
.metric.featured {
    background: #f2e5d8;
    border-color: #e4c4ab;
}
.metric p {
    font-size: 11px;
    font-weight: 700;
    color: var(--muted);
}
.metric strong {
    display: block;
    margin: 10px 0 6px;
    font-size: clamp(22px, 2.4vw, 30px);
    letter-spacing: -0.8px;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}
.metric.featured strong {
    color: var(--accent);
}
.metric span {
    font-size: 11px;
    color: #777268;
}

/* ── Pay stub + chart ── */
.pay-grid {
    display: grid;
    grid-template-columns: minmax(0, 380px) minmax(0, 1fr);
    gap: 16px;
    align-items: stretch;
}
.stub {
    --notch: 108px;
    position: relative;
    padding: 20px 22px 22px;
    border-radius: 12px;
    font-family: var(--mono);
    font-size: 13px;
    /* A ticket with half-circle notches at the tear line */
    background:
        radial-gradient(
                circle at 0 var(--notch),
                transparent 10px,
                var(--paper) 10.5px
            )
            left / 51% 100% no-repeat,
        radial-gradient(
                circle at 100% var(--notch),
                transparent 10px,
                var(--paper) 10.5px
            )
            right / 51% 100% no-repeat;
    filter: drop-shadow(0 10px 18px #24231e1a) drop-shadow(0 1px 1px #24231e1a);
    scroll-margin-top: 70px;
}
.stub-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    min-height: calc(var(--notch) - 20px);
}
.stub-head h2 {
    margin: 6px 0 4px;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 18px;
    font-weight: 850;
    letter-spacing: -0.3px;
}
.stub-head small {
    font-size: 11px;
    color: var(--muted);
}
.stub-body {
    padding-top: 16px;
    border-top: 1.5px dashed #cfc7b8;
}
.net {
    display: block;
    margin: 6px 0 12px;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 34px;
    font-weight: 850;
    letter-spacing: -1px;
    color: var(--good);
}
.split {
    display: flex;
    height: 10px;
    margin-bottom: 12px;
    border-radius: 99px;
    overflow: hidden;
    background: #ece5da;
}
.split i {
    display: block;
    height: 100%;
    transition: width 0.45s ease;
}
.split-net,
.key.net {
    background: var(--good);
}
.split-ded,
.key.ded {
    background: var(--accent-strong);
}
.key {
    display: inline-block;
    width: 9px;
    height: 9px;
    margin-right: 6px;
    border-radius: 2px;
    vertical-align: middle;
}
.key.pend,
.key.out {
    background: var(--amber);
}
.key.leave {
    background: var(--accent-strong);
}
.key.closed {
    background: var(--ink);
}
.lines div {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 5px 0;
}
.lines dt {
    color: var(--muted);
}
.lines dd {
    font-weight: 700;
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.lines .total {
    margin-top: 4px;
    padding-top: 8px;
    border-top: 2px solid var(--ink);
}
.lines .total dt,
.lines .total dd {
    color: var(--ink);
    font-weight: 800;
}
.slip-note {
    margin-top: 10px;
    font-size: 12px;
    font-style: italic;
    color: var(--muted);
}
.ghost-btn {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    margin-top: 14px;
    min-height: 38px;
    padding: 0 14px;
    border: 1px solid #d4cdbf;
    border-radius: 99px;
    background: #fff;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 12px;
    font-weight: 800;
}
.ghost-btn:hover {
    border-color: var(--accent-strong);
    color: var(--accent);
}
.stub-empty {
    display: grid;
    place-items: center;
    gap: 8px;
    min-height: 220px;
    color: var(--soft);
    font-family: Arial, Helvetica, sans-serif;
    text-align: center;
}

.chart-panel {
    display: flex;
    flex-direction: column;
}
.chart {
    flex: 1;
    display: flex;
    align-items: stretch;
    gap: 8px;
    min-height: 210px;
    overflow-x: auto;
}
.bar {
    flex: 1 0 44px;
    display: grid;
    grid-template-rows: auto 1fr auto;
    justify-items: center;
    gap: 4px;
    padding: 6px 2px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: transparent;
}
.bar:hover {
    background: #f3ede3;
}
.bar.on {
    border-color: var(--accent-strong);
    background: #fbefe9;
}
.bar-val {
    font-size: 10px;
    font-weight: 800;
    color: var(--muted);
}
.bar-track {
    display: flex;
    align-items: flex-end;
    justify-content: center;
    width: 100%;
    min-height: 120px;
}
.bar-fill {
    width: 70%;
    max-width: 30px;
    height: var(--h);
    border-radius: 6px 6px 2px 2px;
    background: var(--good);
    transform-origin: bottom;
    animation: grow 0.5s calc(var(--i) * 0.04s) ease-out both;
}
.bar.is-pending .bar-fill,
.bar.is-approved .bar-fill {
    background: var(--amber);
}
.bar.on .bar-fill {
    box-shadow: 0 0 0 3px #c3441c33;
}
.legend li {
    display: inline-flex;
    align-items: center;
    white-space: nowrap;
}
@keyframes grow {
    from {
        transform: scaleY(0);
    }
}
.bar-label {
    font-size: 9px;
    color: var(--soft);
    white-space: nowrap;
}
.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 14px;
    list-style: none;
    margin: 12px 0 0;
    padding: 0;
    font-size: 11px;
    color: var(--muted);
}

/* ── Salary records ── */
.emp-deck {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 12px;
}
.emp {
    padding: 16px;
    border: 1px solid #ece5da;
    border-radius: 10px;
    background: #fff;
    font-size: 12px;
}
.emp.inactive {
    opacity: 0.65;
}
.emp-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
}
.emp-head strong {
    font-size: 15px;
}
.rate {
    margin: 10px 0 8px;
    font-size: 26px;
    font-weight: 850;
    letter-spacing: -0.8px;
}
.rate small {
    font-size: 12px;
    font-weight: 700;
    color: var(--muted);
    letter-spacing: 0;
}
.calc {
    margin-top: 12px;
    padding: 12px;
    border-radius: 8px;
    background: #f6f2e9;
}
.calc label {
    display: block;
    font-size: 11px;
    color: var(--muted);
}
.calc label b {
    color: var(--ink);
}
.calc input[type='range'] {
    width: 100%;
    margin: 10px 0 6px;
    accent-color: var(--accent-strong);
}
.calc p {
    display: flex;
    align-items: baseline;
    gap: 8px;
    flex-wrap: wrap;
}
.calc strong {
    font-size: 18px;
    font-variant-numeric: tabular-nums;
}
.calc small {
    font-size: 10px;
    color: var(--soft);
}
.chip {
    border-radius: 99px;
    padding: 3px 9px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    background: #efeadf;
    color: var(--muted);
    white-space: nowrap;
}
.chip-paid {
    background: #e7f1e2;
    color: #2b4e1f;
}
.chip-pending {
    background: #fbf1d8;
    color: #6e5210;
}
.chip-approved {
    background: #e6eef8;
    color: #2a4a72;
}

/* ── Payslip list ── */
.list-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
.list-head h2 {
    margin-bottom: 0;
}
.filters {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
}
.seg {
    display: inline-flex;
    padding: 3px;
    border-radius: 99px;
    background: #efe9df;
}
.seg button {
    min-height: 32px;
    padding: 0 12px;
    border: 0;
    border-radius: 99px;
    background: transparent;
    font-size: 11px;
    font-weight: 800;
    color: var(--muted);
}
.seg button[aria-pressed='true'] {
    background: #fff;
    color: var(--ink);
    box-shadow: 0 1px 3px #24231e22;
}
.filters select {
    min-height: 38px;
    padding: 0 10px;
    border: 1px solid #d4cdbf;
    border-radius: 99px;
    background: #fff;
    font-size: 12px;
}
.slips {
    list-style: none;
    margin: 0;
    padding: 0;
}
.slips li + li {
    border-top: 1px solid #ece5da;
}
.slip-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto 16px;
    align-items: center;
    gap: 12px;
    width: 100%;
    padding: 12px 8px;
    border: 0;
    border-radius: 8px;
    background: transparent;
    text-align: left;
    transition: background 0.15s;
}
.slip-row:hover {
    background: #f6f1e8;
}
.slip-row.on {
    background: #fbefe9;
}
.slip-main {
    display: grid;
    gap: 3px;
    min-width: 0;
}
.slip-main strong {
    font-size: 13px;
}
.slip-main small {
    font-size: 11px;
    color: #777268;
}
.slip-net {
    font-size: 14px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
}
.chev {
    color: var(--soft);
}
.list-enter-active,
.list-leave-active {
    transition:
        opacity 0.2s,
        transform 0.2s;
}
.list-enter-from,
.list-leave-to {
    opacity: 0;
    transform: translateX(-8px);
}

/* ── Schedule ── */
.shift-hero {
    display: grid;
    gap: 6px;
    padding: 22px;
    border-radius: 12px;
    background: var(--ink);
    color: #f6f2e9;
}
.shift-hero .mono {
    color: #a7a294;
}
.shift-hero > strong {
    font-size: clamp(24px, 3vw, 34px);
    font-weight: 850;
    letter-spacing: -1px;
}
.shift-hero > span {
    font-size: 13px;
    color: #d8d3c6;
}
.shift-hero.live {
    background: linear-gradient(135deg, #2b4e1f, #376229);
}
.progress {
    height: 8px;
    margin-top: 6px;
    border-radius: 99px;
    background: #ffffff2a;
    overflow: hidden;
}
.progress i {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: #cfe8c4;
    transition: width 0.5s;
}
.hero-stats {
    display: flex;
    gap: 24px;
    margin-top: 12px;
    padding-top: 14px;
    border-top: 1px dashed #ffffff33;
}
.hero-stats div {
    display: grid;
}
.hero-stats b {
    font-size: 22px;
}
.hero-stats small {
    font-size: 11px;
    color: #c3bfb3;
}
.cta {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    min-height: 40px;
    padding: 0 16px;
    border-radius: 99px;
    background: var(--accent-strong);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    text-decoration: none;
}
.cta:hover {
    background: #a73513;
}
.strip {
    display: grid;
    grid-template-columns: repeat(14, minmax(0, 1fr));
    gap: 6px;
}
.day {
    display: grid;
    justify-items: center;
    gap: 3px;
    min-width: 0;
    padding: 8px 2px 10px;
    border: 1px solid #ece5da;
    border-radius: 10px;
    background: #fff;
    transition:
        transform 0.12s,
        border-color 0.15s;
}
.day:active {
    transform: scale(0.94);
}
.day small {
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.4px;
    text-transform: uppercase;
    color: var(--soft);
}
.day b {
    font-size: 16px;
}
.day.today b {
    color: var(--accent-strong);
}
.day.on {
    border-color: var(--accent-strong);
    box-shadow: 0 0 0 2px #c3441c33;
}
.mark {
    width: 18px;
    height: 4px;
    border-radius: 99px;
    background: transparent;
}
.k-shift .mark {
    background: var(--good);
}
.k-leave .mark {
    background: var(--accent-strong);
}
.k-out .mark {
    background: var(--amber);
}
.k-closed {
    background: repeating-linear-gradient(
        -45deg,
        #efe9df 0 5px,
        #e7e0d4 5px 10px
    );
}
.k-closed .mark {
    background: var(--ink);
}
.day-card {
    margin-top: 14px;
    padding: 14px 16px;
    border-radius: 10px;
    background: #f6f2e9;
}
.day-card h3 {
    margin: 0 0 8px;
}
.closed-line {
    margin-bottom: 8px;
    font-size: 12px;
    font-weight: 800;
}
.sched,
.closed {
    list-style: none;
    margin: 0;
    padding: 0;
    display: grid;
    gap: 10px;
}
.sched li {
    display: grid;
    grid-template-columns: 9px minmax(0, 1fr);
    gap: 10px;
    align-items: start;
}
.sched span {
    display: grid;
    gap: 2px;
}
.sched strong {
    font-size: 13px;
}
.sched small {
    font-size: 11px;
    color: var(--muted);
}
.sched .note {
    font-style: italic;
}
.dot {
    width: 9px;
    height: 9px;
    margin-top: 4px;
    border-radius: 50%;
}
.dot.is-shift {
    background: var(--good);
}
.dot.is-leave {
    background: var(--accent-strong);
}
.dot.is-out {
    background: var(--amber);
}
.closed {
    gap: 6px;
    font-size: 12px;
}
.recent {
    margin-top: 16px;
}
.recent summary {
    cursor: pointer;
    font-size: 12px;
    font-weight: 800;
    color: var(--muted);
    margin-bottom: 10px;
}

.pop-enter-active,
.pop-leave-active {
    transition:
        opacity 0.16s,
        transform 0.16s;
}
.pop-enter-from {
    opacity: 0;
    transform: translateY(4px);
}
.pop-leave-to {
    opacity: 0;
}

/* ── Responsive ── */
@media (max-width: 900px) {
    .pay-grid {
        grid-template-columns: minmax(0, 1fr);
    }
    .strip {
        display: flex;
        overflow-x: auto;
        scroll-snap-type: x proximity;
        margin: 0 -22px;
        padding: 2px 22px 6px;
        scrollbar-width: none;
    }
    .strip::-webkit-scrollbar {
        display: none;
    }
    .day {
        flex: 0 0 54px;
        scroll-snap-align: start;
    }
}
@media (max-width: 640px) {
    .my-page {
        padding: 22px 16px 40px;
    }
    .tabs {
        width: 100%;
    }
    .tabs button {
        flex: 1;
        padding: 0 10px;
    }
    .metrics {
        display: flex;
        overflow-x: auto;
        scroll-snap-type: x mandatory;
        padding-bottom: 4px;
        scrollbar-width: none;
    }
    .metrics::-webkit-scrollbar {
        display: none;
    }
    .metric {
        flex: 0 0 78%;
        scroll-snap-align: start;
    }
    .panel {
        padding: 16px;
    }
    .strip {
        margin: 0 -16px;
        padding: 2px 16px 6px;
    }
    .emp-deck {
        display: flex;
        overflow-x: auto;
        scroll-snap-type: x mandatory;
        margin: 0 -16px;
        padding: 0 16px 4px;
        scrollbar-width: none;
    }
    .emp {
        flex: 0 0 86%;
        scroll-snap-align: start;
    }
    .emp:only-child {
        flex-basis: 100%;
    }
    .slip-row {
        grid-template-columns: minmax(0, 1fr) auto 16px;
        row-gap: 6px;
    }
    .slip-row .chip {
        grid-row: 2;
        grid-column: 1;
        justify-self: start;
    }
    .slip-net {
        grid-row: 1;
        grid-column: 2;
    }
    .chev {
        grid-row: 1;
        grid-column: 3;
    }
    .cta {
        width: 100%;
        justify-content: center;
    }
    .list-head > div:first-child {
        flex-basis: 100%;
    }
}
@media (prefers-reduced-motion: reduce) {
    .pane,
    .bar-fill,
    .tab-live {
        animation: none;
    }
    .split i,
    .progress i {
        transition: none;
    }
}
</style>
