<script setup lang="ts">
import { ChevronRight, RefreshCw } from 'lucide-vue-next';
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
                <button type="submit" :disabled="loading">
                    <RefreshCw :size="14" aria-hidden="true" />Update
                </button>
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
                <div
                    :class="
                        report.totals.net < 0
                            ? 'deficit-card'
                            : report.totals.net > 0
                              ? 'surplus-card'
                              : ''
                    "
                >
                    <dt>Net cash change</dt>
                    <dd :class="report.totals.net < 0 ? 'loss' : ''">
                        {{ money(report.totals.net, true) }}
                    </dd>
                </div>
                <div class="balance-card">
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
                        aria-label="Weekly net cash changes. Exact values are in the weekly breakdown."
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
                        aria-label="Weekly ending balances. Exact values are in the weekly breakdown."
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

            <ul class="mobile-weeks" aria-label="Weekly cash flow breakdown">
                <li v-for="row in rows" :key="row.start">
                    <details>
                        <summary>
                            <span
                                ><strong>{{ label(row) }}</strong
                                ><small v-if="row.partial"
                                    >Partial week</small
                                ></span
                            >
                            <span class="summary-right">
                                <strong
                                    :class="row.net < 0 ? 'loss' : 'gain'"
                                    >{{ money(row.net, true) }}</strong
                                >
                                <small>Net change</small>
                            </span>
                            <ChevronRight
                                :size="16"
                                class="disclosure-icon"
                                aria-hidden="true"
                            />
                            <span class="summary-balance"
                                >Ending balance
                                <strong>{{ money(row.closing) }}</strong></span
                            >
                        </summary>
                        <dl class="mobile-amounts">
                            <dt>Opening balance</dt>
                            <dd>{{ money(row.opening) }}</dd>
                            <dt>Money in</dt>
                            <dd>{{ money(row.money_in) }}</dd>
                            <template v-if="row.income_adjustments"
                                ><dt>Other inflow included</dt>
                                <dd>
                                    {{ money(row.income_adjustments) }}
                                </dd></template
                            >
                            <dt>Money out</dt>
                            <dd>{{ money(row.money_out) }}</dd>
                        </dl>
                    </details>
                </li>
            </ul>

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
/* FinancialPage defines these page-scoped tokens, independent of app dark mode. */
.weekly {
    min-width: 0;
    border: 1px solid var(--line);
    border-radius: 6px;
    background: var(--paper);
    color: var(--ink);
    color-scheme: light;
    padding: 20px;
}
.weekly :focus-visible {
    outline: 2px solid var(--orange-deep);
    outline-offset: 2px;
}
.weekly-head {
    display: flex;
    align-items: flex-end;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px 14px;
    margin-bottom: 16px;
}
.weekly h2 {
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.4px;
}
.weekly-head p:not(.eyebrow),
.range,
.notice {
    font-size: 12px;
    line-height: 1.7;
    color: var(--muted);
}
.eyebrow {
    margin-bottom: 5px;
    font-size: 8px;
    font-weight: 800;
    letter-spacing: 1.6px;
    color: var(--orange-deep);
}
.weekly-filters {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    flex-wrap: wrap;
    max-width: 100%;
}
.weekly-filters label {
    display: grid;
    gap: 4px;
    min-width: 0;
    font-size: 11px;
    font-weight: 700;
    color: var(--muted);
}
.weekly-filters input,
.weekly-filters button {
    border: 1px solid var(--line);
    border-radius: 4px;
    padding: 8px 10px;
    min-height: 42px;
    max-width: 100%;
    color: var(--ink);
    background: var(--cream);
    font-family: inherit;
}
.weekly-filters button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    padding-inline: 16px;
    background: var(--orange-deep);
    border-color: var(--orange-deep);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
}
.weekly-filters button:hover:not(:disabled) {
    background: var(--out);
}
.weekly-filters button:disabled {
    opacity: 0.65;
}
.range,
.notice {
    margin-top: 12px;
}
.notice {
    border: 1px solid var(--line);
    border-inline-start: 3px solid var(--orange);
    border-radius: 4px;
    background: var(--cream);
    padding: 9px 12px;
}
.weekly-cards {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin: 10px 0;
}
.weekly-cards > div {
    min-width: 0;
    border: 1px solid var(--line);
    border-radius: 6px;
    padding: 18px;
    background: var(--paper);
}
.weekly-cards dt {
    font-size: 11px;
    font-weight: 700;
    color: var(--muted);
}
.weekly-cards small {
    display: block;
    font-size: 10px;
    color: var(--muted);
}
.weekly-cards dd {
    margin: 8px 0 4px;
    color: var(--ink);
    font-size: clamp(19px, 2.2vw, 28px);
    line-height: 1.2;
    font-weight: 800;
    letter-spacing: -0.65px;
    overflow-wrap: anywhere;
    font-variant-numeric: tabular-nums;
}
.weekly-cards .balance-card {
    background: var(--ink);
    border-color: var(--ink);
}
.balance-card dt,
.balance-card small {
    color: #c3bfb3;
}
.balance-card dd {
    color: var(--cream);
}
.weekly-cards .surplus-card {
    background: #eef4ea;
    border-color: #b9cfae;
}
.weekly-cards .deficit-card {
    background: #fbe9e4;
    border-color: #edc4b7;
}
.surplus-card dd,
.gain {
    color: var(--in);
}
.weekly .loss {
    color: var(--out);
}
.weekly-charts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 420px), 1fr));
    gap: 12px;
    margin: 16px 0;
}
.weekly-charts figure {
    min-width: 0;
    border: 1px solid var(--line);
    border-radius: 6px;
    background: var(--paper);
    padding: 12px;
}
.weekly-charts figcaption {
    font-size: 14px;
    font-weight: 800;
}
.weekly-charts small,
td small,
th small,
.mobile-weeks small {
    display: block;
    color: var(--muted);
    font-weight: 400;
    font-size: 11px;
}
.weekly svg {
    height: auto;
}
.weekly-charts svg {
    width: 100%;
}
.axis,
.baseline {
    stroke: var(--muted);
    stroke-width: 1;
}
.gridline {
    stroke: var(--line-soft);
}
.baseline {
    stroke-dasharray: 5 4;
}
.tick {
    fill: var(--muted);
    font-size: 13px;
}
.positive-bar {
    fill: var(--in);
}
.negative-bar {
    fill: var(--out);
}
.balance-dot {
    fill: var(--orange-deep);
}
.balance-line {
    fill: none;
    stroke: var(--orange-deep);
    stroke-width: 2.5;
}
.table-scroll {
    overflow-x: auto;
    margin-top: 12px;
}
table {
    border-collapse: collapse;
    width: 100%;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
}
th,
td {
    border-bottom: 1px solid var(--line-soft);
    padding: 10px;
    text-align: right;
    white-space: nowrap;
}
th:first-child {
    text-align: left;
}
thead {
    background: var(--cream);
    font-size: 11px;
    color: var(--muted);
}
tbody tr:hover {
    background: var(--cream);
}
.mobile-weeks {
    display: none;
}
@media (max-width: 767px) {
    .table-scroll {
        display: none;
    }
    .mobile-weeks {
        display: block;
        margin-top: 14px;
        list-style: none;
        padding: 0;
    }
    .mobile-weeks li {
        border-top: 1px solid var(--line-soft);
    }
    .mobile-weeks summary {
        cursor: pointer;
        display: grid;
        grid-template-columns: 1fr auto auto;
        gap: 4px 8px;
        align-items: start;
        padding: 11px 2px;
        list-style: none;
        font-size: 13px;
    }
    .mobile-weeks summary::-webkit-details-marker {
        display: none;
    }
    .summary-right {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }
    .disclosure-icon {
        color: var(--orange-deep);
    }
    details[open] .disclosure-icon {
        transform: rotate(90deg);
    }
    .summary-balance {
        grid-column: 1 / -1;
        font-size: 11px;
        color: var(--muted);
    }
    .summary-balance strong {
        color: var(--ink);
    }
    .mobile-amounts {
        display: grid;
        grid-template-columns: 1fr auto;
        gap: 6px 12px;
        border-radius: 4px;
        background: var(--cream);
        margin: 0 0 10px;
        padding: 8px;
        font-size: 12px;
    }
    .mobile-amounts dd {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }
    .mobile-amounts dt {
        color: var(--muted);
    }
}
@media (max-width: 540px) {
    .weekly {
        padding: 16px;
    }
    .weekly-cards {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
    }
    .weekly-cards > div {
        padding: 12px;
    }
    .weekly-cards > div:last-child {
        grid-column: 1 / -1;
    }
    .weekly-filters {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }
    .weekly-filters input {
        min-width: 0;
        width: 100%;
    }
    .weekly-filters button {
        grid-column: 1 / -1;
    }
    .weekly-charts figure {
        padding: 8px;
    }
}
</style>
