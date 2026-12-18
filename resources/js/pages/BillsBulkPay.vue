<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    Check,
    CheckCircle2,
    Layers,
    ReceiptText,
    RefreshCw,
    Wallet,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import api from '@/utils/api';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Bills', href: '/bills' },
            { title: 'Pay in bulk', href: '/bills/pay-bulk' },
        ],
    },
});

defineProps<{ accountingStartDay: number }>();

interface PayableItem {
    key: string;
    bill_id: number;
    installment_id: number | null;
    name: string;
    label: string | null;
    category: string | null;
    frequency: string;
    amount: number;
    due_date: string;
    is_installment: boolean;
    sequence: number;
    overdue: boolean;
    before_period: boolean;
}
interface Tender {
    id: number;
    name: string;
}
type Step = 'select' | 'confirm' | 'tender' | 'done';

const steps: { key: Exclude<Step, 'done'>; label: string }[] = [
    { key: 'select', label: 'Select bills' },
    { key: 'confirm', label: 'Confirm' },
    { key: 'tender', label: 'Tender type' },
];

const step = ref<Step>('select');
const loading = ref(true);
const loadFailed = ref(false);
const period = ref<{ start: string; end: string } | null>(null);
const items = ref<PayableItem[]>([]);
const selected = ref<Set<string>>(new Set());
const tenders = ref<Tender[]>([]);
const tendersLoading = ref(false);
const tendersFailed = ref(false);
const tenderId = ref<number | null>(null);
const notes = ref('');
const paying = ref(false);
const result = ref<{ paid: number; total: number; tender: string } | null>(
    null,
);

// ── Formatting ────────────────────────────────────────────────────────────────
const parseYmd = (s: string) => new Date(s.slice(0, 10) + 'T00:00:00');
const fmtDate = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
    });
const fmtShortDate = (s: string) =>
    parseYmd(s).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' });
const fmt = (v: number) =>
    '₱' +
    (v || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
const frequencyLabel = (f: string) =>
    ({
        one_time: 'One-time',
        daily: 'Daily',
        weekly: 'Weekly',
        bi_weekly: 'Every 2 weeks',
        monthly: 'Monthly',
        quarterly: 'Quarterly',
        semi_annual: 'Every 6 months',
        annual: 'Yearly',
    })[f] ?? f;
const periodLabel = computed(() =>
    period.value
        ? `${fmtShortDate(period.value.start)} – ${fmtShortDate(period.value.end)}`
        : '',
);

// ── Data ──────────────────────────────────────────────────────────────────────
const loadItems = async (selectAll = true) => {
    loading.value = true;
    loadFailed.value = false;

    try {
        const { data } = await api.get('/api/v1/bills/payable');
        period.value = data.period;
        items.value = data.items ?? [];
        const keys = new Set(items.value.map((i) => i.key));
        selected.value = selectAll
            ? keys
            : new Set([...selected.value].filter((k) => keys.has(k)));
    } catch {
        loadFailed.value = true;
    } finally {
        loading.value = false;
    }
};

const loadTenders = async () => {
    tendersLoading.value = true;
    tendersFailed.value = false;

    try {
        const { data } = await api.get<Tender[]>('/api/v1/payment-tenders');
        tenders.value = data;

        if (!tenders.value.some((t) => t.id === tenderId.value)) {
            tenderId.value = tenders.value.length === 1 ? tenders.value[0].id : null;
        }
    } catch {
        tendersFailed.value = true;
    } finally {
        tendersLoading.value = false;
    }
};

// ── Selection ─────────────────────────────────────────────────────────────────
const groups = computed(() => [
    {
        key: 'overdue',
        title: 'Overdue',
        hint: 'Past their due date and still unpaid',
        items: items.value.filter((i) => i.overdue),
    },
    {
        key: 'period',
        title: 'Due this accounting period',
        hint: periodLabel.value,
        items: items.value.filter((i) => !i.overdue),
    },
]);

const selectedItems = computed(() =>
    items.value.filter((i) => selected.value.has(i.key)),
);
const selectedTotal = computed(() =>
    selectedItems.value.reduce((sum, i) => sum + i.amount, 0),
);
const allTotal = computed(() =>
    items.value.reduce((sum, i) => sum + i.amount, 0),
);
const allSelected = computed(
    () => items.value.length > 0 && selected.value.size === items.value.length,
);
const someSelected = computed(
    () => selected.value.size > 0 && !allSelected.value,
);
const isChecked = (item: PayableItem) => selected.value.has(item.key);

// A recurring bill is paid oldest first, so a later date needs the earlier ones too.
const sameBillOccurrences = (item: PayableItem) =>
    item.is_installment
        ? []
        : items.value.filter(
              (i) => !i.is_installment && i.bill_id === item.bill_id,
          );

const toggle = (item: PayableItem) => {
    const next = new Set(selected.value);

    if (next.has(item.key)) {
        next.delete(item.key);
        sameBillOccurrences(item)
            .filter((i) => i.sequence > item.sequence)
            .forEach((i) => next.delete(i.key));
    } else {
        next.add(item.key);
        sameBillOccurrences(item)
            .filter((i) => i.sequence < item.sequence)
            .forEach((i) => next.add(i.key));
    }

    selected.value = next;
};

const toggleAll = () => {
    selected.value = allSelected.value
        ? new Set()
        : new Set(items.value.map((i) => i.key));
};

const groupState = (list: PayableItem[]) => {
    const on = list.filter((i) => selected.value.has(i.key)).length;

    return { all: list.length > 0 && on === list.length, some: on > 0 && on < list.length };
};

const toggleGroup = (list: PayableItem[]) => {
    const next = new Set(selected.value);

    if (groupState(list).all) {
        list.forEach((item) => {
            next.delete(item.key);
            sameBillOccurrences(item)
                .filter((i) => i.sequence > item.sequence)
                .forEach((i) => next.delete(i.key));
        });
    } else {
        list.forEach((item) => {
            next.add(item.key);
            sameBillOccurrences(item)
                .filter((i) => i.sequence < item.sequence)
                .forEach((i) => next.add(i.key));
        });
    }

    selected.value = next;
};

const itemDetail = (item: PayableItem) =>
    [
        item.label ?? frequencyLabel(item.frequency),
        item.category,
    ]
        .filter(Boolean)
        .join(' · ');

// ── Steps ─────────────────────────────────────────────────────────────────────
const stepIndex = computed(() =>
    step.value === 'done'
        ? steps.length
        : steps.findIndex((s) => s.key === step.value),
);
const go = (next: Step) => {
    step.value = next;

    if (next === 'tender' && !tenders.value.length) {
        void loadTenders();
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
};

const tenderName = computed(
    () => tenders.value.find((t) => t.id === tenderId.value)?.name ?? '',
);

const pay = async () => {
    if (paying.value || tenderId.value === null || !selectedItems.value.length) {
        return;
    }

    paying.value = true;

    try {
        const { data } = await api.post('/api/v1/bills/pay-bulk', {
            payment_tender_id: tenderId.value,
            notes: notes.value.trim() || null,
            items: selectedItems.value.map((i) => ({
                bill_id: i.bill_id,
                installment_id: i.installment_id,
                due_date: i.installment_id ? null : i.due_date,
            })),
        });
        result.value = { paid: data.paid, total: data.total, tender: tenderName.value };
        toast.success(`${data.paid} bill${data.paid === 1 ? '' : 's'} paid.`);
        step.value = 'done';
        window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (err: any) {
        const message =
            err.response?.data?.message ?? 'Payment failed. Nothing was recorded.';
        toast.error(message);

        // Something changed underneath us: reload and let them check the selection again.
        if (err.response?.status === 409 || err.response?.status === 422) {
            if (!err.response?.data?.errors?.payment_tender_id) {
                await loadItems(false);
                step.value = 'select';
            }
        }
    } finally {
        paying.value = false;
    }
};

const startOver = async () => {
    result.value = null;
    notes.value = '';
    step.value = 'select';
    await loadItems(true);
};

onMounted(() => loadItems(true));
</script>

<template>
    <Head title="Pay bills in bulk" />

    <div class="bulk-page">
        <header class="bulk-heading">
            <div>
                <p class="eyebrow">
                    <ReceiptText :size="14" aria-hidden="true" /> BYPASS GRILL /
                    PAYABLES / PAY IN BULK
                </p>
                <h1>Pay bills in <em>bulk.</em></h1>
                <p class="intro">
                    Tick the bills to settle for the accounting period, check
                    the total, then record them all with one tender type.
                </p>
            </div>
            <div class="heading-meta">
                <span v-if="periodLabel">Accounting period · {{ periodLabel }}</span>
                <Link href="/bills" class="back-link">
                    <ArrowLeft :size="14" aria-hidden="true" />Back to bills
                </Link>
            </div>
        </header>

        <!-- ── Stepper ───────────────────────────────────────────────── -->
        <ol class="stepper" aria-label="Bulk payment steps">
            <li
                v-for="(s, i) in steps"
                :key="s.key"
                :class="{
                    'is-current': stepIndex === i,
                    'is-done': stepIndex > i,
                }"
                :aria-current="stepIndex === i ? 'step' : undefined"
            >
                <span class="step-dot">
                    <Check v-if="stepIndex > i" :size="13" aria-hidden="true" />
                    <template v-else>{{ i + 1 }}</template>
                </span>
                <span class="step-label">{{ s.label }}</span>
            </li>
        </ol>

        <!-- ── 1. Select ─────────────────────────────────────────────── -->
        <section
            v-if="step === 'select'"
            class="panel"
            aria-labelledby="select-title"
        >
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">STEP 1 OF 3</p>
                    <h2 id="select-title">Select the bills to pay</h2>
                </div>
                <button
                    type="button"
                    class="ghost-button"
                    :disabled="loading"
                    @click="loadItems(false)"
                >
                    <RefreshCw
                        :size="13"
                        :class="{ spinning: loading }"
                        aria-hidden="true"
                    />Refresh
                </button>
            </div>

            <p v-if="loading && !items.length" class="state" role="status">
                Loading unpaid bills…
            </p>
            <div v-else-if="loadFailed" class="state state-error" role="alert">
                Couldn’t load the bills.
                <button type="button" class="ghost-button" @click="loadItems()">
                    Try again
                </button>
            </div>
            <div v-else-if="!items.length" class="state state-empty">
                <CheckCircle2 :size="28" aria-hidden="true" />
                <strong>Nothing left to pay this period.</strong>
                <span>Every bill due up to {{ period ? fmtDate(period.end) : 'the period end' }} is settled.</span>
            </div>

            <template v-else>
                <label class="select-all">
                    <input
                        type="checkbox"
                        :checked="allSelected"
                        :indeterminate="someSelected"
                        @change="toggleAll"
                    />
                    <span>
                        <strong>Select all bills for the period</strong>
                        <small
                            >{{ items.length }} item{{
                                items.length === 1 ? '' : 's'
                            }}
                            · {{ fmt(allTotal) }}</small
                        >
                    </span>
                </label>

                <div
                    v-for="g in groups.filter((x) => x.items.length)"
                    :key="g.key"
                    class="group"
                >
                    <label class="group-head" :class="`group-${g.key}`">
                        <input
                            type="checkbox"
                            :checked="groupState(g.items).all"
                            :indeterminate="groupState(g.items).some"
                            @change="toggleGroup(g.items)"
                        />
                        <strong>{{ g.title }}</strong>
                        <span class="count-badge">{{ g.items.length }}</span>
                        <small>{{ g.hint }}</small>
                    </label>
                    <ul class="item-list">
                        <li
                            v-for="item in g.items"
                            :key="item.key"
                            :class="{ 'is-on': isChecked(item) }"
                        >
                            <label class="item-row">
                                <input
                                    type="checkbox"
                                    :checked="isChecked(item)"
                                    @change="toggle(item)"
                                />
                                <span
                                    class="bill-mark"
                                    :class="item.overdue ? 'mark-overdue' : 'mark-upcoming'"
                                    aria-hidden="true"
                                />
                                <span class="item-main">
                                    <strong>{{ item.name }}</strong>
                                    <small>{{ itemDetail(item) }}</small>
                                </span>
                                <span class="item-due">
                                    <small>Due</small>{{ fmtShortDate(item.due_date) }}
                                </span>
                                <span class="item-amount">{{ fmt(item.amount) }}</span>
                            </label>
                        </li>
                    </ul>
                </div>
                <p class="fine-print">
                    A recurring bill due more than once is paid oldest first, so
                    ticking a later date also ticks the earlier ones.
                </p>
            </template>
        </section>

        <!-- ── 2. Confirm ────────────────────────────────────────────── -->
        <section
            v-else-if="step === 'confirm'"
            class="panel"
            aria-labelledby="confirm-title"
        >
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">STEP 2 OF 3</p>
                    <h2 id="confirm-title">Confirm the payment</h2>
                </div>
            </div>
            <div class="confirm-total">
                <span>You are paying</span>
                <strong>{{ fmt(selectedTotal) }}</strong>
                <small
                    >{{ selectedItems.length }} bill{{
                        selectedItems.length === 1 ? '' : 's'
                    }}
                    · each is recorded as its own expense in the ledger</small
                >
            </div>
            <table class="confirm-table">
                <thead>
                    <tr>
                        <th scope="col">Bill</th>
                        <th scope="col">Due</th>
                        <th scope="col" class="num">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in selectedItems" :key="item.key">
                        <td>
                            <strong>{{ item.name }}</strong>
                            <small>{{ itemDetail(item) }}</small>
                        </td>
                        <td>
                            {{ fmtDate(item.due_date) }}
                            <span v-if="item.overdue" class="chip chip-alert">Overdue</span>
                        </td>
                        <td class="num">{{ fmt(item.amount) }}</td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row" colspan="2">Total</th>
                        <td class="num">{{ fmt(selectedTotal) }}</td>
                    </tr>
                </tfoot>
            </table>
        </section>

        <!-- ── 3. Tender ─────────────────────────────────────────────── -->
        <section
            v-else-if="step === 'tender'"
            class="panel"
            aria-labelledby="tender-title"
        >
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">STEP 3 OF 3</p>
                    <h2 id="tender-title">How were these paid?</h2>
                </div>
            </div>
            <p class="intro">
                Choose the tender type actually used for
                <strong>{{ fmt(selectedTotal) }}</strong> across
                {{ selectedItems.length }} bill{{
                    selectedItems.length === 1 ? '' : 's'
                }}.
            </p>

            <p v-if="tendersLoading" class="state" role="status">
                Loading tender types…
            </p>
            <div v-else-if="tendersFailed" class="state state-error" role="alert">
                Couldn’t load the tender types. Nothing has been paid.
                <button type="button" class="ghost-button" @click="loadTenders">
                    Try again
                </button>
            </div>
            <p v-else-if="!tenders.length" class="state" role="status">
                No active tender types. Enable one in Settings → Payment Tenders
                first.
            </p>
            <fieldset v-else class="tender-grid">
                <legend class="sr-only">Tender type</legend>
                <label
                    v-for="t in tenders"
                    :key="t.id"
                    class="tender"
                    :class="{ 'is-on': tenderId === t.id }"
                >
                    <input
                        v-model="tenderId"
                        type="radio"
                        name="tender"
                        :value="t.id"
                        class="sr-only"
                    />
                    <Wallet :size="18" aria-hidden="true" />
                    <span>{{ t.name }}</span>
                    <Check
                        v-if="tenderId === t.id"
                        :size="16"
                        class="tender-check"
                        aria-hidden="true"
                    />
                </label>
            </fieldset>

            <label class="notes">
                <span>Note for the ledger <small>(optional)</small></span>
                <input
                    v-model="notes"
                    type="text"
                    maxlength="500"
                    placeholder="e.g. Paid via online banking, ref 12345"
                />
            </label>
        </section>

        <!-- ── Done ──────────────────────────────────────────────────── -->
        <section v-else class="panel done" aria-live="polite">
            <CheckCircle2 :size="40" aria-hidden="true" />
            <h2>{{ result?.paid }} bill{{ result?.paid === 1 ? '' : 's' }} paid.</h2>
            <p>
                {{ fmt(result?.total ?? 0) }} recorded as bill expenses with
                <strong>{{ result?.tender }}</strong>.
            </p>
            <div class="done-actions">
                <Link href="/bills" class="primary-action">
                    <ReceiptText :size="16" aria-hidden="true" />Back to bills
                </Link>
                <button type="button" class="secondary-action" @click="startOver">
                    <Layers :size="16" aria-hidden="true" />Pay more bills
                </button>
            </div>
        </section>

        <!-- ── Action bar ────────────────────────────────────────────── -->
        <div v-if="step !== 'done' && items.length" class="action-bar">
            <div class="action-summary">
                <strong>{{ fmt(selectedTotal) }}</strong>
                <span
                    >{{ selectedItems.length }} of {{ items.length }} selected</span
                >
            </div>
            <div class="action-buttons">
                <button
                    v-if="step === 'confirm'"
                    type="button"
                    class="secondary-action"
                    @click="go('select')"
                >
                    <ArrowLeft :size="16" aria-hidden="true" />Edit selection
                </button>
                <button
                    v-if="step === 'tender'"
                    type="button"
                    class="secondary-action"
                    :disabled="paying"
                    @click="go('confirm')"
                >
                    <ArrowLeft :size="16" aria-hidden="true" />Back
                </button>

                <button
                    v-if="step === 'select'"
                    type="button"
                    class="primary-action"
                    :disabled="!selectedItems.length"
                    @click="go('confirm')"
                >
                    Review {{ selectedItems.length }} bill{{
                        selectedItems.length === 1 ? '' : 's'
                    }}<ArrowRight :size="16" aria-hidden="true" />
                </button>
                <button
                    v-else-if="step === 'confirm'"
                    type="button"
                    class="primary-action"
                    @click="go('tender')"
                >
                    Confirm &amp; choose tender<ArrowRight
                        :size="16"
                        aria-hidden="true"
                    />
                </button>
                <button
                    v-else
                    type="button"
                    class="primary-action"
                    :disabled="paying || tenderId === null"
                    @click="pay"
                >
                    <Check :size="16" aria-hidden="true" />{{
                        paying
                            ? 'Recording…'
                            : `Pay ${fmt(selectedTotal)}${tenderName ? ` with ${tenderName}` : ''}`
                    }}
                </button>
            </div>
        </div>
    </div>
</template>

<style scoped>
.bulk-page {
    background: #f6f2e9;
    color: #24231e;
    min-height: 100%;
    padding: 34px clamp(16px, 3vw, 44px) 120px;
    font-family: Arial, Helvetica, sans-serif;
    color-scheme: light;
}
button,
a {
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
    padding: 0;
    margin: -1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
    border: 0;
}
input[type='checkbox'] {
    width: 18px;
    height: 18px;
    accent-color: #c3441c;
    flex-shrink: 0;
    cursor: pointer;
}

/* Heading */
.bulk-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 24px;
    margin-bottom: 24px;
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
.bulk-heading h1 {
    font-size: clamp(32px, 3.5vw, 48px);
    font-weight: 850;
    letter-spacing: -1.8px;
    line-height: 1.1;
    margin: 12px 0;
}
.bulk-heading h1 em {
    font-family: Georgia, serif;
    font-weight: 400;
    color: #ad3b19;
}
.intro {
    font-size: 13px;
    line-height: 1.6;
    color: #68665f;
    max-width: 620px;
}
.intro strong {
    color: #24231e;
}
.heading-meta {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 10px;
    font-size: 11px;
    color: #68665f;
    white-space: nowrap;
}
.back-link {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    padding: 9px 12px;
    background: #fffcf6;
    font-size: 11px;
    font-weight: 700;
    text-decoration: none;
}
.back-link:hover {
    background: #fff;
}

/* Stepper */
.stepper {
    display: flex;
    gap: 8px;
    list-style: none;
    margin: 0 0 18px;
    padding: 0;
}
.stepper li {
    flex: 1;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 12px 14px;
    border-radius: 6px;
    background: #fffcf6;
    border: 1px solid #ded7cb;
    font-size: 12px;
    font-weight: 700;
    color: #777268;
    min-width: 0;
}
.stepper li.is-current {
    background: #24231e;
    border-color: #24231e;
    color: #f6f2e9;
}
.stepper li.is-done {
    color: #376229;
}
.step-dot {
    display: grid;
    place-items: center;
    width: 24px;
    height: 24px;
    border-radius: 50%;
    flex-shrink: 0;
    background: #ece5da;
    font-size: 11px;
    font-weight: 800;
}
.is-current .step-dot {
    background: #c3441c;
    color: #fff;
}
.is-done .step-dot {
    background: #376229;
    color: #fff;
}
.step-label {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Panel */
.panel {
    background: #fffcf6;
    border: 1px solid #ded7cb;
    border-radius: 6px;
    padding: 23px;
}
.panel-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 18px;
}
.panel-heading .eyebrow {
    margin-bottom: 7px;
    font-size: 8px;
}
.panel h2 {
    font-size: 18px;
    font-weight: 800;
    letter-spacing: -0.5px;
    line-height: 1.3;
}
.ghost-button {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    padding: 8px 11px;
    background: transparent;
    font-size: 11px;
    font-weight: 700;
}
.ghost-button:hover {
    background: #f3ede3;
}
.spinning {
    animation: spin 0.9s linear infinite;
}
@keyframes spin {
    to {
        transform: rotate(360deg);
    }
}
.state {
    padding: 28px 4px;
    font-size: 13px;
    color: #68665f;
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.state-error {
    color: #a03015;
}
.state-empty {
    flex-direction: column;
    text-align: center;
    color: #376229;
    padding: 40px 10px;
}
.state-empty strong {
    font-size: 16px;
    color: #24231e;
}
.state-empty span {
    color: #68665f;
}

/* Selection */
.select-all {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 14px 16px;
    border-radius: 5px;
    background: #f2e5d8;
    border: 1px solid #e4c4ab;
    cursor: pointer;
    margin-bottom: 18px;
}
.select-all span {
    display: flex;
    flex-direction: column;
    gap: 3px;
}
.select-all strong {
    font-size: 14px;
    font-weight: 800;
}
.select-all small {
    font-size: 11px;
    color: #68665f;
    font-variant-numeric: tabular-nums;
}
.group + .group {
    margin-top: 20px;
}
.group-head {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 6px 2px 10px 16px;
    cursor: pointer;
}
.group-head strong {
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.4px;
    text-transform: uppercase;
}
.group-overdue strong {
    color: #a03015;
}
.group-head small {
    font-size: 11px;
    color: #777268;
}
.count-badge {
    font-size: 10px;
    font-weight: 800;
    background: #ece5da;
    border-radius: 10px;
    padding: 2px 7px;
}
.item-list {
    list-style: none;
    margin: 0;
    padding: 0;
    border-top: 1px solid #ece5da;
}
.item-list li {
    border-bottom: 1px solid #ece5da;
}
.item-list li.is-on {
    background: #fdf6ee;
}
.item-row {
    display: grid;
    grid-template-columns: 18px 4px minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 14px;
    min-height: 56px;
    padding: 10px 6px 10px 16px;
    cursor: pointer;
}
.item-row:hover {
    background: #f9f4ec;
}
.bill-mark {
    align-self: stretch;
    border-radius: 2px;
}
.mark-overdue {
    background: #c3441c;
}
.mark-upcoming {
    background: #d6a531;
}
.item-main {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}
.item-main strong {
    font-size: 14px;
    font-weight: 800;
    overflow-wrap: anywhere;
}
.item-main small {
    font-size: 11px;
    color: #777268;
}
.item-due {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    font-size: 12px;
    font-weight: 700;
    white-space: nowrap;
}
.item-due small {
    font-size: 9px;
    letter-spacing: 0.8px;
    text-transform: uppercase;
    color: #777268;
}
.item-amount {
    min-width: 96px;
    text-align: right;
    font-size: 15px;
    font-weight: 800;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.fine-print {
    margin-top: 14px;
    font-size: 11px;
    color: #777268;
}

/* Confirm */
.confirm-total {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 18px 20px;
    border-radius: 5px;
    background: #f2e5d8;
    border: 1px solid #e4c4ab;
    margin-bottom: 18px;
}
.confirm-total span {
    font-size: 11px;
    font-weight: 700;
    color: #68665f;
}
.confirm-total strong {
    font-size: clamp(28px, 3vw, 38px);
    letter-spacing: -1px;
    color: #ad3b19;
    font-variant-numeric: tabular-nums;
}
.confirm-total small {
    font-size: 11px;
    color: #68665f;
}
.confirm-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}
.confirm-table th,
.confirm-table td {
    padding: 12px 8px;
    border-bottom: 1px solid #ece5da;
    text-align: left;
    vertical-align: top;
}
.confirm-table thead th {
    font-size: 9px;
    letter-spacing: 1.2px;
    text-transform: uppercase;
    color: #777268;
}
.confirm-table td strong {
    display: block;
    font-weight: 800;
}
.confirm-table td small {
    display: block;
    margin-top: 3px;
    font-size: 11px;
    color: #777268;
}
.confirm-table .num {
    text-align: right;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
    font-weight: 700;
}
.confirm-table tfoot th,
.confirm-table tfoot td {
    font-size: 15px;
    font-weight: 800;
    border-bottom: 0;
}
.chip {
    display: inline-block;
    margin-left: 6px;
    border-radius: 3px;
    padding: 3px 6px;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 0.6px;
    text-transform: uppercase;
}
.chip-alert {
    background: #fbe9e4;
    color: #a03015;
}

/* Tender */
.tender-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 10px;
    margin: 18px 0 20px;
    border: 0;
    padding: 0;
}
.tender {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 56px;
    padding: 14px 16px;
    border-radius: 6px;
    border: 1px solid #d4cdbf;
    background: #fff;
    font-size: 14px;
    font-weight: 800;
    cursor: pointer;
}
.tender:hover {
    border-color: #c3441c;
}
.tender:focus-within {
    outline: 2px solid #c3441c;
    outline-offset: 2px;
}
.tender.is-on {
    border-color: #c3441c;
    background: #fbe9e4;
    color: #a03015;
}
.tender-check {
    margin-left: auto;
}
.notes {
    display: grid;
    gap: 7px;
    max-width: 560px;
    font-size: 11px;
    font-weight: 700;
    color: #68665f;
}
.notes small {
    font-weight: 400;
}
.notes input {
    height: 42px;
    border: 1px solid #d4cdbf;
    border-radius: 4px;
    padding: 0 12px;
    background: #fff;
    font-size: 13px;
    color: #24231e;
}
.notes input:focus {
    outline: 2px solid #c3441c;
    outline-offset: 0;
    border-color: #c3441c;
}

/* Done */
.done {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    gap: 10px;
    padding: 48px 20px;
    color: #376229;
}
.done h2 {
    font-size: 24px;
    color: #24231e;
}
.done p {
    font-size: 13px;
    color: #68665f;
}
.done-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 10px;
    margin-top: 12px;
}
.done .secondary-action {
    color: #24231e;
    border-color: #d4cdbf;
}

/* Actions */
.primary-action,
.secondary-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    min-height: 44px;
    border-radius: 4px;
    font-size: 12px;
    font-weight: 800;
    padding: 12px 16px;
    border: 0;
    text-decoration: none;
}
.primary-action {
    background: #c3441c;
    color: #fff;
}
.primary-action:hover:not(:disabled) {
    background: #a73513;
}
.secondary-action {
    border: 1px solid #ffffff40;
    background: transparent;
    color: #f6f2e9;
}
.secondary-action:hover:not(:disabled) {
    background: #ffffff12;
}
.action-bar {
    position: sticky;
    bottom: 12px;
    z-index: 5;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    margin-top: 18px;
    padding: 14px 18px;
    border-radius: 6px;
    background: #24231e;
    color: #f6f2e9;
    box-shadow: 0 12px 30px #24231e40;
}
.action-summary {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}
.action-summary strong {
    font-size: 20px;
    font-variant-numeric: tabular-nums;
}
.action-summary span {
    font-size: 11px;
    color: #c3bfb3;
}
.action-buttons {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    justify-content: flex-end;
}

@media (max-width: 720px) {
    .bulk-heading {
        flex-direction: column;
    }
    .heading-meta {
        align-items: flex-start;
        white-space: normal;
    }
    .stepper li {
        flex-direction: column;
        gap: 6px;
        padding: 10px 6px;
        text-align: center;
        font-size: 11px;
    }
    .panel {
        padding: 16px;
    }
    .item-row {
        grid-template-columns: 18px 4px minmax(0, 1fr) auto;
        gap: 10px;
        padding-left: 8px;
    }
    .item-due {
        grid-column: 3;
        grid-row: 2;
        flex-direction: row;
        gap: 5px;
        align-items: baseline;
        justify-self: start;
        font-size: 11px;
    }
    .item-amount {
        grid-column: 4;
        grid-row: 1 / span 2;
        min-width: 0;
    }
    .bill-mark,
    .item-row input {
        grid-row: 1 / span 2;
    }
    .confirm-table thead {
        display: none;
    }
    .action-bar {
        flex-direction: column;
        align-items: stretch;
    }
    .action-buttons {
        flex-direction: column-reverse;
    }
    .action-buttons button {
        width: 100%;
    }
}
</style>
