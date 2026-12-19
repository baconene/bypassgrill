<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { CalendarClock, ChevronDown, IdCard, Wallet } from 'lucide-vue-next';
import { computed, ref } from 'vue';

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
    start_date: string;
    end_date: string;
    start_time: string | null;
    end_time: string | null;
    note: string | null;
}

const props = defineProps<{
    employees: Employee[];
    payroll: Payroll[];
    totals: { year_net_paid: number; pending_net: number; last_paid: string | null };
    schedule: ScheduleEntry[];
    closedDays: { date: string; note: string | null }[];
}>();

const money = (v: number) =>
    '₱' +
    (v || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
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
const fmtTime = (t: string | null) => {
    if (!t) {
        return '';
    }

    const [h, m] = t.split(':').map(Number);

    return `${h % 12 || 12}${m ? `:${String(m).padStart(2, '0')}` : ''} ${h < 12 ? 'AM' : 'PM'}`;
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
const scheduleLabel: Record<ScheduleEntry['type'], string> = {
    leave: 'Leave',
    out: 'Out',
    shift: 'Working',
};

const year = new Date().getFullYear();
const today = new Date().toISOString().slice(0, 10);
const multiple = computed(() => props.employees.length > 1);
const openId = ref<number | null>(props.payroll[0]?.id ?? null);

const upcoming = computed(() =>
    props.schedule.filter((e) => e.end_date >= today),
);
const recent = computed(() =>
    props.schedule.filter((e) => e.end_date < today).reverse(),
);
const nextShift = computed(() =>
    upcoming.value.find((e) => e.type === 'shift'),
);
const when = (e: ScheduleEntry) =>
    (e.start_date === e.end_date
        ? fmtShort(e.start_date)
        : `${fmtShort(e.start_date)} – ${fmtShort(e.end_date)}`) +
    (e.start_time
        ? ` · ${fmtTime(e.start_time)} – ${fmtTime(e.end_time)}`
        : ' · All day');
</script>

<template>
    <Head title="My Pay & Schedule" />

    <div class="my-page">
        <header class="heading">
            <p class="eyebrow">
                <IdCard :size="14" aria-hidden="true" /> BYPASS GRILL / MY
                PAY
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
            <!-- ── Summary ────────────────────────────────────────── -->
            <section class="metrics" aria-label="Pay summary">
                <article class="metric featured">
                    <p>Net pay received in {{ year }}</p>
                    <strong>{{ money(totals.year_net_paid) }}</strong>
                    <span>{{
                        totals.last_paid
                            ? `Last paid ${fmtDate(totals.last_paid)}`
                            : 'No payouts yet'
                    }}</span>
                </article>
                <article class="metric">
                    <p>Not yet released</p>
                    <strong>{{ money(totals.pending_net) }}</strong>
                    <span>Pending or approved payslips</span>
                </article>
                <article class="metric">
                    <p>Next shift</p>
                    <strong class="small">{{
                        nextShift ? fmtShort(nextShift.start_date) : '—'
                    }}</strong>
                    <span>{{
                        nextShift
                            ? `${fmtTime(nextShift.start_time)} – ${fmtTime(nextShift.end_time)}`
                            : 'None plotted yet'
                    }}</span>
                </article>
            </section>

            <!-- ── Employment ─────────────────────────────────────── -->
            <section class="panel" aria-labelledby="emp-title">
                <p class="eyebrow">SALARY DETAILS</p>
                <h2 id="emp-title">
                    {{ multiple ? 'Your employee records' : 'Your employee record' }}
                </h2>
                <div class="emp-grid">
                    <article
                        v-for="e in employees"
                        :key="e.id"
                        class="emp"
                        :class="{ inactive: !e.is_active }"
                    >
                        <div class="emp-head">
                            <strong>{{ e.position ?? e.name }}</strong>
                            <span class="chip" :class="e.is_active ? 'chip-ok' : ''">{{
                                e.is_active ? 'Active' : 'Inactive'
                            }}</span>
                        </div>
                        <p class="rate">
                            {{ money(e.base_rate) }}
                            <small>{{ rateLabel[e.salary_type] }}</small>
                        </p>
                        <dl>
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
                    </article>
                </div>
            </section>

            <div class="columns">
                <!-- ── Payslips ───────────────────────────────────── -->
                <section class="panel" aria-labelledby="pay-title">
                    <p class="eyebrow"><Wallet :size="12" aria-hidden="true" /> PAYSLIPS</p>
                    <h2 id="pay-title">Payroll history</h2>
                    <p v-if="!payroll.length" class="muted">
                        No payroll has been recorded for you yet.
                    </p>
                    <ul v-else class="slips">
                        <li v-for="r in payroll" :key="r.id" :class="{ open: openId === r.id }">
                            <button
                                type="button"
                                class="slip-row"
                                :aria-expanded="openId === r.id"
                                @click="openId = openId === r.id ? null : r.id"
                            >
                                <span class="slip-main">
                                    <strong
                                        >{{ fmtDate(r.period_start) }} –
                                        {{ fmtDate(r.period_end) }}</strong
                                    >
                                    <small
                                        >{{ multiple ? `${r.position ?? r.employee_name} · ` : '' }}{{
                                            r.days_worked
                                        }}
                                        day{{ r.days_worked === 1 ? '' : 's' }}
                                        worked</small
                                    >
                                </span>
                                <span class="chip" :class="`chip-${r.status}`">{{
                                    statusLabel[r.status]
                                }}</span>
                                <span class="slip-net">{{ money(r.net_pay) }}</span>
                                <ChevronDown :size="16" class="chev" aria-hidden="true" />
                            </button>
                            <dl v-if="openId === r.id" class="slip-detail">
                                <div>
                                    <dt>Gross pay</dt>
                                    <dd>{{ money(r.gross_pay) }}</dd>
                                </div>
                                <div>
                                    <dt>Deductions</dt>
                                    <dd>− {{ money(r.deductions) }}</dd>
                                </div>
                                <div class="total">
                                    <dt>Net pay</dt>
                                    <dd>{{ money(r.net_pay) }}</dd>
                                </div>
                                <div v-if="r.paid_at">
                                    <dt>Paid on</dt>
                                    <dd>{{ fmtDate(r.paid_at) }}</dd>
                                </div>
                                <p v-if="r.notes" class="slip-note">{{ r.notes }}</p>
                            </dl>
                        </li>
                    </ul>
                </section>

                <!-- ── Schedule ───────────────────────────────────── -->
                <section class="panel" aria-labelledby="sched-title">
                    <p class="eyebrow">
                        <CalendarClock :size="12" aria-hidden="true" /> NEXT 60 DAYS
                    </p>
                    <h2 id="sched-title">My schedule</h2>
                    <ul v-if="upcoming.length" class="sched">
                        <li v-for="e in upcoming" :key="e.id">
                            <i class="dot" :class="`is-${e.type}`" aria-hidden="true" />
                            <span>
                                <strong>{{ scheduleLabel[e.type] }}</strong>
                                <small>{{ when(e) }}</small>
                                <small v-if="e.note" class="note">{{ e.note }}</small>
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
                                <i class="dot" :class="`is-${e.type}`" aria-hidden="true" />
                                <span>
                                    <strong>{{ scheduleLabel[e.type] }}</strong>
                                    <small>{{ when(e) }}</small>
                                </span>
                            </li>
                        </ul>
                    </details>

                    <Link href="/schedule" class="text-link">Plot leave or time out</Link>
                </section>
            </div>
        </template>
    </div>
</template>

<style scoped>
.my-page {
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
:focus-visible {
    outline: 2px solid #c3441c;
    outline-offset: 2px;
}
.heading {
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
    color: #ad3b19;
}
.intro,
.muted {
    font-size: 13px;
    line-height: 1.6;
    color: #68665f;
}
.panel {
    background: #fffcf6;
    border: 1px solid #ded7cb;
    border-radius: 6px;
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
    color: #ad3b19;
}
.empty h2 {
    margin: 0;
    color: #24231e;
}
.empty p {
    font-size: 13px;
    color: #68665f;
    max-width: 560px;
    line-height: 1.6;
}
.text-link {
    display: inline-block;
    margin-top: 14px;
    font-size: 12px;
    font-weight: 800;
    color: #ad3b19;
    text-decoration: none;
}
.text-link:hover {
    text-decoration: underline;
}
.metrics {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 18px;
}
.metric {
    background: #fffcf6;
    border: 1px solid #ded7cb;
    border-radius: 5px;
    padding: 20px;
    min-width: 0;
}
.metric.featured {
    background: #f2e5d8;
    border-color: #e4c4ab;
}
.metric p {
    font-size: 11px;
    font-weight: 700;
    color: #68665f;
}
.metric strong {
    display: block;
    margin: 10px 0 6px;
    font-size: clamp(22px, 2.4vw, 30px);
    letter-spacing: -1px;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}
.metric.featured strong {
    color: #ad3b19;
}
.metric strong.small {
    font-size: clamp(18px, 2vw, 24px);
}
.metric span {
    font-size: 11px;
    color: #777268;
}
.emp-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 12px;
}
.emp {
    border: 1px solid #ece5da;
    border-radius: 6px;
    padding: 16px;
    background: #fff;
}
.emp.inactive {
    opacity: 0.6;
}
.emp-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
}
.emp-head strong {
    font-size: 15px;
}
.rate {
    margin: 10px 0 12px;
    font-size: 24px;
    font-weight: 850;
    letter-spacing: -0.8px;
    font-variant-numeric: tabular-nums;
}
.rate small {
    font-size: 12px;
    font-weight: 600;
    color: #777268;
    letter-spacing: 0;
}
dl {
    margin: 0;
    display: grid;
    gap: 6px;
}
dl div {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    font-size: 12px;
}
dt {
    color: #777268;
}
dd {
    margin: 0;
    font-weight: 700;
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.chip {
    display: inline-block;
    border-radius: 3px;
    padding: 3px 7px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
    white-space: nowrap;
    background: #ece5da;
    color: #68665f;
}
.chip-ok,
.chip-paid {
    background: #e7f1e2;
    color: #2b4e1f;
}
.chip-pending {
    background: #fbf1d8;
    color: #6e5210;
}
.chip-approved {
    background: #e4ecf7;
    color: #24446e;
}
.columns {
    display: grid;
    grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr);
    gap: 18px;
    margin-top: 18px;
    align-items: start;
}
.slips {
    list-style: none;
    margin: 0;
    padding: 0;
    border-top: 1px solid #ece5da;
}
.slips li {
    border-bottom: 1px solid #ece5da;
}
.slip-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto 16px;
    align-items: center;
    gap: 12px;
    width: 100%;
    min-height: 56px;
    padding: 10px 4px;
    border: 0;
    background: transparent;
    text-align: left;
}
.slip-row:hover {
    background: #f9f4ec;
}
.slip-main {
    display: flex;
    flex-direction: column;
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
    font-size: 15px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.chev {
    color: #777268;
    transition: transform 0.2s;
}
.open .chev {
    transform: rotate(180deg);
}
.slip-detail {
    padding: 4px 24px 14px 4px;
}
.slip-detail .total {
    border-top: 1px solid #ece5da;
    padding-top: 6px;
    font-size: 13px;
}
.slip-note {
    font-size: 11px;
    font-style: italic;
    color: #68665f;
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
}
.sched span {
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.sched strong {
    font-size: 13px;
}
.sched small {
    font-size: 11px;
    color: #68665f;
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
.dot.is-leave {
    background: #c3441c;
}
.dot.is-out {
    background: #d6a531;
}
.dot.is-shift {
    background: #376229;
}
.closed li {
    font-size: 12px;
    color: #68665f;
}
.closed strong {
    color: #24231e;
}
.recent {
    margin-top: 16px;
    font-size: 12px;
}
.recent summary {
    cursor: pointer;
    font-weight: 700;
    color: #68665f;
    margin-bottom: 10px;
}

@media (max-width: 900px) {
    .columns {
        grid-template-columns: 1fr;
    }
}
@media (max-width: 640px) {
    .metrics {
        grid-template-columns: 1fr;
    }
    .panel {
        padding: 16px;
    }
    .slip-row {
        grid-template-columns: minmax(0, 1fr) auto 16px;
    }
    .slip-row .chip {
        grid-column: 1;
        grid-row: 2;
        justify-self: start;
    }
    .slip-net {
        grid-row: 1 / span 2;
        grid-column: 2;
    }
    .chev {
        grid-row: 1 / span 2;
        grid-column: 3;
    }
}
</style>
