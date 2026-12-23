<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Check,
    ChevronDown,
    Copy,
    Eye,
    Minus,
    Pencil,
    Plus,
    Printer,
    Search,
    Trash2,
    X,
} from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import { toast } from 'vue-sonner';
import api from '@/utils/api';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Dashboard', href: '/dashboard' },
            { title: 'Order Detail', href: '#' },
        ],
    },
});

interface Modifier {
    name: string;
    price: number;
}
interface OrderItem {
    id: number;
    product_id: number;
    product_name: string;
    category_name: string | null;
    quantity: number;
    unit_price: number;
    unit_cost: number;
    subtotal: number;
    cost_subtotal: number;
    special_instructions: string | null;
    modifiers: Modifier[];
}
interface Payment {
    id: number;
    amount: number;
    tender: string;
    payment_tender_id: number | null;
    status: string;
    reference: string | null;
    created_at: string;
}
interface Order {
    id: number;
    queue_number: number | null;
    order_type: string;
    order_type_label: string;
    status: string;
    payment_status: string;
    table_number: string | null;
    customer_name: string | null;
    customer_contact: string | null;
    customer_address: string | null;
    notes: string | null;
    subtotal: number;
    discount_amount: number;
    tax_amount: number;
    total_amount: number;
    created_at: string;
    completed_at: string | null;
    created_by: string | null;
    public_token: string | null;
    items: OrderItem[];
    payments: Payment[];
}
interface Product {
    id: number;
    name: string;
    price: number;
    category?: { name: string } | null;
}
interface EditItem {
    product_id: number;
    product_name: string;
    unit_price: number;
    quantity: number;
}

interface PaymentTender {
    id: number;
    name: string;
}

const props = defineProps<{ order: Order; canCorrectTender: boolean }>();

const printing = ref(false);
const editing = ref(false);
const saving = ref(false);
const showPublicUrl = ref(false);
const urlCopied = ref(false);
// Bumped to replay the "printing" animation of the receipt
const printRun = ref(0);

const publicUrl = computed(() =>
    props.order.public_token
        ? `${window.location.origin}/public/orders/${props.order.public_token}`
        : null,
);

const copyPublicUrl = async () => {
    if (!publicUrl.value) {
        return;
    }

    await navigator.clipboard.writeText(publicUrl.value);
    urlCopied.value = true;
    setTimeout(() => {
        urlCopied.value = false;
    }, 2000);
};

const copyOrderNumber = async () => {
    try {
        await navigator.clipboard.writeText(String(props.order.id));
        toast.success(`Order #${props.order.id} copied`);
    } catch {
        // Clipboard can be blocked; nothing else to do.
    }
};

const products = ref<Product[]>([]);
const productSearch = ref('');
const showDropdown = ref(false);
const hideDropdownSoon = () =>
    setTimeout(() => {
        showDropdown.value = false;
    }, 150);

const editNotes = ref('');
const editDiscount = ref(0);
const editCreatedAt = ref('');
const editItems = ref<EditItem[]>([]);
const paymentTenders = ref<PaymentTender[]>([]);
const tenderChoices = ref<Record<number, number | null>>({});
const tenderLoading = ref(false);
const tenderLoadFailed = ref(false);
const savingTender = ref<number | null>(null);
const correctablePayments = computed(() =>
    props.canCorrectTender &&
    props.order.status !== 'cancelled' &&
    !['voided', 'refunded'].includes(props.order.payment_status)
        ? props.order.payments.filter(
              (payment) => payment.status === 'completed',
          )
        : [],
);
const hasTenderChanges = computed(() =>
    correctablePayments.value.some(
        (payment) =>
            tenderChoices.value[payment.id] !== undefined &&
            tenderChoices.value[payment.id] !== payment.payment_tender_id,
    ),
);
const hasOrderEdits = computed(
    () =>
        editNotes.value !== (props.order.notes ?? '') ||
        editDiscount.value !== (props.order.discount_amount ?? 0) ||
        editCreatedAt.value !==
            (props.order.created_at?.replace(' ', 'T').substring(0, 16) ??
                '') ||
        editItems.value.length !== props.order.items.length ||
        editItems.value.some(
            (item, index) =>
                item.product_id !== props.order.items[index]?.product_id ||
                item.quantity !== props.order.items[index]?.quantity,
        ),
);
const loadPaymentTenders = async () => {
    tenderLoading.value = true;
    tenderLoadFailed.value = false;

    try {
        const res = await api.get('/api/v1/payment-tenders');
        paymentTenders.value = res.data;
    } catch {
        tenderLoadFailed.value = true;
    } finally {
        tenderLoading.value = false;
    }
};

const savePaymentTender = async (payment: Payment) => {
    const tenderId = tenderChoices.value[payment.id];

    if (
        tenderId == null ||
        tenderId === payment.payment_tender_id ||
        savingTender.value !== null
    ) {
        return;
    }

    savingTender.value = payment.id;

    try {
        await api.patch(
            `/api/v1/orders/${props.order.id}/payments/${payment.id}/tender`,
            {
                payment_tender_id: tenderId,
                expected_payment_tender_id: payment.payment_tender_id,
            },
        );
        toast.success('Payment tender corrected. Paid amount unchanged.');
        router.reload({
            only: ['order'],
            onSuccess: () => {
                if (!hasOrderEdits.value && !hasTenderChanges.value) {
                    editing.value = false;
                    printRun.value++;
                }
            },
            onFinish: () => {
                savingTender.value = null;
            },
        });
    } catch (err: any) {
        toast.error(
            err.response?.data?.message ?? 'Could not correct payment tender',
        );
        savingTender.value = null;
    }
};

const backUrl = new URLSearchParams(window.location.search).get('back');
const goBack = () => (backUrl ? router.visit(backUrl) : window.history.back());

const fmt = (v: number) =>
    '₱' + v.toLocaleString('en-PH', { minimumFractionDigits: 2 });

const toDate = (s: string) => new Date(s.replace(' ', 'T'));
const fmtDatetime = (s: string | null) => {
    if (!s) {
        return '—';
    }

    return toDate(s).toLocaleString('en-PH', {
        month: 'short',
        day: 'numeric',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    });
};
const fmtDate = (s: string) =>
    toDate(s).toLocaleDateString('en-PH', {
        month: 'short',
        day: '2-digit',
        year: 'numeric',
    });
const fmtTime = (s: string) =>
    toDate(s).toLocaleTimeString('en-PH', {
        hour: '2-digit',
        minute: '2-digit',
        hour12: true,
    });

const statusLabel: Record<string, string> = {
    pending: 'Pending',
    preparing: 'Preparing',
    ready: 'Ready',
    completed: 'Completed',
    cancelled: 'Cancelled',
};
const payLabel: Record<string, string> = {
    paid: 'Paid',
    pending: 'Unpaid',
    refunded: 'Refunded',
    voided: 'Voided',
};

// ── Status tracker ──
const steps = ['pending', 'preparing', 'ready', 'completed'] as const;
const stepIndex = computed(() =>
    steps.indexOf(props.order.status as (typeof steps)[number]),
);
const cancelled = computed(() => props.order.status === 'cancelled');
const turnaround = computed(() => {
    if (!props.order.completed_at || !props.order.created_at) {
        return null;
    }

    const mins = Math.round(
        (toDate(props.order.completed_at).getTime() -
            toDate(props.order.created_at).getTime()) /
            60000,
    );

    if (mins < 0) {
        return null;
    }

    return mins < 60
        ? `${mins} min`
        : `${Math.floor(mins / 60)} hr ${mins % 60} min`;
});

// ── Money ──
const qtyTotal = computed(() =>
    props.order.items.reduce((s, i) => s + i.quantity, 0),
);
const totalCost = computed(() =>
    props.order.items.reduce((s, i) => s + i.cost_subtotal, 0),
);
const grossProfit = computed(() => props.order.total_amount - totalCost.value);
const margin = computed(() =>
    props.order.total_amount > 0
        ? Math.round((grossProfit.value / props.order.total_amount) * 100)
        : 0,
);
const paidTotal = computed(() =>
    props.order.payments
        .filter((p) => !['refunded', 'voided', 'failed'].includes(p.status))
        .reduce((s, p) => s + p.amount, 0),
);
const balance = computed(
    () => Math.round((props.order.total_amount - paidTotal.value) * 100) / 100,
);

// ── Receipt interaction ──
const openItems = ref<Set<number>>(new Set());
const toggleItem = (id: number) => {
    const next = new Set(openItems.value);

    if (next.has(id)) {
        next.delete(id);
    } else {
        next.add(id);
    }

    openItems.value = next;
};
const allOpen = computed(
    () =>
        props.order.items.length > 0 &&
        openItems.value.size === props.order.items.length,
);
const toggleAll = () => {
    openItems.value = allOpen.value
        ? new Set()
        : new Set(props.order.items.map((i) => i.id));
};

// Decorative barcode bars derived from the order number so each receipt looks unique
const barcode = computed(() => {
    const seed = String(props.order.id).padStart(6, '0') + '7319';

    return Array.from({ length: 34 }, (_, i) => {
        const d = Number(seed[i % seed.length]);

        return { w: 1 + ((d + i) % 3), gap: 1 + (d % 2) };
    });
});

// ── Swipe deck (phones) ──
const deck = ref<HTMLElement | null>(null);
const deckIndex = ref(0);
const stubCount = computed(
    () =>
        2 +
        (hasCustomer.value ? 1 : 0) +
        (totalCost.value > 0 ? 1 : 0) +
        (publicUrl.value ? 1 : 0),
);
const hasCustomer = computed(
    () =>
        !!(
            props.order.customer_name ||
            props.order.table_number ||
            props.order.customer_contact ||
            props.order.customer_address
        ),
);
const onDeckScroll = () => {
    const el = deck.value;

    if (!el || !el.firstElementChild) {
        return;
    }

    const w = (el.firstElementChild as HTMLElement).offsetWidth + 12;
    deckIndex.value = Math.round(el.scrollLeft / w);
};
const goToStub = (i: number) => {
    const el = deck.value;

    if (!el || !el.firstElementChild) {
        return;
    }

    const w = (el.firstElementChild as HTMLElement).offsetWidth + 12;
    el.scrollTo({ left: i * w, behavior: 'smooth' });
};

onMounted(() => {
    printRun.value++;
});

// ── Edit ──
const editTotal = computed(() =>
    Math.max(
        0,
        editItems.value.reduce((s, i) => s + i.unit_price * i.quantity, 0) -
            (editDiscount.value || 0),
    ),
);

const filteredProducts = computed(() => {
    const q = productSearch.value.toLowerCase().trim();

    if (!q) {
        return products.value.slice(0, 20);
    }

    return products.value
        .filter((p) => p.name.toLowerCase().includes(q))
        .slice(0, 20);
});

const startEdit = async () => {
    if (!products.value.length) {
        try {
            const res = await api.get('/api/v1/products');
            products.value = res.data;
        } catch {
            toast.error('Could not load products');

            return;
        }
    }

    editNotes.value = props.order.notes ?? '';
    editDiscount.value = props.order.discount_amount ?? 0;
    editCreatedAt.value = props.order.created_at
        ? props.order.created_at.replace(' ', 'T').substring(0, 16)
        : '';
    editItems.value = props.order.items.map((i) => ({
        product_id: i.product_id,
        product_name: i.product_name,
        unit_price: i.unit_price,
        quantity: i.quantity,
    }));
    productSearch.value = '';
    showDropdown.value = false;
    tenderChoices.value = Object.fromEntries(
        props.order.payments.map((payment) => [
            payment.id,
            payment.payment_tender_id,
        ]),
    );
    editing.value = true;

    if (correctablePayments.value.length) {
        void loadPaymentTenders();
    }

    window.scrollTo({ top: 0, behavior: 'smooth' });
};

const cancelEdit = () => {
    editing.value = false;
};

const addProduct = (p: Product) => {
    const existing = editItems.value.find((i) => i.product_id === p.id);

    if (existing) {
        existing.quantity++;
    } else {
        editItems.value.push({
            product_id: p.id,
            product_name: p.name,
            unit_price: p.price,
            quantity: 1,
        });
    }

    productSearch.value = '';
    showDropdown.value = false;
};

const changeQty = (index: number, delta: number) => {
    editItems.value[index].quantity = Math.max(
        1,
        editItems.value[index].quantity + delta,
    );
};

const removeItem = (index: number) => {
    editItems.value.splice(index, 1);
};

const saveEdit = async () => {
    if (hasTenderChanges.value || savingTender.value !== null) {
        toast.error('Save or reset the payment tender selection first');

        return;
    }

    if (!hasOrderEdits.value) {
        editing.value = false;

        return;
    }

    if (editItems.value.length === 0) {
        toast.error('Order must have at least one item');

        return;
    }

    saving.value = true;

    try {
        await api.put('/api/v1/orders/' + props.order.id, {
            notes: editNotes.value || null,
            discount_amount: editDiscount.value || 0,
            created_at: editCreatedAt.value || null,
            items: editItems.value.map((i) => ({
                product_id: i.product_id,
                quantity: i.quantity,
            })),
        });
        toast.success('Order updated');
        editing.value = false;
        router.reload({ onSuccess: () => printRun.value++ });
    } catch (err: any) {
        toast.error(
            err.response?.data?.message ?? err?.message ?? 'Save failed',
        );
    } finally {
        saving.value = false;
    }
};

const reprintReceipt = async () => {
    printing.value = true;

    try {
        await api.post('/api/v1/print-jobs', { order_id: props.order.id });
        toast.success('Receipt sent to printer');
        printRun.value++;
    } catch (err: any) {
        toast.error(
            err.response?.data?.message ?? err?.message ?? 'Print failed',
        );
    } finally {
        printing.value = false;
    }
};
</script>

<template>
    <Head :title="`Order #${order.id}`" />

    <div class="order-page">
        <!-- ── Heading ── -->
        <header class="order-heading">
            <button class="back-btn" title="Back" @click="goBack()">
                <ArrowLeft :size="16" />
            </button>
            <div class="heading-text">
                <p class="eyebrow">Bypass Grill / Order detail</p>
                <h1>
                    Order <em>#{{ order.id }}</em>
                </h1>
            </div>
            <div class="heading-actions">
                <button v-if="!editing" class="action-ghost" @click="startEdit">
                    <Pencil :size="14" /> Edit
                </button>
                <button
                    v-if="publicUrl"
                    class="action-ghost"
                    @click="showPublicUrl = true"
                >
                    <Eye :size="14" /> Share
                </button>
                <button
                    class="action-primary"
                    :disabled="printing"
                    @click="reprintReceipt"
                >
                    <Printer :size="14" />
                    {{ printing ? 'Printing…' : 'Reprint' }}
                </button>
            </div>
        </header>

        <div class="layout">
            <!-- ════════ Left: the receipt (or the editor) ════════ -->
            <div class="receipt-col">
                <!-- Edit mode -->
                <section v-if="editing" class="paper edit-paper">
                    <div class="paper-head">
                        <div>
                            <p class="mono-label">Editing</p>
                            <h2>Order #{{ order.id }}</h2>
                        </div>
                        <button
                            class="icon-btn"
                            title="Cancel edit"
                            @click="cancelEdit"
                        >
                            <X :size="16" />
                        </button>
                    </div>

                    <div class="edit-fields">
                        <label class="field">
                            <span>Notes</span>
                            <textarea
                                v-model="editNotes"
                                rows="2"
                                placeholder="Order notes…"
                            />
                        </label>
                        <div class="field-row">
                            <label class="field">
                                <span>Date &amp; time</span>
                                <input
                                    v-model="editCreatedAt"
                                    type="datetime-local"
                                />
                            </label>
                            <label class="field">
                                <span>Discount (₱)</span>
                                <input
                                    v-model.number="editDiscount"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                />
                            </label>
                        </div>
                    </div>

                    <section
                        v-if="correctablePayments.length"
                        class="tender-edit"
                        aria-label="Payment tender"
                    >
                        <p class="mono-label">Payment tender</p>
                        <p class="tender-hint">
                            Correct the recorded tender without collecting
                            another payment or changing the order total. Review
                            any previously closed deposit count separately.
                        </p>
                        <p
                            v-if="tenderLoading"
                            class="tender-hint"
                            role="status"
                        >
                            Loading tenders…
                        </p>
                        <div
                            v-else-if="tenderLoadFailed"
                            class="tender-hint"
                            role="alert"
                        >
                            Could not load tenders.
                            <button
                                type="button"
                                class="action-ghost"
                                @click="loadPaymentTenders"
                            >
                                Retry
                            </button>
                        </div>
                        <div
                            v-else
                            v-for="payment in correctablePayments"
                            :key="payment.id"
                            class="tender-payment"
                        >
                            <label class="field">
                                <span
                                    >Payment #{{ payment.id }} ·
                                    {{ fmt(payment.amount) }}</span
                                >
                                <select
                                    v-model.number="tenderChoices[payment.id]"
                                    :disabled="savingTender !== null || saving"
                                >
                                    <option
                                        v-if="
                                            !paymentTenders.some(
                                                (tender) =>
                                                    tender.id ===
                                                    payment.payment_tender_id,
                                            )
                                        "
                                        :value="payment.payment_tender_id"
                                    >
                                        {{
                                            payment.payment_tender_id == null
                                                ? 'Untagged'
                                                : payment.tender + ' (inactive)'
                                        }}
                                    </option>
                                    <option
                                        v-for="tender in paymentTenders"
                                        :key="tender.id"
                                        :value="tender.id"
                                    >
                                        {{ tender.name }}
                                    </option>
                                </select>
                            </label>
                            <button
                                type="button"
                                class="action-ghost tender-save"
                                :disabled="
                                    savingTender !== null ||
                                    saving ||
                                    tenderChoices[payment.id] == null ||
                                    tenderChoices[payment.id] ===
                                        payment.payment_tender_id
                                "
                                @click="savePaymentTender(payment)"
                            >
                                <Check :size="14" />
                                {{
                                    savingTender === payment.id
                                        ? 'Saving…'
                                        : 'Save tender'
                                }}
                            </button>
                        </div>
                        <p
                            v-if="hasTenderChanges"
                            class="tender-hint"
                            role="status"
                        >
                            Save the tender above before saving other order
                            changes.
                        </p>
                    </section>

                    <p class="mono-label">Items</p>
                    <div class="edit-items">
                        <div
                            v-for="(item, idx) in editItems"
                            :key="item.product_id"
                            class="edit-item-row"
                        >
                            <div class="edit-item-info">
                                <strong>{{ item.product_name }}</strong>
                                <small>{{ fmt(item.unit_price) }} each</small>
                            </div>
                            <div class="qty-ctrl">
                                <button
                                    :aria-label="`Fewer ${item.product_name}`"
                                    @click="changeQty(idx, -1)"
                                >
                                    <Minus :size="13" />
                                </button>
                                <span>{{ item.quantity }}</span>
                                <button
                                    :aria-label="`More ${item.product_name}`"
                                    @click="changeQty(idx, 1)"
                                >
                                    <Plus :size="13" />
                                </button>
                            </div>
                            <span class="edit-item-total">{{
                                fmt(item.unit_price * item.quantity)
                            }}</span>
                            <button
                                class="remove-btn"
                                title="Remove"
                                @click="removeItem(idx)"
                            >
                                <Trash2 :size="15" />
                            </button>
                        </div>
                        <div v-if="editItems.length === 0" class="edit-empty">
                            No items. Add a product below.
                        </div>
                    </div>

                    <p class="mono-label" style="margin-top: 18px">
                        Add product
                    </p>
                    <div class="search-wrap">
                        <Search :size="14" class="search-icon" />
                        <input
                            v-model="productSearch"
                            placeholder="Search product name…"
                            class="search-input"
                            @focus="showDropdown = true"
                            @blur="hideDropdownSoon"
                        />
                        <div
                            v-if="showDropdown && filteredProducts.length"
                            class="search-dropdown"
                        >
                            <button
                                v-for="p in filteredProducts"
                                :key="p.id"
                                class="search-row"
                                @mousedown.prevent="addProduct(p)"
                            >
                                <span>{{ p.name }}</span>
                                <span>{{ fmt(p.price) }}</span>
                            </button>
                        </div>
                    </div>

                    <div class="rule" />
                    <div class="grand-total">
                        <span>New total</span>
                        <strong>{{ fmt(editTotal) }}</strong>
                    </div>

                    <div class="edit-actions">
                        <button
                            class="action-primary"
                            :disabled="
                                saving ||
                                savingTender !== null ||
                                hasTenderChanges ||
                                editItems.length === 0
                            "
                            @click="saveEdit"
                        >
                            <Check :size="14" />
                            {{ saving ? 'Saving…' : 'Save changes' }}
                        </button>
                        <button class="action-ghost" @click="cancelEdit">
                            Cancel
                        </button>
                    </div>
                </section>

                <!-- Receipt -->
                <div v-else class="printer">
                    <div class="printer-slot" aria-hidden="true" />
                    <article
                        :key="printRun"
                        class="paper receipt"
                        aria-label="Receipt"
                    >
                        <span
                            class="stamp"
                            :class="`stamp-${cancelled ? 'cancelled' : order.payment_status}`"
                            aria-hidden="true"
                        >
                            {{
                                cancelled
                                    ? 'Cancelled'
                                    : (payLabel[order.payment_status] ??
                                      order.payment_status)
                            }}
                        </span>

                        <div class="receipt-top">
                            <p class="store">BYPASS GRILL</p>
                            <p class="store-sub">Official order slip</p>
                        </div>

                        <button
                            class="order-no"
                            title="Copy order number"
                            @click="copyOrderNumber"
                        >
                            <span class="mono-label">Order no.</span>
                            <strong>#{{ order.id }}</strong>
                            <Copy :size="12" class="copy-hint" />
                        </button>

                        <div v-if="order.queue_number" class="queue">
                            <span>Queue</span>
                            <strong>{{ order.queue_number }}</strong>
                        </div>

                        <dl class="meta">
                            <div>
                                <dt>Date</dt>
                                <dd>{{ fmtDate(order.created_at) }}</dd>
                            </div>
                            <div>
                                <dt>Time</dt>
                                <dd>{{ fmtTime(order.created_at) }}</dd>
                            </div>
                            <div>
                                <dt>Type</dt>
                                <dd>{{ order.order_type_label }}</dd>
                            </div>
                            <div v-if="order.table_number">
                                <dt>Table</dt>
                                <dd>{{ order.table_number }}</dd>
                            </div>
                            <div v-if="order.created_by">
                                <dt>Cashier</dt>
                                <dd>{{ order.created_by }}</dd>
                            </div>
                        </dl>

                        <div class="rule" />

                        <div class="lines-head">
                            <span
                                >{{ qtyTotal }} item{{
                                    qtyTotal === 1 ? '' : 's'
                                }}</span
                            >
                            <button class="mini-link" @click="toggleAll">
                                {{
                                    allOpen ? 'Collapse all' : 'Tap for details'
                                }}
                            </button>
                        </div>

                        <ul class="lines">
                            <li
                                v-for="(item, i) in order.items"
                                :key="item.id"
                                class="line"
                                :class="{ open: openItems.has(item.id) }"
                                :style="{ '--i': i }"
                            >
                                <button
                                    class="line-main"
                                    :aria-expanded="openItems.has(item.id)"
                                    @click="toggleItem(item.id)"
                                >
                                    <span class="line-qty"
                                        >{{ item.quantity }}×</span
                                    >
                                    <span class="line-name">
                                        {{ item.product_name }}
                                        <span
                                            v-if="
                                                item.modifiers.length ||
                                                item.special_instructions
                                            "
                                            class="line-flag"
                                            >•</span
                                        >
                                    </span>
                                    <span class="line-amt">{{
                                        fmt(item.subtotal)
                                    }}</span>
                                    <ChevronDown
                                        :size="13"
                                        class="line-caret"
                                    />
                                </button>
                                <div
                                    v-for="m in item.modifiers"
                                    :key="m.name"
                                    class="line-mod"
                                >
                                    <span>+ {{ m.name }}</span>
                                    <span>{{
                                        m.price ? fmt(m.price) : ''
                                    }}</span>
                                </div>
                                <div class="line-detail">
                                    <div class="line-detail-inner">
                                        <div>
                                            <span>Unit price</span>
                                            <span>{{
                                                fmt(item.unit_price)
                                            }}</span>
                                        </div>
                                        <div v-if="item.category_name">
                                            <span>Category</span>
                                            <span>{{
                                                item.category_name
                                            }}</span>
                                        </div>
                                        <div v-if="item.unit_cost > 0">
                                            <span>Cost</span>
                                            <span>{{
                                                fmt(item.cost_subtotal)
                                            }}</span>
                                        </div>
                                        <div v-if="item.unit_cost > 0">
                                            <span>Item profit</span>
                                            <span
                                                :class="
                                                    item.subtotal -
                                                        item.cost_subtotal >=
                                                    0
                                                        ? 'pos'
                                                        : 'neg'
                                                "
                                                >{{
                                                    fmt(
                                                        item.subtotal -
                                                            item.cost_subtotal,
                                                    )
                                                }}</span
                                            >
                                        </div>
                                        <p
                                            v-if="item.special_instructions"
                                            class="line-note"
                                        >
                                            “{{ item.special_instructions }}”
                                        </p>
                                    </div>
                                </div>
                            </li>
                        </ul>

                        <div class="rule" />

                        <dl class="sums">
                            <div>
                                <dt>Subtotal</dt>
                                <dd>{{ fmt(order.subtotal) }}</dd>
                            </div>
                            <div v-if="order.discount_amount > 0" class="disc">
                                <dt>Discount</dt>
                                <dd>−{{ fmt(order.discount_amount) }}</dd>
                            </div>
                            <div v-if="order.tax_amount > 0">
                                <dt>Tax</dt>
                                <dd>{{ fmt(order.tax_amount) }}</dd>
                            </div>
                        </dl>

                        <div class="grand-total">
                            <span>Total</span>
                            <strong>{{ fmt(order.total_amount) }}</strong>
                        </div>

                        <div class="rule" />

                        <dl class="sums tenders">
                            <div v-for="p in order.payments" :key="p.id">
                                <dt>
                                    {{ p.tender }}
                                    <small v-if="p.reference"
                                        >Ref {{ p.reference }}</small
                                    >
                                    <small
                                        v-if="
                                            p.status !== 'completed' &&
                                            p.status !== 'paid'
                                        "
                                        class="tender-status"
                                        >{{ p.status }}</small
                                    >
                                </dt>
                                <dd>{{ fmt(p.amount) }}</dd>
                            </div>
                            <div
                                v-if="!order.payments.length"
                                class="muted-row"
                            >
                                <dt>No payment recorded</dt>
                                <dd>—</dd>
                            </div>
                            <div v-if="balance > 0.009" class="due">
                                <dt>Balance due</dt>
                                <dd>{{ fmt(balance) }}</dd>
                            </div>
                            <div v-else-if="balance < -0.009">
                                <dt>Change</dt>
                                <dd>{{ fmt(-balance) }}</dd>
                            </div>
                        </dl>

                        <template v-if="order.notes">
                            <div class="rule" />
                            <p class="mono-label">Notes</p>
                            <p class="receipt-notes">{{ order.notes }}</p>
                        </template>

                        <div class="rule" />

                        <div class="barcode" aria-hidden="true">
                            <span
                                v-for="(b, i) in barcode"
                                :key="i"
                                :style="{
                                    width: `${b.w}px`,
                                    marginRight: `${b.gap}px`,
                                }"
                            />
                        </div>
                        <p class="thanks">Thank you, see you again!</p>
                        <p class="fine">{{ fmtDatetime(order.created_at) }}</p>
                    </article>
                </div>
            </div>

            <!-- ════════ Right: ticket stubs (swipe deck on phones) ════════ -->
            <aside class="stubs-col">
                <div ref="deck" class="deck" @scroll.passive="onDeckScroll">
                    <!-- Status -->
                    <section class="stub">
                        <header class="stub-head">
                            <p class="mono-label">Kitchen status</p>
                            <h3 :class="`txt-${order.status}`">
                                <span
                                    class="dot"
                                    :class="{
                                        pulse: [
                                            'pending',
                                            'preparing',
                                        ].includes(order.status),
                                    }"
                                />
                                {{ statusLabel[order.status] ?? order.status }}
                            </h3>
                        </header>
                        <div class="stub-body">
                            <p v-if="cancelled" class="stub-copy">
                                This order was cancelled.
                            </p>
                            <ol v-else class="track">
                                <li
                                    v-for="(s, i) in steps"
                                    :key="s"
                                    :class="{
                                        done: i < stepIndex,
                                        now: i === stepIndex,
                                    }"
                                >
                                    <span class="track-dot">
                                        <Check
                                            v-if="
                                                i < stepIndex ||
                                                (i === stepIndex &&
                                                    s === 'completed')
                                            "
                                            :size="11"
                                        />
                                    </span>
                                    <span>{{ statusLabel[s] }}</span>
                                </li>
                            </ol>
                            <dl class="stub-list">
                                <div>
                                    <dt>Placed</dt>
                                    <dd>{{ fmtDatetime(order.created_at) }}</dd>
                                </div>
                                <div v-if="order.completed_at">
                                    <dt>Completed</dt>
                                    <dd>
                                        {{ fmtDatetime(order.completed_at) }}
                                    </dd>
                                </div>
                                <div v-if="turnaround">
                                    <dt>Turnaround</dt>
                                    <dd>{{ turnaround }}</dd>
                                </div>
                            </dl>
                        </div>
                    </section>

                    <!-- Payment -->
                    <section class="stub">
                        <header class="stub-head">
                            <p class="mono-label">Payment</p>
                            <h3 :class="`pay-${order.payment_status}`">
                                {{
                                    payLabel[order.payment_status] ??
                                    order.payment_status
                                }}
                            </h3>
                        </header>
                        <div class="stub-body">
                            <div class="big-figure">
                                <span>Paid</span>
                                <strong>{{ fmt(paidTotal) }}</strong>
                                <small>of {{ fmt(order.total_amount) }}</small>
                            </div>
                            <div class="meter" aria-hidden="true">
                                <span
                                    :style="{
                                        width: `${Math.min(100, order.total_amount > 0 ? (paidTotal / order.total_amount) * 100 : 0)}%`,
                                    }"
                                />
                            </div>
                            <dl class="stub-list">
                                <div v-for="p in order.payments" :key="p.id">
                                    <dt>
                                        {{ p.tender }}
                                        <small>{{
                                            fmtTime(p.created_at)
                                        }}</small>
                                    </dt>
                                    <dd>{{ fmt(p.amount) }}</dd>
                                </div>
                                <div v-if="!order.payments.length">
                                    <dt>No tender yet</dt>
                                    <dd>—</dd>
                                </div>
                            </dl>
                        </div>
                    </section>

                    <!-- Customer -->
                    <section v-if="hasCustomer" class="stub">
                        <header class="stub-head">
                            <p class="mono-label">Customer</p>
                            <h3>{{ order.customer_name ?? 'Walk-in' }}</h3>
                        </header>
                        <div class="stub-body">
                            <dl class="stub-list">
                                <div>
                                    <dt>Order type</dt>
                                    <dd>{{ order.order_type_label }}</dd>
                                </div>
                                <div v-if="order.table_number">
                                    <dt>Table</dt>
                                    <dd>{{ order.table_number }}</dd>
                                </div>
                                <div v-if="order.customer_contact">
                                    <dt>Contact</dt>
                                    <dd>
                                        <a
                                            :href="`tel:${order.customer_contact}`"
                                            >{{ order.customer_contact }}</a
                                        >
                                    </dd>
                                </div>
                                <div
                                    v-if="order.customer_address"
                                    class="stack"
                                >
                                    <dt>Address</dt>
                                    <dd>{{ order.customer_address }}</dd>
                                </div>
                            </dl>
                        </div>
                    </section>

                    <!-- Profit -->
                    <section v-if="totalCost > 0" class="stub stub-dark">
                        <header class="stub-head">
                            <p class="mono-label">Internal · not printed</p>
                            <h3>Gross profit</h3>
                        </header>
                        <div class="stub-body">
                            <div class="big-figure">
                                <span>Profit</span>
                                <strong
                                    :class="grossProfit >= 0 ? 'pos' : 'neg'"
                                    >{{ fmt(grossProfit) }}</strong
                                >
                                <small>{{ margin }}% margin</small>
                            </div>
                            <dl class="stub-list">
                                <div>
                                    <dt>Sales</dt>
                                    <dd>{{ fmt(order.total_amount) }}</dd>
                                </div>
                                <div>
                                    <dt>Cost of goods</dt>
                                    <dd>−{{ fmt(totalCost) }}</dd>
                                </div>
                            </dl>
                        </div>
                    </section>

                    <!-- Share -->
                    <section v-if="publicUrl" class="stub stub-share">
                        <header class="stub-head">
                            <p class="mono-label">Customer tracking</p>
                            <h3>Share live status</h3>
                        </header>
                        <div class="stub-body">
                            <p class="stub-copy">
                                The customer can follow this order from their
                                phone.
                            </p>
                            <button
                                class="action-ghost"
                                @click="showPublicUrl = true"
                            >
                                <Eye :size="14" /> Get the link
                            </button>
                        </div>
                    </section>
                </div>

                <div class="deck-dots" role="tablist" aria-label="Cards">
                    <button
                        v-for="i in stubCount"
                        :key="i"
                        role="tab"
                        :aria-selected="deckIndex === i - 1"
                        :aria-label="`Card ${i}`"
                        :class="{ on: deckIndex === i - 1 }"
                        @click="goToStub(i - 1)"
                    />
                </div>
            </aside>
        </div>

        <!-- ── Phone action bar ── -->
        <nav v-if="!editing" class="action-bar" aria-label="Order actions">
            <button @click="startEdit">
                <Pencil :size="17" /><span>Edit</span>
            </button>
            <button v-if="publicUrl" @click="showPublicUrl = true">
                <Eye :size="17" /><span>Share</span>
            </button>
            <button
                class="bar-primary"
                :disabled="printing"
                @click="reprintReceipt"
            >
                <Printer :size="17" /><span>{{
                    printing ? 'Printing…' : 'Reprint'
                }}</span>
            </button>
        </nav>
    </div>

    <!-- ── Public URL modal ── -->
    <Teleport to="body">
        <Transition name="fade">
            <div
                v-if="showPublicUrl"
                class="modal-backdrop"
                @click.self="showPublicUrl = false"
            >
                <div class="modal-panel">
                    <header class="modal-header">
                        <div>
                            <p class="mono-label">Public order URL</p>
                            <h2>Share with customer</h2>
                        </div>
                        <button class="icon-btn" @click="showPublicUrl = false">
                            <X :size="16" />
                        </button>
                    </header>
                    <p class="stub-copy">
                        The customer can track their order status using this
                        link.
                    </p>
                    <div class="url-box">{{ publicUrl }}</div>
                    <div class="modal-actions">
                        <button
                            :class="[
                                'action-primary',
                                urlCopied ? 'action-success' : '',
                            ]"
                            @click="copyPublicUrl"
                        >
                            <Check v-if="urlCopied" :size="14" /><Copy
                                v-else
                                :size="14"
                            />
                            {{ urlCopied ? 'Copied!' : 'Copy link' }}
                        </button>
                        <a
                            :href="publicUrl!"
                            target="_blank"
                            class="action-ghost"
                        >
                            <Eye :size="14" /> Open
                        </a>
                    </div>
                </div>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.order-page,
.modal-backdrop {
    --bg: #f6f2e9;
    --ink: #24231e;
    --muted: #68665f;
    --soft: #8a857a;
    --line: #ded7cb;
    --paper: #fffdf7;
    --accent: #ad3b19;
    --accent-strong: #c3441c;
    --good: #376229;
    --bad: #a03015;
    --mono:
        ui-monospace, 'SFMono-Regular', Menlo, Consolas, 'Courier New',
        monospace;
}
.order-page {
    background: var(--bg);
    color: var(--ink);
    min-height: 100%;
    padding: 28px clamp(16px, 3vw, 40px) 40px;
    font-family: Arial, Helvetica, sans-serif;
    color-scheme: light;
    max-width: 1100px;
}

/* ── Heading ── */
.order-heading {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 26px;
}
.heading-text {
    flex: 1;
    min-width: 0;
}
.back-btn {
    display: grid;
    place-items: center;
    width: 38px;
    height: 38px;
    border: 1px solid #d4cdbf;
    border-radius: 50%;
    background: var(--paper);
    color: var(--ink);
    flex-shrink: 0;
}
.back-btn:hover {
    background: #efeadf;
}
.eyebrow {
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.4px;
    color: var(--accent);
    text-transform: uppercase;
}
.order-heading h1 {
    font-size: clamp(24px, 3vw, 38px);
    font-weight: 850;
    letter-spacing: -1.2px;
    line-height: 1.1;
    margin-top: 6px;
}
.order-heading h1 em {
    font-family: Georgia, serif;
    font-weight: 400;
    color: var(--accent);
    font-style: normal;
}
.heading-actions {
    display: flex;
    gap: 9px;
}
.action-primary,
.action-ghost {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 800;
    padding: 10px 16px;
    white-space: nowrap;
    text-decoration: none;
    transition:
        background 0.15s,
        transform 0.1s;
}
.action-primary:active,
.action-ghost:active {
    transform: scale(0.97);
}
.action-primary {
    background: var(--accent-strong);
    color: #fff;
    border: none;
}
.action-primary:hover:not(:disabled) {
    background: #a73513;
}
.action-primary:disabled {
    opacity: 0.55;
}
.action-success {
    background: var(--good) !important;
}
.action-ghost {
    border: 1px solid #d4cdbf;
    background: var(--paper);
    color: var(--ink);
}
.action-ghost:hover {
    background: #efeadf;
}
.icon-btn {
    display: grid;
    place-items: center;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    border: none;
    background: transparent;
    color: var(--muted);
}
.icon-btn:hover {
    background: #efeadf;
    color: var(--ink);
}

/* ── Layout ── */
.layout {
    display: grid;
    grid-template-columns: minmax(0, 440px) minmax(0, 1fr);
    gap: 32px;
    align-items: start;
}

/* ── Paper (shared by the receipt and the editor) ── */
.mono-label {
    font-family: var(--mono);
    font-size: 10px;
    letter-spacing: 1.6px;
    text-transform: uppercase;
    color: var(--soft);
}
.paper {
    position: relative;
    background: var(--paper);
    padding: 26px 24px 30px;
    font-family: var(--mono);
    font-size: 13px;
    /* Faint thermal-paper grain */
    background-image: repeating-linear-gradient(
        0deg,
        transparent 0 3px,
        #24231e05 3px 4px
    );
}
.rule {
    border-top: 1.5px dashed #cfc7b8;
    margin: 16px 0;
}

/* Printer slot + paper "printing" out of it */
.printer {
    position: relative;
    filter: drop-shadow(0 14px 22px #24231e1f) drop-shadow(0 2px 3px #24231e14);
}
.printer-slot {
    position: relative;
    z-index: 2;
    height: 14px;
    margin: 0 -8px;
    border-radius: 8px;
    background: linear-gradient(#3a3832, #24231e);
    box-shadow: inset 0 -3px 0 #0006;
}
.receipt {
    margin: -6px 6px 0;
    padding-top: 30px;
    animation: print-out 1.1s cubic-bezier(0.25, 0.8, 0.3, 1) both;
}
/* Torn, scalloped bottom edge */
.receipt::after {
    content: '';
    position: absolute;
    left: 0;
    right: 0;
    bottom: -9px;
    height: 10px;
    background: radial-gradient(
            circle at 50% 100%,
            transparent 5px,
            var(--paper) 5.5px
        )
        0 0 / 12px 10px repeat-x;
}
@keyframes print-out {
    from {
        clip-path: inset(0 -20px 100% -20px);
        transform: translateY(-36px);
    }
    to {
        clip-path: inset(0 -20px -20px -20px);
        transform: translateY(0);
    }
}

.receipt-top {
    text-align: center;
}
.store {
    font-size: 17px;
    font-weight: 800;
    letter-spacing: 4px;
}
.store-sub {
    font-size: 10px;
    letter-spacing: 1.5px;
    color: var(--soft);
    text-transform: uppercase;
    margin-top: 4px;
}
.order-no {
    position: relative;
    display: grid;
    justify-items: center;
    gap: 4px;
    width: 100%;
    margin: 18px 0 6px;
    padding: 10px;
    border: none;
    border-radius: 6px;
    background: transparent;
    font-family: var(--mono);
    color: var(--ink);
}
.order-no:hover {
    background: #f4eee2;
}
.order-no strong {
    font-size: 30px;
    letter-spacing: 1px;
}
.copy-hint {
    position: absolute;
    right: 10px;
    top: 10px;
    color: var(--soft);
    opacity: 0;
    transition: opacity 0.15s;
}
.order-no:hover .copy-hint,
.order-no:focus-visible .copy-hint {
    opacity: 1;
}
.queue {
    display: flex;
    align-items: baseline;
    justify-content: center;
    gap: 10px;
    margin: 0 auto 12px;
    width: fit-content;
    padding: 6px 16px;
    border: 2px solid var(--ink);
    border-radius: 4px;
}
.queue span {
    font-size: 10px;
    letter-spacing: 2px;
    text-transform: uppercase;
}
.queue strong {
    font-size: 22px;
}
.meta {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 8px 16px;
    margin-top: 10px;
}
.meta div {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    font-size: 12px;
}
.meta dt {
    color: var(--soft);
}
.meta dd {
    font-weight: 700;
    text-align: right;
    overflow-wrap: anywhere;
}

/* Status stamp */
.stamp {
    position: absolute;
    top: 70px;
    right: 14px;
    z-index: 3;
    padding: 5px 12px;
    border: 3px double currentColor;
    border-radius: 6px;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 15px;
    font-weight: 900;
    letter-spacing: 2px;
    text-transform: uppercase;
    transform: rotate(-14deg);
    opacity: 0.8;
    mix-blend-mode: multiply;
    pointer-events: none;
    animation: stamp 0.45s 0.95s cubic-bezier(0.3, 1.6, 0.5, 1) both;
}
.stamp-paid {
    color: var(--good);
}
.stamp-pending {
    color: #b7791f;
}
.stamp-refunded {
    color: #5b3d8a;
}
.stamp-voided,
.stamp-cancelled {
    color: var(--bad);
}
@keyframes stamp {
    from {
        opacity: 0;
        transform: rotate(-14deg) scale(2.4);
    }
    to {
        opacity: 0.8;
        transform: rotate(-14deg) scale(1);
    }
}

/* Item lines */
.lines-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 11px;
    color: var(--soft);
    text-transform: uppercase;
    letter-spacing: 1px;
    margin-bottom: 8px;
}
.mini-link {
    border: none;
    background: none;
    font-family: var(--mono);
    font-size: 10px;
    letter-spacing: 1px;
    text-transform: uppercase;
    color: var(--accent);
    padding: 4px 0;
}
.lines {
    list-style: none;
    margin: 0;
    padding: 0;
}
.line {
    border-radius: 6px;
    animation: line-in 0.35s calc(0.55s + var(--i) * 0.06s) both;
    transition: background 0.2s;
}
.line.open {
    background: #f4eee2;
}
@keyframes line-in {
    from {
        opacity: 0;
        transform: translateY(4px);
    }
}
.line-main {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto 14px;
    align-items: baseline;
    gap: 8px;
    width: 100%;
    padding: 8px 6px;
    border: none;
    background: none;
    font-family: var(--mono);
    font-size: 13px;
    color: var(--ink);
    text-align: left;
}
.line-qty {
    font-weight: 800;
    min-width: 26px;
}
.line-name {
    overflow-wrap: anywhere;
}
.line-flag {
    color: var(--accent);
}
.line-amt {
    font-weight: 700;
    font-variant-numeric: tabular-nums;
}
.line-caret {
    color: var(--soft);
    align-self: center;
    transition: transform 0.2s;
}
.line.open .line-caret {
    transform: rotate(180deg);
}
.line-mod {
    display: flex;
    justify-content: space-between;
    padding: 0 28px 4px 40px;
    font-size: 11px;
    color: var(--muted);
}
.line-detail {
    display: grid;
    grid-template-rows: 0fr;
    transition: grid-template-rows 0.25s ease;
}
.line.open .line-detail {
    grid-template-rows: 1fr;
}
.line-detail-inner {
    overflow: hidden;
    padding: 0 28px 0 40px;
    font-size: 11px;
    color: var(--muted);
}
.line.open .line-detail-inner {
    padding-bottom: 10px;
}
.line-detail-inner > div {
    display: flex;
    justify-content: space-between;
    padding: 2px 0;
}
.line-note {
    margin-top: 6px;
    font-style: italic;
    color: var(--ink);
}

/* Totals */
.sums div {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 3px 0;
}
.sums dt {
    color: var(--muted);
}
.sums dd {
    font-variant-numeric: tabular-nums;
}
.sums .disc dt,
.sums .disc dd {
    color: var(--bad);
}
.grand-total {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    margin-top: 10px;
    padding: 10px 0;
    border-top: 2px solid var(--ink);
    border-bottom: 2px solid var(--ink);
}
.grand-total span {
    font-size: 14px;
    font-weight: 800;
    letter-spacing: 3px;
    text-transform: uppercase;
}
.grand-total strong {
    font-size: 24px;
    font-variant-numeric: tabular-nums;
}
.tenders dt {
    color: var(--ink);
}
.tenders small {
    display: block;
    font-size: 10px;
    color: var(--soft);
}
.tender-status {
    text-transform: uppercase;
    color: var(--bad) !important;
}
.tenders .due dt,
.tenders .due dd {
    color: var(--bad);
    font-weight: 800;
}
.muted-row dt,
.muted-row dd {
    color: var(--soft) !important;
}
.receipt-notes {
    margin-top: 6px;
    line-height: 1.6;
    white-space: pre-line;
}
.barcode {
    display: flex;
    justify-content: center;
    height: 46px;
    margin: 6px 0 10px;
}
.barcode span {
    display: block;
    height: 100%;
    background: var(--ink);
}
.thanks {
    text-align: center;
    font-size: 12px;
    font-weight: 700;
}
.fine {
    text-align: center;
    font-size: 10px;
    color: var(--soft);
    margin-top: 4px;
}

/* ── Ticket stubs ── */
.stubs-col {
    min-width: 0;
}
.deck {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
    align-items: start;
}
.deck-dots {
    display: none;
}
.stub {
    --notch: 64px;
    position: relative;
    min-width: 0;
    padding: 16px 18px 18px;
    font-family: var(--mono);
    font-size: 12px;
    border-radius: 10px;
    /* Paper with a half-circle notch bitten out of each side at the tear line */
    background:
        radial-gradient(
                circle at 0 var(--notch),
                transparent 9px,
                var(--stub-bg, var(--paper)) 9.5px
            )
            left / 51% 100% no-repeat,
        radial-gradient(
                circle at 100% var(--notch),
                transparent 9px,
                var(--stub-bg, var(--paper)) 9.5px
            )
            right / 51% 100% no-repeat;
    filter: drop-shadow(0 6px 12px #24231e14) drop-shadow(0 1px 1px #24231e1a);
    transition: transform 0.2s;
}
.stub:hover {
    transform: translateY(-2px);
}
.stub-head {
    height: calc(var(--notch) - 16px);
    display: flex;
    flex-direction: column;
    justify-content: center;
}
.stub-head h3 {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 4px;
    font-family: Arial, Helvetica, sans-serif;
    font-size: 17px;
    font-weight: 850;
    letter-spacing: -0.3px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.stub-body {
    margin-top: 10px;
    padding-top: 14px;
    border-top: 1.5px dashed #cfc7b8;
}
.stub-dark {
    --stub-bg: #24231e;
    color: #f6f2e9;
}
.stub-dark .mono-label {
    color: #a7a294;
}
.stub-dark .stub-body {
    border-top-color: #57544a;
}
.stub-dark .stub-list dt {
    color: #a7a294;
}
.stub-dark .pos {
    color: #8fd18f;
}
.stub-dark .neg {
    color: #f29a8a;
}
.stub-share {
    --stub-bg: #ebe8d3;
}
.stub-copy {
    font-size: 12px;
    line-height: 1.6;
    color: var(--muted);
    margin-bottom: 12px;
    font-family: Arial, Helvetica, sans-serif;
}
.stub-list div {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 5px 0;
}
.stub-list .stack {
    flex-direction: column;
    gap: 2px;
}
.stub-list .stack dd {
    text-align: left;
}
.stub-list dt {
    color: var(--soft);
}
.stub-list dt small {
    display: block;
    font-size: 10px;
}
.stub-list dd {
    font-weight: 700;
    text-align: right;
    overflow-wrap: anywhere;
}
.stub-list a {
    color: inherit;
}
.big-figure {
    display: flex;
    align-items: baseline;
    flex-wrap: wrap;
    gap: 4px 10px;
    margin-bottom: 10px;
}
.big-figure span {
    font-size: 10px;
    letter-spacing: 1.5px;
    text-transform: uppercase;
    color: var(--soft);
    width: 100%;
}
.big-figure strong {
    font-family: Arial, Helvetica, sans-serif;
    font-size: 26px;
    letter-spacing: -0.8px;
}
.big-figure small {
    font-size: 11px;
    color: var(--soft);
}
.meter {
    height: 6px;
    border-radius: 99px;
    background: #ece5da;
    overflow: hidden;
    margin-bottom: 10px;
}
.meter span {
    display: block;
    height: 100%;
    background: var(--good);
    border-radius: inherit;
    animation: grow 0.9s 0.4s ease-out both;
    transform-origin: left;
}
@keyframes grow {
    from {
        transform: scaleX(0);
    }
}

/* Status colours */
.dot {
    width: 9px;
    height: 9px;
    border-radius: 50%;
    background: currentColor;
    flex-shrink: 0;
}
.pulse {
    animation: pulse 1.4s ease-in-out infinite;
}
@keyframes pulse {
    50% {
        opacity: 0.3;
    }
}
.txt-pending {
    color: #b7791f;
}
.txt-preparing {
    color: var(--accent-strong);
}
.txt-ready,
.txt-completed,
.pay-paid {
    color: var(--good);
}
.txt-cancelled,
.pay-voided {
    color: var(--bad);
}
.pay-pending {
    color: #b7791f;
}
.pay-refunded {
    color: #5b3d8a;
}
.pos {
    color: var(--good);
}
.neg {
    color: var(--bad);
}

/* Progress track */
.track {
    list-style: none;
    margin: 0 0 12px;
    padding: 0;
    display: grid;
    grid-template-columns: repeat(4, 1fr);
}
.track li {
    position: relative;
    display: grid;
    justify-items: center;
    gap: 6px;
    font-size: 9px;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    color: var(--soft);
    text-align: center;
}
.track li::before {
    content: '';
    position: absolute;
    top: 9px;
    left: -50%;
    right: 50%;
    height: 2px;
    background: #ded7cb;
}
.track li:first-child::before {
    display: none;
}
.track li.done::before,
.track li.now::before {
    background: var(--good);
}
.track-dot {
    position: relative;
    z-index: 1;
    display: grid;
    place-items: center;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    border: 2px solid #ded7cb;
    background: var(--paper);
    color: #fff;
}
.track li.done .track-dot {
    background: var(--good);
    border-color: var(--good);
}
.track li.now .track-dot {
    border-color: var(--good);
    box-shadow: 0 0 0 4px #37622922;
}
.track li.now {
    color: var(--ink);
    font-weight: 800;
}

/* ── Editor ── */
.edit-paper {
    border-radius: 10px;
    box-shadow:
        0 14px 22px #24231e1f,
        0 0 0 2px var(--accent-strong);
    font-family: Arial, Helvetica, sans-serif;
}
.paper-head {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    margin-bottom: 16px;
}
.paper-head h2 {
    font-size: 19px;
    font-weight: 850;
    margin-top: 4px;
}
.edit-fields {
    display: grid;
    gap: 12px;
    margin-bottom: 18px;
}
.field-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 130px;
    gap: 10px;
}
.field {
    display: grid;
    gap: 6px;
}
.field span {
    font-family: var(--mono);
    font-size: 10px;
    letter-spacing: 1px;
    text-transform: uppercase;
    color: var(--soft);
}
.field textarea,
.field input,
.field select,
.search-input {
    width: 100%;
    min-width: 0;
    border: 1px solid #d4cdbf;
    border-radius: 6px;
    padding: 10px 12px;
    font-size: 14px;
    background: #fff;
    color: var(--ink);
    font-family: inherit;
    resize: none;
}
.tender-edit {
    display: grid;
    gap: 10px;
    margin: 16px 0;
    padding: 12px;
    border: 1px solid var(--line);
    border-radius: 8px;
}
.tender-hint {
    font-size: 12px;
    line-height: 1.5;
    color: var(--ink);
}
.tender-payment {
    display: grid;
    gap: 8px;
    padding-top: 8px;
    border-top: 1px solid var(--line);
}
.tender-payment select,
.tender-save {
    min-height: 44px;
}
.tender-save {
    justify-content: center;
}
.edit-items {
    border: 1px solid var(--line);
    border-radius: 8px;
    overflow: hidden;
    margin-top: 8px;
}
.edit-item-row {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    border-top: 1px solid #ece5da;
    font-size: 13px;
}
.edit-item-row:first-child {
    border-top: none;
}
.edit-item-info {
    flex: 1;
    min-width: 0;
}
.edit-item-info strong {
    display: block;
    overflow-wrap: anywhere;
}
.edit-item-info small {
    color: var(--soft);
    font-size: 11px;
}
.qty-ctrl {
    display: flex;
    align-items: center;
    gap: 2px;
    flex-shrink: 0;
}
.qty-ctrl button {
    display: grid;
    place-items: center;
    width: 32px;
    height: 32px;
    border: 1px solid #d4cdbf;
    border-radius: 50%;
    background: var(--paper);
}
.qty-ctrl span {
    width: 28px;
    text-align: center;
    font-weight: 800;
}
.edit-item-total {
    width: 76px;
    text-align: right;
    font-weight: 800;
    flex-shrink: 0;
}
.remove-btn {
    color: var(--bad);
    background: none;
    border: none;
    padding: 4px;
    flex-shrink: 0;
}
.edit-empty {
    padding: 16px;
    text-align: center;
    color: var(--soft);
}
.search-wrap {
    position: relative;
    margin-top: 8px;
}
.search-input {
    padding-left: 34px;
}
.search-icon {
    position: absolute;
    left: 11px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--soft);
    pointer-events: none;
}
.search-dropdown {
    position: absolute;
    z-index: 20;
    width: 100%;
    margin-top: 4px;
    border: 1px solid #d4cdbf;
    border-radius: 8px;
    background: var(--paper);
    box-shadow: 0 8px 24px -4px #24231e26;
    max-height: 240px;
    overflow-y: auto;
}
.search-row {
    width: 100%;
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 11px 14px;
    font-size: 13px;
    text-align: left;
    border: none;
    border-top: 1px solid #ece5da;
    background: none;
    color: var(--ink);
}
.search-row:first-child {
    border-top: none;
}
.search-row:hover {
    background: #efeadf;
}
.edit-paper .grand-total {
    font-family: var(--mono);
}
.edit-actions {
    display: flex;
    gap: 10px;
    margin-top: 18px;
}

/* ── Phone action bar ── */
.action-bar {
    display: none;
}

/* ── Modal ── */
.modal-backdrop {
    position: fixed;
    inset: 0;
    z-index: 60;
    display: flex;
    align-items: flex-end;
    justify-content: center;
    background: #24231e8c;
    padding: 16px;
    font-family: Arial, Helvetica, sans-serif;
    color: var(--ink);
}
@media (min-width: 560px) {
    .modal-backdrop {
        align-items: center;
    }
}
.modal-panel {
    width: min(500px, 100%);
    border-radius: 14px;
    background: var(--paper);
    padding: 22px;
    box-shadow: 0 30px 60px -20px #24231ecc;
}
.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 12px;
}
.modal-header h2 {
    font-size: 18px;
    font-weight: 850;
    margin-top: 4px;
}
.url-box {
    border: 1px dashed #cfc7b8;
    border-radius: 8px;
    background: var(--bg);
    padding: 11px 13px;
    font-size: 12px;
    font-family: var(--mono);
    word-break: break-all;
    margin-bottom: 14px;
    user-select: all;
}
.modal-actions {
    display: flex;
    gap: 9px;
}

.order-page :focus-visible,
.modal-backdrop :focus-visible {
    outline: 2px solid var(--accent);
    outline-offset: 3px;
}
.order-page button,
.modal-backdrop button {
    cursor: pointer;
}
.fade-enter-active,
.fade-leave-active {
    transition: opacity 0.18s ease;
}
.fade-enter-from,
.fade-leave-to {
    opacity: 0;
}

/* ── Tablet ── */
@media (max-width: 960px) {
    .layout {
        grid-template-columns: minmax(0, 1fr);
        justify-items: center;
    }
    .receipt-col,
    .stubs-col {
        width: min(100%, 520px);
    }
    .deck {
        grid-template-columns: minmax(0, 1fr);
    }
}

/* ── Phone ── */
@media (max-width: 640px) {
    .order-page {
        padding: 18px 16px 24px;
    }
    .order-heading {
        margin-bottom: 20px;
    }
    .heading-actions {
        display: none;
    }
    .layout {
        gap: 24px;
    }
    .paper {
        padding: 22px 18px 26px;
    }
    .receipt {
        padding-top: 26px;
    }
    .order-no strong {
        font-size: 26px;
    }
    .meta {
        grid-template-columns: minmax(0, 1fr);
        gap: 4px;
    }
    .stamp {
        top: 64px;
        right: 8px;
        font-size: 13px;
    }

    /* Swipeable deck of stubs */
    .deck {
        display: flex;
        gap: 12px;
        overflow-x: auto;
        scroll-snap-type: x mandatory;
        margin: 0 -16px;
        padding: 6px 16px 14px;
        scrollbar-width: none;
    }
    .deck::-webkit-scrollbar {
        display: none;
    }
    .stub {
        flex: 0 0 86%;
        scroll-snap-align: center;
    }
    .stub:hover {
        transform: none;
    }
    .deck-dots {
        display: flex;
        justify-content: center;
        gap: 6px;
    }
    .deck-dots button {
        width: 7px;
        height: 7px;
        padding: 0;
        border: none;
        border-radius: 99px;
        background: #cfc7b8;
        transition:
            width 0.2s,
            background 0.2s;
    }
    .deck-dots button.on {
        width: 22px;
        background: var(--accent);
    }

    .field-row {
        grid-template-columns: minmax(0, 1fr);
    }
    .edit-item-row {
        flex-wrap: wrap;
    }
    .edit-item-info {
        flex-basis: 100%;
    }
    .edit-item-total {
        margin-left: auto;
    }

    /* Thumb-reach actions */
    .action-bar {
        position: sticky;
        bottom: 12px;
        z-index: 30;
        display: flex;
        gap: 6px;
        margin-top: 24px;
        padding: 6px;
        border-radius: 999px;
        background: #24231ef2;
        box-shadow: 0 12px 28px -8px #24231eaa;
        backdrop-filter: blur(6px);
    }
    .action-bar button {
        flex: 1;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        min-height: 46px;
        border: none;
        border-radius: 999px;
        background: transparent;
        color: #f6f2e9;
        font-size: 13px;
        font-weight: 800;
    }
    .action-bar button:active {
        background: #ffffff1a;
    }
    .action-bar .bar-primary {
        background: var(--accent-strong);
    }
    .action-bar button:disabled {
        opacity: 0.6;
    }
}

@media (prefers-reduced-motion: reduce) {
    .receipt,
    .stamp,
    .line,
    .meter span,
    .pulse {
        animation: none;
    }
    .line-detail,
    .line-caret,
    .stub {
        transition: none;
    }
}
</style>
