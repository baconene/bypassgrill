<script setup lang="ts">
import { CalendarDays, Check, Clock, Minus, Plus, Send, Users, UtensilsCrossed } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import api from '@/utils/api';
import { displayName, peso } from './types';
import type { HomeProduct, OrderType } from './types';

type BagItem = HomeProduct & { quantity: number };

const props = defineProps<{ bag: BagItem[]; total: number; count: number; heroImage: string | null }>();
const emit = defineEmits<{ sent: []; editTable: [] }>();

// Saved as a pending reservation with the planned order. No order is placed and
// nothing is charged: our team confirms, and payment is collected then.
const orderTypes: { value: OrderType; label: string; hint: string }[] = [
    { value: 'dine_in', label: 'Dine in', hint: 'We save your table' },
    { value: 'takeout', label: 'Takeout', hint: 'Ready when you arrive' },
    { value: 'delivery', label: 'Delivery', hint: 'We bring it to you' },
];

const pad = (n: number) => String(n).padStart(2, '0');
const dateKey = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

const days = computed(() =>
    Array.from({ length: 7 }, (_, i) => {
        const d = new Date();
        d.setDate(d.getDate() + i);

        return {
            key: dateKey(d),
            dow: i === 0 ? 'Today' : i === 1 ? 'Tmrw' : d.toLocaleDateString('en-PH', { weekday: 'short' }),
            day: d.getDate(),
            month: d.toLocaleDateString('en-PH', { month: 'short' }),
        };
    }),
);
const times = ['11:00', '12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00', '20:00', '21:00'];
const timeLabel = (t: string) => {
    const [h, m] = t.split(':').map(Number);

    return `${((h + 11) % 12) + 1}:${pad(m)} ${h < 12 ? 'AM' : 'PM'}`;
};
const isPast = (date: string, time: string) => new Date(`${date}T${time}`) <= new Date();

const blank = () => ({
    contact_name: '',
    phone: '',
    social_media: '',
    date: dateKey(new Date()),
    time: '18:00',
    party_size: 2,
    order_type: '' as OrderType | '',
    customer_address: '',
    notes: '',
    website: '',
});
const form = ref(blank());
// Default to the first time slot that is still ahead of us today
const firstOpen = times.find((t) => !isPast(form.value.date, t));

if (firstOpen && isPast(form.value.date, form.value.time)) {
    form.value.time = firstOpen;
} else if (!firstOpen) {
    form.value.date = days.value[1].key;
}

const errors = ref<Record<string, string>>({});
const sending = ref(false);
const sent = ref<{ reference: number; when: string; total: number; type: string; party: number; name: string } | null>(null);

const whenLabel = computed(() => {
    if (!form.value.date || !form.value.time) {
        return 'Pick a date';
    }

    return new Date(`${form.value.date}T${form.value.time}`).toLocaleString('en-PH', {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
});
const typeLabel = computed(() => orderTypes.find((t) => t.value === form.value.order_type)?.label ?? 'Choose below');

function bump(delta: number) {
    form.value.party_size = Math.min(40, Math.max(1, form.value.party_size + delta));
}

async function submit() {
    const r = form.value;
    const found: Record<string, string> = {};

    if (!r.contact_name.trim()) {
        found.contact_name = 'Add your name.';
    }

    if (r.phone.replace(/\D/g, '').length < 7) {
        found.phone = 'Add a mobile number we can call or text.';
    }

    if (!r.date || !r.time) {
        found.reserved_at = 'Choose a date and time.';
    } else if (isPast(r.date, r.time)) {
        found.reserved_at = 'Choose a date and time in the future.';
    }

    if (!r.order_type) {
        found.order_type = 'Choose dine in, takeout or delivery.';
    }

    if (r.order_type === 'delivery' && !r.customer_address.trim()) {
        found.customer_address = 'Add the delivery address.';
    }

    errors.value = found;

    if (Object.keys(found).length) {
        // Focus the first problem in the order the fields appear on screen
        const order = ['reserved_at', 'order_type', 'contact_name', 'phone', 'customer_address'];
        const first = order.find((key) => key in found);
        document.getElementById(`bt-${first}`)?.focus();

        return;
    }

    sending.value = true;

    try {
        const { data } = await api.post('/api/v1/reservation-requests', {
            contact_name: r.contact_name,
            phone: r.phone,
            social_media: r.social_media || null,
            reserved_at: `${r.date} ${r.time}:00`,
            party_size: r.party_size,
            order_type: r.order_type,
            customer_address: r.order_type === 'delivery' ? r.customer_address : null,
            notes: r.notes || null,
            website: r.website,
            items: props.bag.map((p) => ({ product_id: p.id, quantity: p.quantity })),
        });
        sent.value = {
            reference: data.reference,
            when: new Date(`${r.date}T${r.time}`).toLocaleString('en-PH', {
                weekday: 'long',
                month: 'long',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
            }),
            total: data.planned_total,
            type: typeLabel.value,
            party: r.party_size,
            name: r.contact_name,
        };
        form.value = blank();
        emit('sent');
    } catch (error: any) {
        const fields = error?.response?.data?.errors as Record<string, string[]> | undefined;
        errors.value = fields
            ? Object.fromEntries(Object.entries(fields).map(([field, messages]) => [field.startsWith('items') ? 'items' : field, messages[0]]))
            : {
                  form:
                      error?.response?.status === 429
                          ? 'Too many requests. Please try again later or message us on Facebook.'
                          : 'Could not send your request. Please try again or message us on Facebook.',
              };
    } finally {
        sending.value = false;
    }
}

function again() {
    sent.value = null;
    errors.value = {};
}
</script>

<template>
    <section class="book" data-anim="book" aria-labelledby="book-title">
        <div class="bk-glow" aria-hidden="true"></div>
        <div class="bk-wrap">
            <div class="bk-form-col">
                <p class="eyebrow">07 / Reservations</p>
                <h2 id="book-title" class="display bk-title" data-anim="title">BOOK A <span class="hot">TABLE</span></h2>
                <p class="bk-sub">
                    Save a seat, or line up takeout and delivery ahead of time. This is a request: our team confirms by text or call, and you pay when
                    it's confirmed.
                </p>

                <form v-if="!sent" class="bk-form" novalidate @submit.prevent="submit">
                    <fieldset class="bk-field" data-anim="book-field">
                        <legend><CalendarDays :size="15" aria-hidden="true" />Day</legend>
                        <div class="bk-chips bk-days" role="radiogroup" aria-label="Day">
                            <label v-for="d in days" :key="d.key" class="bk-chip bk-day" :class="{ 'is-on': form.date === d.key }">
                                <input v-model="form.date" type="radio" name="bk-date" :value="d.key" class="sr-only" />
                                <span class="bk-dow">{{ d.dow }}</span>
                                <b>{{ d.day }}</b>
                                <span class="bk-mon">{{ d.month }}</span>
                            </label>
                            <label class="bk-chip bk-day bk-other" :class="{ 'is-on': !days.some((d) => d.key === form.date) }">
                                <span class="bk-dow">Other</span>
                                <input v-model="form.date" type="date" :min="days[0].key" aria-label="Other date" />
                            </label>
                        </div>
                    </fieldset>

                    <fieldset id="bt-reserved_at" class="bk-field" data-anim="book-field" tabindex="-1">
                        <legend><Clock :size="15" aria-hidden="true" />Time</legend>
                        <div class="bk-chips" role="radiogroup" aria-label="Time">
                            <label
                                v-for="t in times"
                                :key="t"
                                class="bk-chip"
                                :class="{ 'is-on': form.time === t, 'is-past': isPast(form.date, t) }"
                            >
                                <input v-model="form.time" type="radio" name="bk-time" :value="t" class="sr-only" :disabled="isPast(form.date, t)" />
                                {{ timeLabel(t) }}
                            </label>
                        </div>
                        <p v-if="errors.reserved_at" class="bk-err" role="alert">{{ errors.reserved_at }}</p>
                    </fieldset>

                    <div class="bk-row" data-anim="book-field">
                        <div class="bk-field">
                            <span class="bk-label" id="bk-party-label"><Users :size="15" aria-hidden="true" />Guests</span>
                            <div class="bk-stepper" role="group" aria-labelledby="bk-party-label">
                                <button type="button" aria-label="One fewer guest" :disabled="form.party_size <= 1" @click="bump(-1)"><Minus :size="16" /></button>
                                <output aria-live="polite">{{ form.party_size }}</output>
                                <button type="button" aria-label="One more guest" :disabled="form.party_size >= 40" @click="bump(1)"><Plus :size="16" /></button>
                            </div>
                        </div>
                    </div>

                    <fieldset id="bt-order_type" class="bk-field" data-anim="book-field" tabindex="-1">
                        <legend><UtensilsCrossed :size="15" aria-hidden="true" />How are you eating?</legend>
                        <div class="bk-types">
                            <label v-for="t in orderTypes" :key="t.value" class="bk-type" :class="{ 'is-on': form.order_type === t.value }">
                                <input v-model="form.order_type" type="radio" name="bk-type" :value="t.value" class="sr-only" />
                                <b>{{ t.label }}</b>
                                <span>{{ t.hint }}</span>
                            </label>
                        </div>
                        <p v-if="errors.order_type" class="bk-err" role="alert">{{ errors.order_type }}</p>
                    </fieldset>

                    <div class="bk-grid" data-anim="book-field">
                        <label class="bk-input">
                            <span>Name</span>
                            <input id="bt-contact_name" v-model="form.contact_name" type="text" autocomplete="name" :aria-invalid="!!errors.contact_name" />
                            <em v-if="errors.contact_name" class="bk-err" role="alert">{{ errors.contact_name }}</em>
                        </label>
                        <label class="bk-input">
                            <span>Mobile number</span>
                            <input id="bt-phone" v-model="form.phone" type="tel" inputmode="tel" autocomplete="tel" placeholder="09xx xxx xxxx" :aria-invalid="!!errors.phone" />
                            <em v-if="errors.phone" class="bk-err" role="alert">{{ errors.phone }}</em>
                        </label>
                        <label class="bk-input">
                            <span>Facebook or Messenger <i>(optional)</i></span>
                            <input v-model="form.social_media" type="text" />
                            <em v-if="errors.social_media" class="bk-err" role="alert">{{ errors.social_media }}</em>
                        </label>
                        <label v-if="form.order_type === 'delivery'" class="bk-input">
                            <span>Delivery address</span>
                            <input id="bt-customer_address" v-model="form.customer_address" type="text" autocomplete="street-address" :aria-invalid="!!errors.customer_address" />
                            <em v-if="errors.customer_address" class="bk-err" role="alert">{{ errors.customer_address }}</em>
                        </label>
                        <label class="bk-input bk-wide">
                            <span>Notes <i>(optional)</i></span>
                            <textarea v-model="form.notes" rows="2" placeholder="Birthday? High chair? Extra spicy?"></textarea>
                        </label>
                        <!-- Honeypot for bots: humans never see or fill this -->
                        <label class="bk-hp" aria-hidden="true">Website <input v-model="form.website" type="text" tabindex="-1" autocomplete="off" /></label>
                    </div>

                    <p v-if="errors.items" class="bk-err" role="alert">{{ errors.items }}</p>
                    <p v-if="errors.form" class="bk-err bk-err-form" role="alert">{{ errors.form }}</p>

                    <div class="bk-actions">
                        <button type="submit" class="btn btn-gold" :disabled="sending" data-anim="book-submit">
                            <Send :size="17" aria-hidden="true" />{{ sending ? 'Sending…' : 'Send my request' }}
                        </button>
                        <p class="bk-note">No payment now. We'll confirm first.</p>
                    </div>
                </form>

                <div v-else class="bk-done" role="status">
                    <span class="bk-done-icon"><Check :size="26" aria-hidden="true" /></span>
                    <p class="display bk-done-title">REQUEST SENT!</p>
                    <p>
                        Thanks, {{ sent.name }}. We'll text or call to confirm <b>{{ sent.type.toLowerCase() }}</b> for <b>{{ sent.when }}</b>. Keep your
                        reference number handy.
                    </p>
                    <button type="button" class="btn btn-ghost-light" @click="again">Make another request</button>
                </div>
            </div>

            <!-- The ticket -->
            <aside class="bk-ticket-col" aria-label="Your booking ticket">
                <div class="bk-ticket" :class="{ 'is-sent': sent }" data-anim="ticket">
                    <div class="bk-ticket-photo">
                        <img v-if="heroImage" :src="heroImage" alt="" />
                        <span class="bk-ticket-brand display">BYPASS<span class="hot">GRILL</span></span>
                        <span class="bk-stamp" data-anim="ticket-stamp">{{ sent ? 'Requested' : 'Admit' }}</span>
                    </div>
                    <div class="bk-ticket-body">
                        <p class="eyebrow">{{ sent ? `Reference #${sent.reference}` : 'Reservation ticket' }}</p>
                        <dl>
                            <div>
                                <dt>When</dt>
                                <dd>{{ sent ? sent.when : whenLabel }}</dd>
                            </div>
                            <div>
                                <dt>Guests</dt>
                                <dd>{{ sent ? sent.party : form.party_size }}</dd>
                            </div>
                            <div>
                                <dt>Type</dt>
                                <dd>{{ sent ? sent.type : typeLabel }}</dd>
                            </div>
                        </dl>
                        <div class="bk-perf" aria-hidden="true"></div>
                        <template v-if="sent">
                            <p class="bk-ticket-total"><span>Planned total</span><b>{{ peso(sent.total) }}</b></p>
                        </template>
                        <template v-else-if="bag.length">
                            <ul class="bk-items">
                                <li v-for="p in bag.slice(0, 5)" :key="p.id">
                                    <span>{{ p.quantity }}× {{ displayName(p.name) }}</span><b>{{ peso(p.price * p.quantity) }}</b>
                                </li>
                                <li v-if="bag.length > 5" class="bk-more">+ {{ bag.length - 5 }} more</li>
                            </ul>
                            <p class="bk-ticket-total"><span>{{ count }} {{ count === 1 ? 'item' : 'items' }}</span><b>{{ peso(total) }}</b></p>
                            <button type="button" class="bk-link" @click="emit('editTable')">Edit my table</button>
                        </template>
                        <template v-else>
                            <p class="bk-empty">No food pre-ordered yet. Add dishes now so they're on the grill when you arrive, or just book the seat.</p>
                            <button type="button" class="bk-link" @click="emit('editTable')">Set my table first</button>
                        </template>
                        <div class="bk-barcode" aria-hidden="true"></div>
                    </div>
                </div>
            </aside>
        </div>
    </section>
</template>

<style scoped>
.book {
    position: relative;
    padding: clamp(72px, 10vw, 128px) 20px;
    background: var(--charcoal);
    color: var(--cream);
    overflow: hidden;
}
.bk-glow {
    position: absolute;
    inset: auto -20% -40% 30%;
    height: 80%;
    background: radial-gradient(closest-side, #ef5b2a40, transparent);
    pointer-events: none;
}
.bk-wrap {
    position: relative;
    display: grid;
    gap: 48px;
    max-width: 1200px;
    margin: 0 auto;
}
@media (min-width: 1000px) {
    .bk-wrap {
        grid-template-columns: minmax(0, 1.25fr) minmax(0, 0.9fr);
        align-items: start;
        gap: 64px;
    }
    .bk-ticket-col {
        position: sticky;
        top: 100px;
    }
}
.eyebrow {
    color: var(--amber);
}
.bk-title {
    margin: 10px 0 14px;
    font-size: clamp(52px, 9vw, 120px);
    line-height: 0.9;
}
.bk-sub {
    max-width: 52ch;
    margin: 0 0 32px;
    color: #f6f2e9b3;
    line-height: 1.6;
}
.bk-form {
    display: grid;
    gap: 22px;
}
.bk-field {
    margin: 0;
    padding: 0;
    border: 0;
    min-width: 0;
    outline: none;
}
.bk-field legend,
.bk-label {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 10px;
    padding: 0;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    color: #f6f2e9cc;
}
.bk-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.bk-days {
    flex-wrap: nowrap;
    overflow-x: auto;
    padding: 2px 2px 6px;
    scrollbar-width: none;
}
.bk-days::-webkit-scrollbar {
    display: none;
}
.bk-chip {
    position: relative;
    display: inline-grid;
    place-items: center;
    min-height: 44px;
    padding: 0 16px;
    border: 1.5px solid #f6f2e933;
    border-radius: 999px;
    background: #f6f2e90a;
    font-size: 14px;
    font-weight: 700;
    cursor: pointer;
    transition:
        background 0.2s,
        border-color 0.2s,
        color 0.2s,
        transform 0.2s;
}
.bk-chip:hover {
    border-color: var(--amber);
}
.bk-chip:focus-within {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}
.bk-chip.is-on {
    border-color: var(--gold);
    background: var(--gold);
    color: var(--night);
}
.bk-chip.is-past {
    opacity: 0.3;
    cursor: not-allowed;
    text-decoration: line-through;
}
.bk-day {
    flex: none;
    gap: 0;
    width: 68px;
    min-height: 86px;
    padding: 8px 0;
    border-radius: 18px;
    line-height: 1.1;
}
.bk-day b {
    font-family: var(--display);
    font-size: 28px;
    font-weight: 900;
}
.bk-dow,
.bk-mon {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    opacity: 0.75;
}
.bk-other {
    width: 150px;
}
.bk-other input {
    width: 130px;
    margin-top: 6px;
    border: 0;
    background: transparent;
    color: inherit;
    font: inherit;
    font-size: 13px;
    color-scheme: dark;
}
.bk-other.is-on input {
    color-scheme: light;
}
.bk-stepper {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px;
    border: 1.5px solid #f6f2e933;
    border-radius: 999px;
}
.bk-stepper button {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: 50%;
    background: #f6f2e914;
    color: var(--cream);
    cursor: pointer;
}
.bk-stepper button:hover:not(:disabled) {
    background: var(--orange);
}
.bk-stepper button:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}
.bk-stepper output {
    min-width: 44px;
    text-align: center;
    font-family: var(--display);
    font-size: 26px;
    font-weight: 900;
}
.bk-types {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
}
.bk-type {
    display: grid;
    gap: 4px;
    padding: 14px;
    border: 1.5px solid #f6f2e933;
    border-radius: 16px;
    background: #f6f2e90a;
    cursor: pointer;
    transition:
        border-color 0.2s,
        background 0.2s;
}
.bk-type:hover {
    border-color: var(--amber);
}
.bk-type:focus-within {
    outline: 3px solid var(--gold);
    outline-offset: 2px;
}
.bk-type b {
    font-size: 15px;
}
.bk-type span {
    font-size: 12px;
    color: #f6f2e999;
}
.bk-type.is-on {
    border-color: var(--orange);
    background: linear-gradient(140deg, #ef5b2a33, #ad3b1922);
}
.bk-type.is-on b {
    color: var(--ember);
}
@media (max-width: 520px) {
    .bk-types {
        grid-template-columns: 1fr;
    }
    .bk-type {
        grid-template-columns: auto 1fr;
        align-items: baseline;
        gap: 10px;
    }
}
.bk-grid {
    display: grid;
    gap: 14px;
}
@media (min-width: 620px) {
    .bk-grid {
        grid-template-columns: 1fr 1fr;
    }
    .bk-wide {
        grid-column: 1 / -1;
    }
}
.bk-input {
    display: grid;
    gap: 6px;
    min-width: 0;
}
.bk-input > span {
    font-size: 12px;
    font-weight: 700;
    color: #f6f2e9cc;
}
.bk-input i {
    font-style: normal;
    font-weight: 500;
    color: #f6f2e980;
}
.bk-input input,
.bk-input textarea {
    width: 100%;
    min-height: 48px;
    padding: 12px 14px;
    border: 1.5px solid #f6f2e933;
    border-radius: 14px;
    background: #0d0c0a99;
    color: var(--cream);
    font: inherit;
    font-size: 16px;
    resize: vertical;
}
.bk-input input::placeholder,
.bk-input textarea::placeholder {
    color: #f6f2e959;
}
.bk-input input:focus,
.bk-input textarea:focus {
    outline: none;
    border-color: var(--gold);
}
.bk-input input[aria-invalid='true'] {
    border-color: var(--ember);
}
.bk-err {
    margin: 8px 0 0;
    font-size: 13px;
    font-style: normal;
    font-weight: 600;
    color: var(--ember);
}
.bk-err-form {
    padding: 12px 14px;
    border-radius: 12px;
    background: #ef5b2a1f;
}
.bk-hp {
    position: absolute;
    left: -9999px;
    width: 1px;
    height: 1px;
    overflow: hidden;
}
.bk-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
}
.bk-note {
    margin: 0;
    font-size: 13px;
    color: #f6f2e999;
}
.bk-done {
    display: grid;
    justify-items: start;
    gap: 14px;
    max-width: 52ch;
    line-height: 1.6;
    color: #f6f2e9cc;
}
.bk-done-icon {
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    border-radius: 50%;
    background: var(--gold);
    color: var(--night);
}
.bk-done-title {
    margin: 0;
    font-size: 48px;
    color: var(--cream);
}

/* Ticket */
.bk-ticket {
    max-width: 420px;
    margin: 0 auto;
    border-radius: 22px;
    background: var(--card);
    color: var(--ink);
    overflow: hidden;
    transform: rotate(2deg);
    box-shadow:
        0 40px 60px -30px #000000cc,
        0 0 0 1px #ffffff14;
    transition: transform 0.5s ease;
}
.bk-ticket:hover,
.bk-ticket.is-sent {
    transform: rotate(0deg);
}
.bk-ticket-photo {
    position: relative;
    height: 170px;
    background:
        radial-gradient(70% 70% at 30% 30%, #ffb35c, transparent 70%),
        linear-gradient(140deg, var(--orange), var(--rust) 70%);
}
.bk-ticket-photo img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.bk-ticket-photo::after {
    content: '';
    position: absolute;
    inset: 0;
    background: linear-gradient(180deg, transparent 30%, #0d0c0acc);
}
.bk-ticket-brand {
    position: absolute;
    left: 20px;
    bottom: 14px;
    z-index: 1;
    font-size: 30px;
    color: var(--cream);
    letter-spacing: 0.02em;
}
.bk-stamp {
    position: absolute;
    top: 16px;
    right: 16px;
    z-index: 1;
    padding: 6px 12px;
    border: 2px solid var(--gold);
    border-radius: 8px;
    color: var(--gold);
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.18em;
    text-transform: uppercase;
    transform: rotate(-8deg);
    background: #0d0c0a66;
}
.bk-ticket-body {
    position: relative;
    padding: 22px 24px 24px;
}
.bk-ticket-body .eyebrow {
    color: var(--rust);
}
.bk-ticket dl {
    display: grid;
    gap: 10px;
    margin: 14px 0 0;
}
.bk-ticket dl div {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    font-size: 14px;
}
.bk-ticket dt {
    color: #24231e99;
    font-weight: 600;
}
.bk-ticket dd {
    margin: 0;
    font-weight: 800;
    text-align: right;
}
.bk-perf {
    position: relative;
    margin: 20px -24px;
    border-top: 2px dashed var(--line);
}
.bk-perf::before,
.bk-perf::after {
    content: '';
    position: absolute;
    top: -13px;
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: var(--charcoal);
}
.bk-perf::before {
    left: -12px;
}
.bk-perf::after {
    right: -12px;
}
.bk-items {
    display: grid;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: 13.5px;
}
.bk-items li {
    display: flex;
    justify-content: space-between;
    gap: 10px;
}
.bk-items span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.bk-more {
    color: #24231e80;
}
.bk-ticket-total {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    margin: 14px 0 0;
    font-size: 13px;
    font-weight: 700;
    color: #24231e99;
}
.bk-ticket-total b {
    font-family: var(--display);
    font-size: 30px;
    font-weight: 900;
    color: var(--grill);
}
.bk-empty {
    margin: 0;
    font-size: 13.5px;
    line-height: 1.55;
    color: #24231eb3;
}
.bk-link {
    min-height: 44px;
    margin-top: 4px;
    padding: 0;
    border: 0;
    background: none;
    color: var(--grill);
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    text-decoration: underline;
    text-underline-offset: 3px;
    cursor: pointer;
}
.bk-barcode {
    height: 44px;
    margin-top: 18px;
    background: repeating-linear-gradient(90deg, var(--ink) 0 2px, transparent 2px 4px, var(--ink) 4px 7px, transparent 7px 9px, var(--ink) 9px 10px, transparent 10px 13px);
    opacity: 0.85;
}
</style>
