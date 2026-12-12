<script setup lang="ts">
import type { ApexOptions } from 'apexcharts';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import VueApexCharts from 'vue3-apexcharts';
import BillPaymentTenderDialog from '@/components/BillPaymentTenderDialog.vue';
import api from '@/utils/api';
import {
    allocation,
    addDays,
    cents,
    csv,
    money,
    monthAt,
    outstanding,
    scheduled,
    statusOf,
    within,
} from '@/utils/billForecast';
import type { BillPayment } from '@/utils/billForecast';
const billTenderDialog = ref<InstanceType<typeof BillPaymentTenderDialog> | null>(null);

const props = defineProps<{ revision: unknown }>();
const emit = defineEmits<{ changed: []; filter: [ids: number[] | null] }>();
interface Report {
    today: string;
    timezone: string;
    end_date: string;
    entries: BillPayment[];
    categories: string[];
}
const report = ref<Report | null>(null);
const months = ref(6);
const busy = ref(false);
const error = ref('');
const view = ref('overview');
const search = ref('');
const visibleCount = ref(12);
watch([view, search], () => {
    visibleCount.value = 12;
});
const from = ref('');
const to = ref('');
const categories = ref<string[]>([]);
const status = ref('all');
const usage = ref('all');
const certainty = ref('all');
const business = ref(false);
const selected = ref<number[]>([]);
const categoryName = ref('');
const renameFrom = ref('');
const saving = ref(false);
const editing = ref<number | null>(null);
const classification = ref({
    usage: '',
    business_percentage: '' as string | number,
    payment_type: 'fixed',
    is_estimated: false,
});
let requestId = 0;
let initialized = false;
async function load() {
    const id = ++requestId;
    busy.value = true;
    error.value = '';

    try {
        const { data } = await api.get('/api/v1/bills/dashboard', {
            params: { months: months.value },
        });

        if (id !== requestId) {
            return;
        }

        report.value = data;

        if (!initialized) {
            from.value = data.today.slice(0, 7) + '-01';
            to.value = data.end_date;
            initialized = true;
        }
    } catch {
        if (id === requestId) {
            error.value =
                'Could not load the bills forecast. Retry to see current amounts.';
        }
    } finally {
        if (id === requestId) {
            busy.value = false;
        }
    }
}
watch(() => props.revision, load, { immediate: true, deep: true });
watch(months, async () => {
    const previous = report.value?.end_date;
    await load();

    if (to.value === previous) {
        to.value = report.value?.end_date ?? '';
    }
});
const today = computed(() => report.value?.today ?? '');
const month = computed(() => today.value.slice(0, 7));
const invalidRange = computed(
    () => !!from.value && !!to.value && from.value > to.value,
);
const amount = (r: BillPayment) => allocation(r, business.value);
const sum = (rows: BillPayment[]) =>
    rows.reduce((s, r) => s + (amount(r) ?? 0), 0);
const unresolved = (rows: BillPayment[]) =>
    rows
        .filter((r) => amount(r) === null)
        .reduce((s, r) => s + cents(r.amount), 0);
const displayAmount = (r: BillPayment) =>
    amount(r) === null
        ? 'Unresolved ' + money(cents(r.amount))
        : money(amount(r)!);
const base = computed(() =>
    (report.value?.entries ?? []).filter(
        (r) =>
            (!categories.value.length ||
                categories.value.includes(r.category)) &&
            (usage.value === 'all' ||
                (usage.value === 'unclassified'
                    ? !r.usage
                    : r.usage === usage.value)) &&
            (certainty.value === 'all' ||
                r.is_estimated === (certainty.value === 'estimated')) &&
            (status.value === 'all' ||
                (status.value === 'unpaid'
                    ? !r.paid_at
                    : statusOf(r, today.value) === status.value)),
    ),
);
const details = computed(() =>
    invalidRange.value
        ? []
        : base.value.filter((r) => within(r.due_date, from.value, to.value)),
);
watch(details, (rows) =>
    emit(
        'filter',
        !from.value &&
            !to.value &&
            !categories.value.length &&
            status.value === 'all' &&
            usage.value === 'all' &&
            certainty.value === 'all'
            ? null
            : [...new Set(rows.map((r) => r.bill_id))],
    ),
);
const searchedDetails = computed(() =>
    details.value.filter((r) =>
        (r.name + ' ' + r.category)
            .toLowerCase()
            .includes(search.value.toLowerCase()),
    ),
);
watch(details, () => {
    visibleCount.value = 12;
});
const monthKeys = computed(() =>
    today.value
        ? Array.from({ length: months.value }, (_, i) =>
              monthAt(today.value, i),
          )
        : [],
);
const nextMonth = computed(() => (today.value ? monthAt(today.value, 1) : ''));
const plans = computed(() => {
    const groups = new Map<number, BillPayment[]>();

    for (const r of base.value.filter((r) => r.installment_id !== null)) {
        groups.set(r.bill_id, [...(groups.get(r.bill_id) ?? []), r]);
    }

    return [...groups.values()]
        .map((rows) => {
            const all = (report.value?.entries ?? []).filter(
                (r) => r.bill_id === rows[0].bill_id,
            );
            const remaining = rows.filter((r) => !r.paid_at);
            const final = all
                .map((r) => r.due_date)
                .sort()
                .at(-1)!;

            return {
                id: rows[0].bill_id,
                name: rows[0].name,
                remaining,
                final,
                monthly: rows[0].frequency === 'monthly',
                ending: final.slice(0, 7),
            };
        })
        .filter((p) => p.remaining.length)
        .sort((a, b) => a.final.localeCompare(b.final));
});
const cards = computed(() => {
    if (!today.value) {
        return [];
    }

    return [
        {
            title: 'Overdue unpaid',
            note: `Due before ${today.value}`,
            rows: base.value.filter(
                (r) => statusOf(r, today.value) === 'overdue',
            ),
        },
        {
            title: 'Due in the next 7 days',
            note: `${today.value} – ${addDays(today.value, 6)}`,
            rows: base.value.filter(
                (r) =>
                    !r.paid_at &&
                    within(r.due_date, today.value, addDays(today.value, 6)),
            ),
        },
        {
            title: 'Unpaid this calendar month',
            note: `${month.value} · includes overdue in this month`,
            rows: base.value.filter(
                (r) => !r.paid_at && r.due_date.startsWith(month.value),
            ),
        },
        {
            title: 'Installment outstanding',
            note: 'All unpaid installments, including overdue',
            rows: base.value.filter(
                (r) => r.installment_id !== null && !r.paid_at,
            ),
        },
        {
            title: 'Monthly commitments ending',
            note: `Final due in ${month.value} · freed from ${nextMonth.value}`,
            rows: base.value.filter(
                (r) =>
                    r.frequency === 'monthly' &&
                    r.number === r.count &&
                    r.installment_id !== null &&
                    r.due_date.startsWith(month.value),
            ),
        },
    ];
});
const types = [
    { key: 'installment', label: 'Installment purchases', color: '#c2410c' },
    { key: 'fixed', label: 'Fixed recurring bills', color: '#1d4ed8' },
    { key: 'variable', label: 'Variable operating expenses', color: '#0f766e' },
    { key: 'planned', label: 'Planned purchases', color: '#7e22ce' },
];
const palette = [
    '#c2410c',
    '#1d4ed8',
    '#0f766e',
    '#7e22ce',
    '#be123c',
    '#0369a1',
    '#4d7c0f',
    '#a16207',
];
const lighten = (hex: string) =>
    '#' +
    [1, 3, 5]
        .map((i) =>
            Math.round(parseInt(hex.slice(i, i + 2), 16) * 0.45 + 255 * 0.55)
                .toString(16)
                .padStart(2, '0'),
        )
        .join('');
const chartGroups = computed(() =>
    view.value === 'category'
        ? [...new Set(base.value.map((r) => r.category))]
              .sort()
              .map((key, i) => ({
                  key,
                  label: key,
                  color: palette[i % palette.length],
              }))
        : types,
);
const chartSeries = computed(() =>
    chartGroups.value
        .flatMap((g) =>
            [false, true].map((estimated) => ({
                name: `${g.label} · ${estimated ? 'Estimated' : 'Confirmed'}`,
                data: monthKeys.value.map(
                    (m) =>
                        sum(
                            base.value.filter(
                                (r) =>
                                    scheduled(r, today.value) &&
                                    r.due_date.startsWith(m) &&
                                    r.is_estimated === estimated &&
                                    (view.value === 'category'
                                        ? r.category
                                        : r.payment_type) === g.key,
                            ),
                        ) / 100,
                ),
            })),
        )
        .concat([
            {
                name: 'Already paid (by due month)',
                data: monthKeys.value.map(
                    (m) =>
                        sum(
                            base.value.filter(
                                (r) => !!r.paid_at && r.due_date.startsWith(m),
                            ),
                        ) / 100,
                ),
            },
        ]),
);
function selectMonth(index: number) {
    const m = monthKeys.value[index];

    if (!m) {
        return;
    }

    view.value = 'payments';
    from.value = m + '-01';
    to.value = addDays(monthAt(m + '-01', 1) + '-01', -1);
}
const chartOptions = computed<ApexOptions>(() => ({
    chart: {
        type: 'bar',
        stacked: true,
        toolbar: { show: false },
        events: {
            dataPointSelection: (
                _event: unknown,
                _context: unknown,
                config?: { dataPointIndex?: number },
            ) => selectMonth(config?.dataPointIndex ?? -1),
        },
    },
    colors: [
        ...chartGroups.value.flatMap((g) => [g.color, lighten(g.color)]),
        '#64748b',
    ],
    plotOptions: { bar: { columnWidth: '60%', borderRadius: 3 } },
    dataLabels: { enabled: false },
    xaxis: { categories: monthKeys.value },
    yaxis: { labels: { formatter: (v: number) => money(Math.round(v * 100)) } },
    tooltip: { y: { formatter: (v: number) => money(Math.round(v * 100)) } },
    legend: { position: 'bottom' },
    responsive: [
        {
            breakpoint: 640,
            options: {
                legend: { show: false },
                yaxis: {
                    labels: {
                        formatter: (v: number) =>
                            '₱' +
                            (Math.abs(v) >= 1000
                                ? (v / 1000).toFixed(0) + 'k'
                                : v.toFixed(0)),
                    },
                },
                xaxis: { labels: { rotate: -45, hideOverlappingLabels: true } },
            },
        },
    ],
    noData: { text: 'No scheduled payments' },
}));
const categoryRows = computed(() => {
    const denominator = sum(
        details.value.filter((r) => scheduled(r, today.value)),
    );

    return [...new Set(['Uncategorized', ...base.value.map((r) => r.category)])]
        .map((name) => {
            const rows = base.value.filter((r) => r.category === name);
            const period = rows.filter(
                (r) =>
                    !invalidRange.value &&
                    within(r.due_date, from.value, to.value),
            );
            const forecast = sum(
                period.filter((r) => scheduled(r, today.value)),
            );

            return {
                name,
                paid: sum(
                    rows.filter(
                        (r) =>
                            r.paid_at &&
                            r.payment_date_known &&
                            within(r.paid_at, from.value, to.value) &&
                            !invalidRange.value,
                    ),
                ),
                unpaid: sum(period.filter((r) => !r.paid_at)),
                overdue: sum(
                    rows.filter((r) => statusOf(r, today.value) === 'overdue'),
                ),
                outstanding: sum(
                    rows.filter((r) => outstanding(r, today.value)),
                ),
                next: sum(
                    rows.filter(
                        (r) =>
                            scheduled(r, today.value) &&
                            r.due_date.startsWith(nextMonth.value),
                    ),
                ),
                share: denominator ? (forecast / denominator) * 100 : 0,
                unresolved: unresolved(period.filter((r) => !r.paid_at)),
            };
        })
        .sort((a, b) => b.unpaid - a.unpaid);
});
const maxCategory = computed(() =>
    Math.max(1, ...categoryRows.value.map((r) => r.unpaid)),
);
function toggleCategory(name: string) {
    categories.value = categories.value.includes(name)
        ? categories.value.filter((c) => c !== name)
        : [...categories.value, name];
}
const weekly = computed(() => {
    if (!today.value) {
        return [];
    }

    const rows = base.value.filter((r) =>
        within(r.due_date, today.value, addDays(today.value, 29)),
    );

    return Array.from({ length: 5 }, (_, i) => {
        const start = addDays(today.value, i * 7);
        const end = addDays(today.value, Math.min(29, i * 7 + 6));

        return {
            start,
            end,
            rows: rows.filter((r) => within(r.due_date, start, end)),
        };
    });
});
const overdueRows = computed(() =>
    base.value.filter((r) => statusOf(r, today.value) === 'overdue'),
);
const purchaseRows = computed(() => [
    ...new Map(details.value.map((r) => [r.bill_id, r])).values(),
]);
const horizonUnresolved = computed(() =>
    unresolved(
        base.value.filter(
            (r) =>
                scheduled(r, today.value) &&
                r.due_date <= (report.value?.end_date ?? ''),
        ),
    ),
);
function clear() {
    from.value = '';
    to.value = '';
    categories.value = [];
    status.value = 'all';
    usage.value = 'all';
    certainty.value = 'all';
    selected.value = [];
}
function download(name: string, headers: string[], rows: unknown[][]) {
    const url = URL.createObjectURL(
        new Blob([csv(headers, rows)], { type: 'text/csv;charset=utf-8;' }),
    );
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    a.click();
    URL.revokeObjectURL(url);
}
function exportDetails() {
    download(
        'bill-installments.csv',
        [
            'Purchase ID',
            'Payment ID',
            'Name',
            'Category',
            'Payment type',
            'Usage',
            'Business %',
            'Due date',
            'Installment',
            'Amount PHP',
            'Allocated PHP',
            'Unresolved PHP',
            'Status',
            'Certainty',
            'Paid date',
            'Paid date verified',
        ],
        details.value.map((r) => [
            r.bill_id,
            r.key,
            r.name,
            r.category,
            r.payment_type,
            r.usage ?? 'Unclassified',
            r.business_percentage,
            r.due_date,
            r.number ? `${r.number} of ${r.count}` : '',
            r.amount.toFixed(2),
            amount(r) === null ? '' : ((amount(r) ?? 0) / 100).toFixed(2),
            amount(r) === null ? r.amount.toFixed(2) : '',
            statusOf(r, today.value),
            r.is_estimated ? 'Estimated' : 'Confirmed',
            r.payment_date_known ? r.paid_at : '',
            r.payment_date_known ? 'Yes' : 'No',
        ]),
    );
}
function exportCategories() {
    download(
        'bill-categories.csv',
        [
            'Category',
            `Paid on ${from.value || 'any date'} to ${to.value || 'any date'}`,
            `Unpaid due ${from.value || 'any date'} to ${to.value || 'any date'}`,
            `Overdue before ${today.value}`,
            'Known outstanding',
            `Forecast ${nextMonth.value}`,
            'Forecast share %',
            'Unresolved unpaid PHP',
        ],
        categoryRows.value.map((r) => [
            r.name,
            r.paid / 100,
            r.unpaid / 100,
            r.overdue / 100,
            r.outstanding / 100,
            r.next / 100,
            r.share.toFixed(2),
            r.unresolved / 100,
        ]),
    );
}
async function saveCategory(mode: 'create' | 'rename' | 'assign') {
    if (!categoryName.value.trim()) {
        return;
    }

    saving.value = true;

    try {
        await api.post('/api/v1/bills/categories', {
            name: categoryName.value.trim(),
            ...(mode === 'rename' ? { previous_name: renameFrom.value } : {}),
            ...(mode === 'assign' ? { bill_ids: selected.value } : {}),
        });
        categories.value = [];
        selected.value = [];
        await load();
        emit('changed');
        toast.success('Category saved.');
    } catch {
        toast.error('Could not save the category.');
    } finally {
        saving.value = false;
    }
}
function editClassification(r: BillPayment) {
    editing.value = r.bill_id;
    classification.value = {
        usage: r.usage ?? '',
        business_percentage: r.business_percentage ?? '',
        payment_type:
            r.payment_type === 'installment' ? 'fixed' : r.payment_type,
        is_estimated: r.is_estimated,
    };
}
async function saveClassification() {
    saving.value = true;

    try {
        await api.put(`/api/v1/bills/${editing.value}`, {
            ...classification.value,
            usage: classification.value.usage || null,
            business_percentage:
                classification.value.usage === 'shared' &&
                classification.value.business_percentage !== ''
                    ? Number(classification.value.business_percentage)
                    : null,
        });
        editing.value = null;
        await load();
        emit('changed');
    } catch {
        toast.error(
            'Could not save classification. Use an allocation between 0% and 100%.',
        );
    } finally {
        saving.value = false;
    }
}
async function pay(r: BillPayment) {
    if (saving.value) return;
    const tenderId = await billTenderDialog.value?.choose(
        `${r.name} · ${money(cents(r.amount))}`,
    );
    if (tenderId == null) return;

    saving.value = true;

    try {
        await api.post(
            r.installment_id
                ? `/api/v1/bills/${r.bill_id}/installments/${r.installment_id}/pay`
                : `/api/v1/bills/${r.bill_id}/pay`,
            { payment_tender_id: tenderId },
        );
        await load();
        emit('changed');
        toast.success('Payment recorded.');
    } catch {
        toast.error('Could not record payment. Refresh and try again.');
    } finally {
        saving.value = false;
    }
}
</script>
<template>
    <BillPaymentTenderDialog ref="billTenderDialog" />
    <section
        class="bill-dashboard space-y-5"
        aria-label="Bills and cash forecast"
    >
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="text-2xl font-bold">Bills &amp; Cash Forecast</h2>
                <p class="text-sm text-muted-foreground">
                    Know what is due, what is estimated, and when commitments
                    end.
                </p>
            </div>
            <button class="control" :disabled="busy" @click="load">
                {{ busy ? 'Refreshing…' : 'Refresh' }}
            </button>
        </header>
        <p
            v-if="error"
            role="alert"
            class="rounded-lg border border-red-300 p-4 text-red-700"
        >
            {{ error }}
        </p>
        <p v-if="!report && busy" role="status">Loading payment schedules…</p>
        <template v-if="report && !error">
            <nav class="forecast-nav" aria-label="Forecast sections">
                <button
                    v-for="item in [
                        { key: 'overview', label: 'Overview' },
                        { key: 'payments', label: 'Payments' },
                        { key: 'plans', label: 'Plans' },
                        { key: 'category', label: 'Categories' },
                    ]"
                    :key="item.key"
                    class="control"
                    :aria-pressed="view === item.key"
                    @click="view = item.key"
                >
                    {{ item.label }}
                </button>
            </nav>
            <details
                class="forecast-filters space-y-4 rounded-xl border bg-card p-4"
            >
                <summary class="cursor-pointer font-semibold">
                    Filters &amp; allocation
                    <span class="text-sm font-normal text-muted-foreground"
                        >· {{ status === 'all' ? 'All statuses' : status }} ·
                        {{
                            business ? 'Business amounts' : 'Full amounts'
                        }}</span
                    >
                </summary>
                <div class="flex flex-wrap gap-3">
                    <label
                        >Due from<input
                            v-model="from"
                            type="date"
                            class="control" /></label
                    ><label
                        >Due through<input
                            v-model="to"
                            type="date"
                            class="control"
                    /></label>
                    <label
                        >Status<select v-model="status" class="control">
                            <option value="all">All statuses</option>
                            <option value="paid">Paid</option>
                            <option value="unpaid">All unpaid</option>
                            <option value="overdue">Overdue</option>
                        </select></label
                    >
                    <label
                        >Usage<select v-model="usage" class="control">
                            <option value="all">All usage</option>
                            <option value="business">Business</option>
                            <option value="personal">Personal</option>
                            <option value="shared">Shared</option>
                            <option value="unclassified">Unclassified</option>
                        </select></label
                    >
                    <label
                        >Certainty<select v-model="certainty" class="control">
                            <option value="all">
                                Confirmed &amp; estimated
                            </option>
                            <option value="confirmed">Confirmed</option>
                            <option value="estimated">Estimated</option>
                        </select></label
                    >
                    <label
                        >Amounts<select v-model="business" class="control">
                            <option :value="false">Full payments</option>
                            <option :value="true">Business allocated</option>
                        </select></label
                    >
                    <button class="control self-end" @click="clear">
                        Clear filters / full list
                    </button>
                </div>
                <details>
                    <summary class="cursor-pointer font-medium">
                        Categories · {{ categories.length || 'All' }} selected
                    </summary>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <label
                            v-for="c in report.categories"
                            :key="c"
                            class="inline-flex items-center gap-2 rounded border px-2 py-1"
                            ><input
                                v-model="categories"
                                type="checkbox"
                                :value="c"
                            />{{ c }}</label
                        >
                    </div>
                    <button class="control mt-2" @click="categories = []">
                        Clear categories
                    </button>
                </details>
                <p v-if="invalidRange" role="alert" class="text-red-700">
                    The end date must be on or after the start date.
                </p>
                <p class="text-sm text-muted-foreground">
                    Dates use {{ report.timezone }}. Due-date filters control
                    details and category period totals. Cards, monthly charts,
                    and the 30-day view use their labeled dates; all share
                    category, status, usage, certainty, and allocation filters.
                </p>
                <p
                    v-if="business"
                    class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900"
                >
                    Unresolved allocation in selected unpaid payments:
                    <strong>{{
                        money(unresolved(details.filter((r) => !r.paid_at)))
                    }}</strong>
                    at full value, shown separately and excluded from allocated
                    totals.
                </p>
            </details>
            <div
                v-if="view === 'overview'"
                class="summary-cards grid grid-cols-2 gap-3 xl:grid-cols-5"
            >
                <article
                    v-for="card in cards"
                    :key="card.title"
                    class="rounded-xl border bg-card p-4 shadow-sm"
                >
                    <h3 class="text-sm font-medium text-muted-foreground">
                        {{ card.title }}
                    </h3>
                    <p class="my-2 text-2xl font-bold">
                        {{ money(sum(card.rows)) }}
                    </p>
                    <p class="text-sm text-muted-foreground">{{ card.note }}</p>
                    <p
                        v-if="business && unresolved(card.rows)"
                        class="mt-2 text-sm text-amber-700"
                    >
                        Unresolved: {{ money(unresolved(card.rows)) }}
                    </p>
                </article>
            </div>

            <section
                v-if="view === 'overview' || view === 'category'"
                class="rounded-xl border bg-card p-4"
            >
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h3 class="text-lg font-bold">
                        Monthly payments
                        {{
                            view === 'category'
                                ? 'by category'
                                : 'by payment type'
                        }}
                    </h3>
                    <label
                        >Horizon<select v-model.number="months" class="control">
                            <option :value="6">6 months</option>
                            <option :value="12">12 months</option>
                        </select></label
                    >
                </div>
                <p class="my-2 text-sm text-muted-foreground">
                    Solid colors: confirmed. Lighter shades: estimates. Gray:
                    already paid, not cash still needed. Overdue unpaid amounts
                    are excluded from future bars. Select a month to filter
                    details.
                </p>
                <VueApexCharts
                    :key="
                        view + months + business + JSON.stringify(chartSeries)
                    "
                    type="bar"
                    height="360"
                    :options="chartOptions"
                    :series="chartSeries"
                />
                <div class="mobile-chart-legend">
                    <span
                        v-for="g in chartGroups"
                        :key="g.label"
                        class="text-xs"
                        ><i :style="{ background: g.color }"></i
                        >{{ g.label }}</span
                    ><span class="text-xs"
                        ><i style="background: #64748b"></i>Already paid</span
                    >
                </div>
                <div class="month-shortcuts flex flex-wrap gap-2">
                    <button
                        v-for="(m, i) in monthKeys"
                        :key="m"
                        class="control"
                        @click="selectMonth(i)"
                    >
                        {{ m }}
                    </button>
                </div>
                <p v-if="!base.length" class="p-4 text-muted-foreground">
                    No payments match these filters. Clear filters or add a bill
                    below.
                </p>
                <p v-if="business" class="mt-3 text-sm text-amber-700">
                    Unresolved scheduled payments over this horizon:
                    {{ money(horizonUnresolved) }} (full amounts).
                </p>
            </section>
            <section
                v-if="view === 'category'"
                class="space-y-4 rounded-xl border bg-card p-4"
            >
                <h3 class="text-lg font-bold">Where the money goes</h3>
                <p class="text-sm text-muted-foreground">
                    Unpaid due {{ from || 'all dates' }} through
                    {{ to || 'all dates' }}. Select categories to filter the
                    report.
                </p>
                <button
                    v-for="r in categoryRows"
                    :key="r.name"
                    class="flex w-full flex-wrap items-center gap-3 text-left"
                    @click="toggleCategory(r.name)"
                >
                    <span class="w-52 text-sm">{{ r.name }}</span
                    ><span class="h-5 min-w-20 flex-1 rounded bg-muted"
                        ><span
                            class="block h-full rounded bg-orange-700"
                            :style="{
                                width: `${(r.unpaid / maxCategory) * 100}%`,
                            }" /></span
                    ><span class="w-32 text-right text-sm">{{
                        money(r.unpaid)
                    }}</span>
                </button>
                <div class="overflow-x-auto">
                    <table>
                        <thead>
                            <tr>
                                <th>Category</th>
                                <th>
                                    Paid on dates<br />{{ from || 'all' }} –
                                    {{ to || 'all' }}
                                </th>
                                <th>
                                    Unpaid due<br />{{ from || 'all' }} –
                                    {{ to || 'all' }}
                                </th>
                                <th>Overdue before<br />{{ today }}</th>
                                <th>Known outstanding<br />all dates</th>
                                <th>Forecast<br />{{ nextMonth }}</th>
                                <th>Share of selected<br />future payments</th>
                                <th v-if="business">
                                    Unresolved unpaid<br />selected due dates
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in categoryRows" :key="r.name">
                                <td>
                                    <button
                                        class="text-left underline"
                                        @click="toggleCategory(r.name)"
                                    >
                                        {{ r.name }}
                                    </button>
                                </td>
                                <td>{{ money(r.paid) }}</td>
                                <td>{{ money(r.unpaid) }}</td>
                                <td>{{ money(r.overdue) }}</td>
                                <td>{{ money(r.outstanding) }}</td>
                                <td>{{ money(r.next) }}</td>
                                <td>{{ r.share.toFixed(1) }}%</td>
                                <td v-if="business">
                                    {{ money(r.unresolved) }}
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr>
                                <th>Total</th>
                                <th
                                    v-for="field in [
                                        'paid',
                                        'unpaid',
                                        'overdue',
                                        'outstanding',
                                        'next',
                                    ] as const"
                                    :key="field"
                                >
                                    {{
                                        money(
                                            categoryRows.reduce(
                                                (s, r) => s + r[field],
                                                0,
                                            ),
                                        )
                                    }}
                                </th>
                                <th>
                                    {{
                                        categoryRows
                                            .reduce((s, r) => s + r.share, 0)
                                            .toFixed(1)
                                    }}%
                                </th>
                                <th v-if="business">
                                    {{
                                        money(
                                            categoryRows.reduce(
                                                (s, r) => s + r.unresolved,
                                                0,
                                            ),
                                        )
                                    }}
                                </th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                <p class="text-sm text-muted-foreground">
                    Overdue is part of outstanding; do not add these columns.
                    Outstanding includes all unpaid installments and currently
                    owed bills, excluding projected future renewals. Paid totals
                    use verified payment dates; imported paid markers without a
                    transaction are excluded. Each payment belongs to one
                    category.
                </p>
                <button class="control" @click="exportCategories">
                    Export category summary CSV
                </button>
            </section>
            <section
                v-if="view === 'overview'"
                class="weekly-payments space-y-3 rounded-xl border bg-card p-4"
            >
                <h3 class="text-lg font-bold">
                    Upcoming payments · next 30 days
                </h3>
                <details
                    v-if="overdueRows.length"
                    class="rounded-lg border border-red-200 p-3"
                    open
                >
                    <summary class="font-semibold text-red-700">
                        Overdue · {{ money(sum(overdueRows)) }}
                        <span v-if="business"
                            >· unresolved
                            {{ money(unresolved(overdueRows)) }}</span
                        >
                    </summary>
                    <ul>
                        <li
                            v-for="r in overdueRows"
                            :key="r.key"
                            class="mt-2 flex flex-wrap justify-between gap-2 text-sm"
                        >
                            <span
                                >{{ r.due_date }} · {{ r.name }} ·
                                {{ r.category }} ·
                                {{
                                    r.number
                                        ? `${r.number} of ${r.count}`
                                        : 'Overdue'
                                }}</span
                            ><span>{{ displayAmount(r) }}</span>
                        </li>
                    </ul>
                </details>
                <details
                    v-for="week in weekly"
                    :key="week.start"
                    class="rounded-lg border p-3"
                >
                    <summary class="font-semibold">
                        {{ week.start }} – {{ week.end }} · unpaid
                        {{ money(sum(week.rows.filter((r) => !r.paid_at))) }}
                        <span v-if="business"
                            >· unresolved
                            {{
                                money(
                                    unresolved(
                                        week.rows.filter((r) => !r.paid_at),
                                    ),
                                )
                            }}</span
                        >
                    </summary>
                    <div class="overflow-x-auto">
                        <table>
                            <thead>
                                <tr>
                                    <th>Due</th>
                                    <th>Bill</th>
                                    <th>Category</th>
                                    <th>Installment</th>
                                    <th>Amount</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="r in week.rows" :key="r.key">
                                    <td data-label="Due">{{ r.due_date }}</td>
                                    <td data-label="Bill">{{ r.name }}</td>
                                    <td data-label="Category">
                                        {{ r.category }}
                                    </td>
                                    <td data-label="Installment">
                                        {{
                                            r.number
                                                ? `${r.number} of ${r.count}`
                                                : '—'
                                        }}
                                    </td>
                                    <td data-label="Amount">
                                        {{ displayAmount(r) }}
                                    </td>
                                    <td data-label="Status">
                                        {{ statusOf(r, today) }}
                                    </td>
                                </tr>
                                <tr v-if="!week.rows.length">
                                    <td colspan="6">No payments scheduled.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </details>
            </section>
            <section
                v-if="view === 'plans'"
                class="space-y-3 rounded-xl border bg-card p-4"
            >
                <h3 class="text-lg font-bold">
                    Installment timeline · {{ plans.length }} plans
                </h3>
                <label class="block"
                    >Find a plan<input
                        v-model="search"
                        type="search"
                        class="control w-full"
                        placeholder="Search purchase name"
                /></label>
                <p class="text-sm text-muted-foreground">
                    Remaining commitments by final due date. Ending a purchase
                    plan does not remove future operating or replenishment
                    needs. No replenishment budget has been assumed.
                </p>
                <div class="flex flex-wrap gap-2">
                    <span
                        v-for="m in monthKeys"
                        :key="m"
                        class="rounded-lg bg-muted p-3 text-sm"
                        >{{ m
                        }}<strong class="block">{{
                            money(
                                sum(
                                    base.filter(
                                        (r) =>
                                            r.installment_id !== null &&
                                            scheduled(r, today) &&
                                            r.due_date.startsWith(m),
                                    ),
                                ),
                            )
                        }}</strong></span
                    >
                </div>
                <details
                    v-for="p in plans
                        .filter((p) =>
                            p.name.toLowerCase().includes(search.toLowerCase()),
                        )
                        .slice(0, visibleCount)"
                    :key="p.id"
                    class="rounded-lg border p-3"
                >
                    <summary class="cursor-pointer">
                        <strong>{{ p.name }}</strong> · final {{ p.final }}
                        <span v-if="p.ending === month" class="text-orange-700"
                            >· Finishes this month</span
                        ><span
                            v-else-if="p.ending === nextMonth"
                            class="text-blue-700"
                            >· Finishes next month</span
                        ><span class="block text-sm text-muted-foreground"
                            >{{
                                p.monthly
                                    ? 'Next monthly payment'
                                    : 'Next scheduled payment'
                            }}: {{ displayAmount(p.remaining[0]) }} · remaining
                            {{ money(sum(p.remaining))
                            }}<span v-if="business">
                                · unresolved
                                {{ money(unresolved(p.remaining)) }}</span
                            ></span
                        >
                    </summary>
                    <ul class="mt-2 space-y-2">
                        <li
                            v-for="r in p.remaining"
                            :key="r.key"
                            class="flex flex-wrap justify-between gap-2 text-sm"
                        >
                            <span
                                >{{ r.due_date }} · {{ r.number }} of
                                {{ r.count }} · {{ statusOf(r, today) }}</span
                            ><span>{{ displayAmount(r) }}</span>
                        </li>
                    </ul>
                </details>
                <button
                    v-if="
                        plans.filter((p) =>
                            p.name.toLowerCase().includes(search.toLowerCase()),
                        ).length > visibleCount
                    "
                    class="control"
                    @click="visibleCount += 12"
                >
                    Show 12 more plans
                </button>
                <p v-if="!plans.length" class="text-muted-foreground">
                    No remaining installments match these filters.
                </p>
            </section>
            <section
                v-if="view === 'payments'"
                class="payment-details space-y-4 rounded-xl border bg-card p-4"
            >
                <div class="flex flex-wrap justify-between gap-3">
                    <h3 class="text-lg font-bold">
                        Payment details · {{ details.length }} payments
                    </h3>
                    <button class="control" @click="exportDetails">
                        Export installment details CSV
                    </button>
                </div>
                <p class="text-sm text-muted-foreground">
                    Due {{ from || 'all dates' }} through
                    {{ to || 'all dates' }}. Recurring projections are available
                    through {{ report.end_date }}; all recorded installments
                    remain available.
                </p>
                <label class="block"
                    >Find a payment<input
                        v-model="search"
                        type="search"
                        class="control w-full"
                        placeholder="Search purchase or category"
                /></label>
                <p class="text-sm text-muted-foreground" aria-live="polite">
                    {{ searchedDetails.length }} matching payments
                </p>
                <div class="overflow-x-auto">
                    <table>
                        <thead>
                            <tr>
                                <th>Due</th>
                                <th>Purchase</th>
                                <th>Category / usage</th>
                                <th>Installment</th>
                                <th>Amount</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="r in searchedDetails.slice(
                                    0,
                                    visibleCount,
                                )"
                                :key="r.key"
                                :class="{
                                    'text-red-700':
                                        statusOf(r, today) === 'overdue',
                                }"
                            >
                                <td data-label="Due">{{ r.due_date }}</td>
                                <td data-label="Purchase">
                                    {{ r.name
                                    }}<small
                                        class="block text-muted-foreground"
                                        >{{
                                            r.is_estimated
                                                ? 'Estimated'
                                                : 'Confirmed'
                                        }}</small
                                    >
                                </td>
                                <td data-label="Category / usage">
                                    {{ r.category
                                    }}<small class="block"
                                        >{{ r.usage || 'Unclassified'
                                        }}{{
                                            r.usage === 'shared'
                                                ? ` · ${r.business_percentage ?? 'Unresolved'}% business`
                                                : ''
                                        }}</small
                                    >
                                </td>
                                <td data-label="Installment">
                                    {{
                                        r.number
                                            ? `${r.number} of ${r.count}`
                                            : '—'
                                    }}
                                </td>
                                <td data-label="Amount">
                                    {{ displayAmount(r) }}
                                </td>
                                <td data-label="Status">
                                    {{ statusOf(r, today) }}
                                </td>
                                <td data-label="Action">
                                    <button
                                        v-if="r.can_pay"
                                        :disabled="saving"
                                        class="control"
                                        @click="pay(r)"
                                    >
                                        Pay full
                                        {{ money(cents(r.amount)) }}</button
                                    ><span
                                        v-else-if="!r.paid_at"
                                        class="text-sm"
                                        >Pay earlier occurrence first</span
                                    >
                                </td>
                            </tr>
                            <tr v-if="!searchedDetails.length">
                                <td colspan="7">
                                    No payments match. Clear filters to return
                                    to the full list.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <button
                    v-if="searchedDetails.length > visibleCount"
                    class="control"
                    @click="visibleCount += 12"
                >
                    Show 12 more payments
                </button>
                <details>
                    <summary class="cursor-pointer font-semibold">
                        Classify purchases &amp; manage categories
                    </summary>
                    <div class="mt-4 flex flex-wrap items-end gap-3">
                        <label
                            >Category name<input
                                v-model="categoryName"
                                class="control"
                                list="forecast-categories"
                                maxlength="100" /></label
                        ><datalist id="forecast-categories">
                            <option
                                v-for="c in report.categories"
                                :key="c"
                                :value="c"
                            /></datalist
                        ><button
                            class="control"
                            :disabled="saving || !categoryName.trim()"
                            @click="saveCategory('create')"
                        >
                            Create category</button
                        ><button
                            class="control"
                            :disabled="
                                saving ||
                                !categoryName.trim() ||
                                !selected.length
                            "
                            @click="saveCategory('assign')"
                        >
                            Assign to {{ selected.length }} selected</button
                        ><label
                            >Rename category<select
                                v-model="renameFrom"
                                class="control"
                            >
                                <option value="">Select category</option>
                                <option v-for="c in report.categories" :key="c">
                                    {{ c }}
                                </option>
                            </select></label
                        ><button
                            class="control"
                            :disabled="
                                saving || !renameFrom || !categoryName.trim()
                            "
                            @click="saveCategory('rename')"
                        >
                            Rename to entered name
                        </button>
                    </div>
                    <label class="my-3 flex items-center gap-2"
                        ><input
                            type="checkbox"
                            :checked="
                                purchaseRows.length > 0 &&
                                purchaseRows.every((r) =>
                                    selected.includes(r.bill_id),
                                )
                            "
                            @change="
                                selected = ($event.target as HTMLInputElement)
                                    .checked
                                    ? purchaseRows.map((r) => r.bill_id)
                                    : []
                            "
                        />Select all filtered purchases</label
                    >
                    <div
                        v-for="r in purchaseRows"
                        :key="r.bill_id"
                        class="flex flex-wrap items-center justify-between gap-2 border-t py-2"
                    >
                        <label class="flex items-center gap-2"
                            ><input
                                v-model="selected"
                                type="checkbox"
                                :value="r.bill_id"
                            />{{ r.name }} · {{ r.category }}</label
                        ><button class="control" @click="editClassification(r)">
                            {{ r.usage || 'Unclassified' }} · Edit
                            classification
                        </button>
                    </div>
                    <form
                        v-if="editing"
                        class="mt-4 flex flex-wrap items-end gap-3 rounded-lg border p-4"
                        @submit.prevent="saveClassification"
                    >
                        <label
                            >Usage<select
                                v-model="classification.usage"
                                class="control"
                            >
                                <option value="">Unclassified</option>
                                <option value="business">Business</option>
                                <option value="personal">Personal</option>
                                <option value="shared">Shared</option>
                            </select></label
                        ><label v-if="classification.usage === 'shared'"
                            >Business allocation %<input
                                v-model="classification.business_percentage"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                                class="control"
                                placeholder="Unresolved" /></label
                        ><label
                            >Non-installment payment type<select
                                v-model="classification.payment_type"
                                class="control"
                            >
                                <option value="fixed">Fixed recurring</option>
                                <option value="variable">
                                    Variable operating
                                </option>
                                <option value="planned">
                                    Planned purchase
                                </option>
                            </select></label
                        ><label class="flex items-center gap-2"
                            ><input
                                v-model="classification.is_estimated"
                                type="checkbox"
                            />Estimated amount</label
                        ><button class="control" :disabled="saving">
                            Save classification</button
                        ><button
                            type="button"
                            class="control"
                            @click="editing = null"
                        >
                            Cancel
                        </button>
                    </form>
                </details>
            </section>
            <section
                v-if="view === 'overview'"
                class="rounded-xl border bg-card p-4"
            >
                <h3 class="font-bold">Projected closing cash</h3>
                <p class="mt-2 text-sm text-muted-foreground">
                    A cash balance forecast needs an opening cash balance with
                    an as-of date and expected cash receipts for each period.
                    Those inputs are not available for this report, so no
                    closing balance is shown.
                </p>
                <p class="mt-2 text-sm text-muted-foreground">
                    Historical forecast snapshots are not available, so
                    forecast-versus-actual comparisons are not shown. Earlier
                    recurring payments have no linked due-date history; only
                    payments recorded with that history are included. Imported
                    installment paid markers confirm settlement, but do not
                    establish the actual payment date.
                </p>
            </section>
        </template>
    </section>
</template>
<style scoped>
@media (max-width: 359px) {
    .forecast-nav {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
    }
}
.forecast-nav {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0.375rem;
}
.forecast-nav .control {
    padding: 0.65rem 0.25rem;
}
.forecast-nav button[aria-pressed='true'] {
    background: #29251f;
    color: #fff;
}
.mobile-chart-legend {
    display: none;
}
.control {
    max-width: 100%;
}
@media (max-width: 639px) {
    .bill-dashboard {
        min-width: 0;
    }
    .bill-dashboard header h2 {
        font-size: 1.35rem;
    }
    .bill-dashboard header p {
        max-width: 30ch;
    }
    .summary-cards article {
        padding: 0.75rem;
        min-width: 0;
    }
    .summary-cards article:first-child {
        grid-column: 1 / -1;
    }
    .summary-cards article p.text-2xl {
        font-size: 1.2rem;
        overflow-wrap: anywhere;
    }
    .summary-cards article p.text-sm {
        font-size: 0.75rem;
    }
    .forecast-filters > div:first-of-type {
        display: grid;
        grid-template-columns: 1fr 1fr;
    }
    .forecast-filters label {
        min-width: 0;
    }
    .forecast-filters label > .control {
        width: 100%;
    }
    .control {
        min-height: 44px;
    }
    input.control,
    select.control {
        font-size: 16px;
    }
    .mobile-chart-legend {
        display: flex;
        flex-wrap: wrap;
        gap: 0.5rem 0.75rem;
        margin-bottom: 1rem;
    }
    .mobile-chart-legend i {
        display: inline-block;
        width: 0.6rem;
        height: 0.6rem;
        margin-right: 0.3rem;
        border-radius: 2px;
    }
    .month-shortcuts {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
    .payment-details table,
    .payment-details tbody,
    .payment-details tr,
    .payment-details td {
        display: block;
        width: 100%;
    }
    .payment-details thead {
        display: none;
    }
    .payment-details tr {
        border: 1px solid var(--border);
        border-radius: 0.75rem;
        padding: 0.75rem;
        margin-bottom: 0.75rem;
    }
    .payment-details td {
        border: 0;
        padding: 0.35rem 0;
        overflow-wrap: anywhere;
    }
    .payment-details td::before {
        content: attr(data-label);
        display: block;
        font-size: 0.7rem;
        color: var(--muted-foreground);
    }
    .payment-details tr {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.25rem 0.75rem;
    }
    .payment-details td[data-label='Purchase'],
    .payment-details td[data-label='Action'],
    .payment-details td[colspan] {
        grid-column: 1 / -1;
    }
    .payment-details td[data-label='Purchase'] {
        font-weight: 600;
    }
    .payment-details td[data-label='Amount'] {
        font-size: 1.15rem;
        font-weight: 700;
    }
    .payment-details td .control {
        width: 100%;
    }
    .weekly-payments table,
    .weekly-payments tbody,
    .weekly-payments tr,
    .weekly-payments td {
        display: block;
        width: 100%;
    }
    .weekly-payments thead {
        display: none;
    }
    .weekly-payments tr {
        border-bottom: 1px solid var(--border);
        padding: 0.5rem 0;
    }
    .weekly-payments td {
        padding: 0.2rem 0;
        border: 0;
        white-space: normal;
    }
    .weekly-payments td::before {
        content: attr(data-label) ' · ';
        color: var(--muted-foreground);
        font-size: 0.75rem;
    }
}

.control {
    display: block;
    border: 1px solid var(--border);
    border-radius: 0.5rem;
    padding: 0.5rem 0.75rem;
    background: var(--background);
    font-size: 0.875rem;
    min-height: 2.5rem;
}
button.control {
    display: inline-block;
    font-weight: 600;
}
button.control:hover,
button[aria-pressed='true'] {
    background: var(--muted);
}
button:disabled {
    opacity: 0.5;
}
label {
    font-size: 0.875rem;
}
label > .control {
    margin-top: 0.25rem;
}
table {
    width: 100%;
    font-size: 0.875rem;
    text-align: left;
}
th,
td {
    padding: 0.75rem;
    border-bottom: 1px solid var(--border);
    vertical-align: top;
}
th {
    font-weight: 600;
    background: var(--muted);
}
td:first-child {
    white-space: nowrap;
}
small {
    font-size: 0.8rem;
}
</style>
