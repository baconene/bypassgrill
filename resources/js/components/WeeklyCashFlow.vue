<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import api from '@/utils/api';

interface Amounts {
    opening: number;
    closing: number;
    net: number;
    money_in: number;
    money_out: number;
    customer_payments: number;
    income_adjustments: number;
    flagged_adjustments: number;
}
interface Week extends Amounts {
    start: string;
    end: string;
    partial: boolean;
}
interface CashFlow {
    rows: Week[];
    totals: Amounts;
}

const props = defineProps<{
    includeAssetDeductions: boolean;
    refreshVersion: number;
}>();
const manilaDate = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Manila',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
}).format(new Date());
const date = (value: string) => new Date(value + 'T00:00:00Z');
const moveDate = (value: string, offset: number) => {
    const day = date(value);
    day.setUTCDate(day.getUTCDate() + offset);
    return day.toISOString().slice(0, 10);
};
const end = ref(manilaDate);
const start = ref(moveDate(end.value, -69));
const range = ref({ start: start.value, end: end.value });
const report = ref<CashFlow | null>(null);
const loading = ref(false);
const error = ref('');
let pending: AbortController | undefined;

async function load() {
    pending?.abort();
    const request = new AbortController();
    pending = request;
    loading.value = true;
    error.value = '';
    report.value = null;
    try {
        const response = await api.get<CashFlow>(
            '/api/v1/financial-transactions/weekly-cash-flow',
            {
                params: {
                    start_date: range.value.start,
                    end_date: range.value.end,
                    include_asset_deductions: props.includeAssetDeductions,
                },
                signal: request.signal,
            },
        );
        if (!request.signal.aborted) report.value = response.data;
    } catch (cause) {
        if (!request.signal.aborted) {
            error.value =
                (cause as { response?: { data?: { message?: string } } })
                    .response?.data?.message ??
                'Weekly cash flow could not load. Try again.';
        }
    } finally {
        if (!request.signal.aborted) loading.value = false;
    }
}
function apply() {
    range.value = { start: start.value, end: end.value };
    void load();
}

onMounted(load);
onBeforeUnmount(() => pending?.abort());
watch(() => [props.includeAssetDeductions, props.refreshVersion], load);

const currency = new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
});
const money = (n: number, signed = false) =>
    (n < 0 ? '−' : signed && n > 0 ? '+' : '') + currency.format(Math.abs(n));
const shortDate = new Intl.DateTimeFormat('en-PH', {
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
});
const fullDate = new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});
const label = (row: Week) =>
    `${shortDate.format(date(row.start))}–${shortDate.format(date(row.end))}`;
const rows = computed(() => report.value?.rows ?? []);
const complete = computed(() => rows.value.filter((row) => !row.partial));
const average = computed(() =>
    complete.value.length
        ? complete.value.reduce((total, row) => total + row.net, 0) /
          complete.value.length
        : null,
);

const compact = new Intl.NumberFormat('en-PH', {
    notation: 'compact',
    maximumFractionDigits: 1,
});
const axisMoney = (n: number) =>
    (n < 0 ? '−' : '') + '₱' + compact.format(Math.abs(n));
const step = computed(() => 522 / Math.max(1, rows.value.length));
const x = (i: number) => 68 + (i + 0.5) * step.value;
const thickness = computed(() => Math.min(38, step.value * 0.68));
const maxNet = computed(() =>
    Math.max(1, ...rows.value.map((row) => Math.abs(row.net))),
);
const height = (n: number) => (Math.abs(n) / maxNet.value) * 64;
const bounds = computed(() => {
    const points = [
        report.value?.totals.opening ?? 0,
        ...rows.value.map((row) => row.closing),
    ];
    return { min: Math.min(...points), max: Math.max(...points) };
});
const y = (amount: number) =>
    143 -
    ((amount - bounds.value.min) /
        Math.max(1, bounds.value.max - bounds.value.min)) *
        126;
const balanceTicks = computed(() =>
    bounds.value.max === bounds.value.min
        ? [bounds.value.min]
        : [
              bounds.value.max,
              (bounds.value.max + bounds.value.min) / 2,
              bounds.value.min,
          ],
);
const line = computed(() =>
    rows.value.map((row, i) => `${x(i)},${y(row.closing)}`).join(' '),
);
const showLabel = (i: number) =>
    i === 0 ||
    i === rows.value.length - 1 ||
    (rows.value.length <= 12 && i % 2 === 0);
</script>

<template>
    <section class="weekly" aria-labelledby="weekly-cash-heading">
        <header class="weekly-head">
            <div>
                <p class="eyebrow">CASH LEDGER · MONDAY TO SUNDAY</p>
                <h2 id="weekly-cash-heading">Weekly cash flow</h2>
                <p>
                    See how much the balance rose or fell, and what carried into
                    the next week.
                </p>
            </div>
            <form
                class="weekly-filters"
                aria-label="Weekly cash flow dates"
                @submit.prevent="apply"
            >
                <label
                    >From
                    <input v-model="start" type="date" :max="end" required
                /></label>
                <label
                    >To
                    <input
                        v-model="end"
                        type="date"
                        :min="start"
                        :max="manilaDate"
                        required
                /></label>
                <button type="submit" :disabled="loading">Update</button>
            </form>
        </header>

        <p v-if="loading" class="notice" role="status">
            Loading weekly cash flow…
        </p>
        <p v-else-if="error" class="notice" role="alert">{{ error }}</p>
        <template v-else-if="report">
            <p class="range">
                {{ fullDate.format(date(range.start)) }} to
                {{ fullDate.format(date(range.end)) }}
            </p>
            <dl class="weekly-cards">
                <div>
                    <dt>Net cash change</dt>
                    <dd :class="report.totals.net < 0 ? 'loss' : ''">
                        {{ money(report.totals.net, true) }}
                    </dd>
                </div>
                <div>
                    <dt>Ending balance</dt>
                    <dd>{{ money(report.totals.closing) }}</dd>
                    <small>From {{ money(report.totals.opening) }}</small>
                </div>
                <div>
                    <dt>Average per full week</dt>
                    <dd>{{ average === null ? '—' : money(average, true) }}</dd>
                    <small>{{ complete.length }} complete weeks</small>
                </div>
            </dl>

            <div class="weekly-charts">
                <figure>
                    <figcaption>
                        Added / used each week
                        <small>Above zero: added · Below zero: used</small>
                    </figcaption>
                    <svg
                        viewBox="0 0 624 176"
                        role="img"
                        aria-label="Weekly net cash changes. Exact values are in the weekly table."
                    >
                        <g v-for="tick in [maxNet, 0, -maxNet]" :key="tick">
                            <line
                                :class="tick === 0 ? 'axis' : 'gridline'"
                                x1="64"
                                x2="596"
                                :y1="80 - (tick / maxNet) * 64"
                                :y2="80 - (tick / maxNet) * 64"
                            />
                            <text
                                class="tick"
                                x="58"
                                :y="84 - (tick / maxNet) * 64"
                                text-anchor="end"
                            >
                                {{ tick === 0 ? '0' : axisMoney(tick) }}
                            </text>
                        </g>
                        <g v-for="(row, i) in rows" :key="row.start">
                            <rect
                                :x="x(i) - thickness / 2"
                                :y="row.net >= 0 ? 80 - height(row.net) : 80"
                                :width="thickness"
                                :height="height(row.net)"
                                :class="
                                    row.net < 0
                                        ? 'negative-bar'
                                        : 'positive-bar'
                                "
                            >
                                <title>
                                    {{ label(row) }}: {{ money(row.net, true) }}
                                </title>
                            </rect>
                            <text
                                v-if="showLabel(i)"
                                class="tick"
                                :x="x(i)"
                                y="166"
                                text-anchor="middle"
                            >
                                {{ shortDate.format(date(row.start)) }}
                            </text>
                        </g>
                    </svg>
                </figure>
                <figure>
                    <figcaption>
                        Ending balance
                        <small
                            >Dashed line: starting balance
                            {{ money(report.totals.opening) }}</small
                        >
                    </figcaption>
                    <svg
                        viewBox="0 0 624 176"
                        role="img"
                        aria-label="Weekly ending balances. Exact values are in the weekly table."
                    >
                        <g v-for="tick in balanceTicks" :key="tick">
                            <line
                                class="gridline"
                                x1="64"
                                x2="596"
                                :y1="y(tick)"
                                :y2="y(tick)"
                            />
                            <text
                                class="tick"
                                x="58"
                                :y="y(tick) + 4"
                                text-anchor="end"
                            >
                                {{ axisMoney(tick) }}
                            </text>
                        </g>
                        <line
                            class="baseline"
                            x1="64"
                            :y1="y(report.totals.opening)"
                            x2="596"
                            :y2="y(report.totals.opening)"
                        />
                        <polyline
                            v-if="rows.length > 1"
                            class="balance-line"
                            :points="line"
                        />
                        <g v-for="(row, i) in rows" :key="row.start">
                            <circle
                                class="balance-dot"
                                :cx="x(i)"
                                :cy="y(row.closing)"
                                r="3.5"
                            >
                                <title>
                                    {{ label(row) }}: {{ money(row.closing) }}
                                </title>
                            </circle>
                            <text
                                v-if="showLabel(i)"
                                class="tick"
                                :x="x(i)"
                                y="166"
                                text-anchor="middle"
                            >
                                {{ shortDate.format(date(row.start)) }}
                            </text>
                        </g>
                    </svg>
                </figure>
            </div>

            <dl class="weekly-cards totals">
                <div>
                    <dt>Money in</dt>
                    <dd>{{ money(report.totals.money_in) }}</dd>
                    <small
                        >{{ money(report.totals.customer_payments) }} customer
                        payments</small
                    >
                </div>
                <div>
                    <dt>Money out</dt>
                    <dd>{{ money(report.totals.money_out) }}</dd>
                </div>
                <div>
                    <dt>Other inflow</dt>
                    <dd>{{ money(report.totals.income_adjustments) }}</dd>
                    <small>Ledger adjustments, not customer sales</small>
                </div>
            </dl>

            <div
                class="table-scroll"
                role="region"
                aria-label="Weekly cash flow table"
                tabindex="0"
            >
                <table>
                    <thead>
                        <tr>
                            <th scope="col">Week</th>
                            <th scope="col">Opening</th>
                            <th scope="col">Money in</th>
                            <th scope="col">Money out</th>
                            <th scope="col">Net change</th>
                            <th scope="col">Ending balance</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.start">
                            <th scope="row">
                                {{ label(row) }}
                                <small v-if="row.partial">Partial</small>
                            </th>
                            <td>{{ money(row.opening) }}</td>
                            <td>
                                {{ money(row.money_in)
                                }}<small v-if="row.income_adjustments"
                                    >{{ money(row.income_adjustments) }} other
                                    inflow</small
                                >
                            </td>
                            <td>{{ money(row.money_out) }}</td>
                            <td :class="row.net < 0 ? 'loss' : 'gain'">
                                {{ money(row.net, true) }}
                            </td>
                            <td>{{ money(row.closing) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <p v-if="report.totals.flagged_adjustments > 0" class="notice">
                {{ money(report.totals.flagged_adjustments) }} of recorded
                adjustments look like transfers. They remain in the balance as
                booked and are not customer sales. Review both sides before
                reclassifying.
            </p>
            <p class="range">
                Ledger cash movement, not profit or savings. Rent, debt and
                stock purchases count when recorded; recipe costs are not
                deducted again.
            </p>
        </template>
    </section>
</template>

<style scoped>
.weekly {
    border: 1px solid var(--border);
    border-radius: 1rem;
    background: var(--card);
    padding: clamp(0.85rem, 2vw, 1.4rem);
    min-width: 0;
}
.weekly-head {
    display: flex;
    align-items: flex-end;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 1rem;
}
.weekly h2 {
    font-size: 1.4rem;
    font-weight: 720;
    margin: 0.2rem 0;
}
.weekly p,
.weekly small,
.weekly dt {
    color: var(--muted-foreground);
}
.eyebrow {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.1em;
}
.weekly-filters {
    display: flex;
    align-items: flex-end;
    gap: 0.5rem;
    flex-wrap: wrap;
}
.weekly-filters label {
    display: grid;
    gap: 0.2rem;
    font-size: 0.82rem;
    font-weight: 600;
}
.weekly-filters input,
.weekly-filters button {
    border: 1px solid var(--border);
    border-radius: 0.4rem;
    padding: 0.4rem 0.55rem;
    min-height: 2.4rem;
}
.weekly-filters button {
    background: var(--primary);
    color: var(--primary-foreground);
    font-weight: 650;
}
.weekly-filters button:disabled {
    opacity: 0.65;
}
.range,
.notice {
    margin-top: 0.9rem;
    font-size: 0.86rem;
}
.notice {
    border-inline-start: 3px solid currentColor;
    background: var(--muted);
    padding: 0.55rem 0.7rem;
}
.weekly-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 150px), 1fr));
    gap: 0.65rem;
    margin: 0.7rem 0;
}
.weekly-cards > div {
    min-width: 0;
    background: var(--muted);
    border-radius: 0.6rem;
    padding: 0.65rem 0.75rem;
}
.weekly-cards dt,
.weekly-cards small {
    font-size: 0.8rem;
}
.weekly-cards dd {
    font-size: clamp(1.15rem, 2.1vw, 1.65rem);
    font-weight: 720;
    font-variant-numeric: tabular-nums;
}
.weekly-charts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr));
    gap: 1rem;
    margin: 1.1rem 0;
}
.weekly-charts figure {
    min-width: 0;
    border: 1px solid var(--border);
    border-radius: 0.65rem;
    padding: 0.65rem;
}
.weekly-charts figcaption {
    font-weight: 700;
}
.weekly-charts small,
td small,
th small {
    display: block;
    font-weight: 400;
    font-size: 0.78rem;
}
.weekly svg {
    width: 100%;
    height: auto;
}
.axis,
.baseline {
    stroke: var(--muted-foreground);
    stroke-width: 1;
}
.gridline {
    stroke: var(--border);
}
.baseline {
    stroke-dasharray: 5 4;
}
.tick {
    fill: var(--muted-foreground);
    font-size: 12px;
}
.positive-bar,
.balance-dot {
    fill: #3b82f6;
}
.negative-bar {
    fill: #ef4444;
}
.balance-line {
    fill: none;
    stroke: #3b82f6;
    stroke-width: 2.5;
}
.loss {
    color: var(--destructive);
}
.gain {
    color: var(--foreground);
}
.table-scroll {
    overflow-x: auto;
    margin-top: 0.8rem;
}
table {
    border-collapse: collapse;
    width: 100%;
    font-size: 0.875rem;
    font-variant-numeric: tabular-nums;
}
th,
td {
    border-bottom: 1px solid var(--border);
    padding: 0.5rem;
    text-align: right;
    white-space: nowrap;
}
th:first-child {
    text-align: left;
}
thead {
    background: var(--muted);
}
</style>
