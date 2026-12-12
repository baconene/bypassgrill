<script setup lang="ts">
import { ChevronUp, Minus, Plus, ReceiptText } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeCategory, HomeProduct } from './types';
import { gsap, motionOk } from './useHomeMotion';

const props = defineProps<{
    categories: HomeCategory[];
    quantities: Record<number, number>;
    bag: (HomeProduct & { quantity: number })[];
    total: number;
    count: number;
}>();
const emit = defineEmits<{ inc: [id: number]; dec: [id: number]; openBag: []; book: [] }>();

const current = ref<string | null>(null);
const activeCategory = computed(() => props.categories.find((c) => c.name === current.value) ?? props.categories[0] ?? null);
const showAll = ref(false);
const LIMIT = 6;
const items = computed(() => {
    const list = activeCategory.value?.products ?? [];

    return showAll.value ? list : list.slice(0, LIMIT);
});
function pick(name: string) {
    current.value = name;
    showAll.value = false;
}

// Dishes on the table: one plate per item, first in the middle, the rest around it
const MAX_PLATES = 7;
const plates = computed(() => props.bag.flatMap((p) => Array.from({ length: Math.min(p.quantity, 3) }, (_, n) => ({ ...p, key: `${p.id}-${n}` }))));
const shown = computed(() => plates.value.slice(0, MAX_PLATES));
const hidden = computed(() => Math.max(0, props.count - shown.value.length));
// Receipt total: a little pulse each time it changes
const totalEl = ref<HTMLElement | null>(null);
watch(
    () => props.total,
    (now, before) => {
        if (!totalEl.value || now === before || !motionOk()) {
            return;
        }

        gsap.fromTo(
            totalEl.value,
            { scale: now > before ? 1.22 : 0.86 },
            { scale: 1, duration: 0.6, ease: 'elastic.out(1, 0.45)', overwrite: true, transformOrigin: '100% 70%' },
        );
    },
);
onBeforeUnmount(() => totalEl.value && gsap.killTweensOf(totalEl.value));

const plateStyle = (index: number, size: number) => {
    if (size === 1) {
        return { left: '50%', top: '50%', width: '46%' };
    }

    const around = size <= 3 ? size : size - 1;
    const centre = size > 3 && index === 0;

    if (centre) {
        return { left: '50%', top: '50%', width: '34%' };
    }

    const i = size > 3 ? index - 1 : index;
    const angle = (i / around) * Math.PI * 2 - Math.PI / 2 + (size <= 3 ? Math.PI / 6 : 0);
    const r = size <= 3 ? 22 : 31;

    return {
        left: `${50 + Math.cos(angle) * r}%`,
        top: `${50 + Math.sin(angle) * r}%`,
        width: size <= 3 ? '36%' : '27%',
    };
};

const categoryThumb = (c: HomeCategory) => c.products.find((p) => p.visual) ?? c.products[0];
</script>

<template>
    <section class="tb" aria-labelledby="tb-title" data-anim="table">
        <div class="tb-wrap">
            <div class="tb-table-col">
                <div class="tb-table" data-anim="table-top" :class="{ 'is-empty': !shown.length }">
                    <div class="tb-cloth" aria-hidden="true"></div>
                    <TransitionGroup name="plate" tag="div" class="tb-plates">
                        <div v-for="(plate, i) in shown" :key="plate.key" class="tb-plate" :style="plateStyle(i, shown.length)" data-anim="table-plate">
                            <DishPlate :name="displayName(plate.name)" :src="plate.visual" :cutout="plate.cutout" />
                        </div>
                    </TransitionGroup>
                    <p v-if="!shown.length" class="tb-empty">
                        <span class="display">Your table<br />is waiting.</span>
                        <span>Tap <b>+</b> on any dish to set it down.</span>
                    </p>
                    <span v-if="hidden" class="tb-more">+{{ hidden }} more</span>
                </div>
            </div>

            <div class="tb-menu-col">
                <p class="eyebrow tb-eyebrow">BYPASS GRILL / BUILD IT</p>
                <h2 id="tb-title" class="display tb-title" data-anim="title">SET YOUR<br />OWN <span class="hot">TABLE</span></h2>
                <div class="tb-pills" role="tablist" aria-label="Menu categories">
                    <button
                        v-for="c in categories"
                        :key="c.name"
                        type="button"
                        role="tab"
                        class="tb-pill"
                        :class="{ 'is-active': activeCategory?.name === c.name }"
                        :aria-selected="activeCategory?.name === c.name"
                        @click="pick(c.name)"
                    >
                        {{ c.name }}
                    </button>
                </div>

                <ul class="tb-list" role="tabpanel" :aria-label="activeCategory?.name ?? 'Menu'">
                    <li v-for="p in items" :key="p.id" class="tb-row" :class="{ 'is-out': p.soldOut, 'is-on': quantities[p.id] }" data-anim="table-row">
                        <span class="tb-thumb"><DishPlate :name="displayName(p.name)" :src="p.visual" :cutout="p.cutout" :rim="false" /></span>
                        <span class="tb-row-text">
                            <b class="tb-row-name">{{ displayName(p.name) }}</b>
                            <span v-if="p.soldOut" class="tb-badge is-out">Sold out</span>
                            <span v-else-if="p.lowStock" class="tb-badge">Few left</span>
                            <span v-if="p.description" class="tb-row-desc">{{ p.description }}</span>
                        </span>
                        <span class="tb-row-price">{{ peso(p.price) }}</span>
                        <span class="tb-qty">
                            <button
                                v-if="quantities[p.id]"
                                type="button"
                                class="tb-qty-btn"
                                :aria-label="`Remove one ${displayName(p.name)}`"
                                @click="emit('dec', p.id)"
                            >
                                <Minus :size="15" />
                            </button>
                            <b v-if="quantities[p.id]" class="tb-qty-n">{{ quantities[p.id] }}</b>
                            <button
                                type="button"
                                class="tb-qty-btn is-add"
                                :disabled="p.soldOut"
                                :aria-label="`Add ${displayName(p.name)}`"
                                @click="emit('inc', p.id)"
                            >
                                <Plus :size="15" />
                            </button>
                        </span>
                    </li>
                </ul>
                <button
                    v-if="(activeCategory?.products.length ?? 0) > LIMIT"
                    type="button"
                    class="btn btn-ghost-dark tb-all"
                    @click="showAll = !showAll"
                >
                    {{ showAll ? 'Show fewer' : `Show all ${activeCategory?.products.length} ${activeCategory?.name}` }}
                </button>
            </div>

            <aside class="tb-receipt" aria-label="Your table" data-anim="receipt">
                <div class="tb-receipt-head">
                    <p class="eyebrow">Table for tonight</p>
                    <h3 class="display">YOUR TABLE</h3>
                    <ReceiptText :size="22" aria-hidden="true" />
                </div>
                <ul v-if="bag.length" class="tb-receipt-lines">
                    <li v-for="p in bag" :key="p.id">
                        <span>{{ p.quantity }}×</span>
                        <span class="tb-receipt-name">{{ displayName(p.name) }}</span>
                        <span>{{ peso(p.price * p.quantity) }}</span>
                    </li>
                </ul>
                <p v-else class="tb-receipt-empty">Nothing on the table yet.</p>
                <div class="tb-receipt-total">
                    <span>Total · {{ count }} {{ count === 1 ? 'item' : 'items' }}</span>
                    <b ref="totalEl" class="display" data-anim="receipt-total">{{ peso(total) }}</b>
                </div>
                <button type="button" class="btn btn-gold tb-receipt-cta" :disabled="!count" @click="emit('book')">Book this table</button>
                <button type="button" class="tb-receipt-link" :disabled="!count" @click="emit('openBag')">Review order</button>
                <div class="tb-barcode" aria-hidden="true"></div>
            </aside>
        </div>

        <!-- Phones: the receipt sits far below the list, so a slim bar keeps the running total in reach -->
        <Transition name="tb-bar">
            <div v-if="count" class="tb-bar" data-anim="table-bar">
                <span class="tb-bar-count">{{ count }} {{ count === 1 ? 'item' : 'items' }}<span class="sr-only"> on your table</span></span>
                <b class="tb-bar-total display">{{ peso(total) }}</b>
                <button type="button" class="tb-bar-btn" @click="emit('openBag')">View order <ChevronUp :size="16" aria-hidden="true" /></button>
            </div>
        </Transition>

        <div class="tb-cravings" data-anim="cravings">
            <p class="tb-cravings-label">
                <span class="eyebrow">Pick your</span>
                <span class="serif-em">craving</span>
            </p>
            <div class="tb-cravings-row">
                <button
                    v-for="c in categories"
                    :key="c.name"
                    type="button"
                    class="tb-craving"
                    :class="{ 'is-active': activeCategory?.name === c.name }"
                    :aria-pressed="activeCategory?.name === c.name"
                    @click="pick(c.name)"
                >
                    <span class="tb-craving-icon">
                        <DishPlate v-if="categoryThumb(c)" :name="c.name" :src="categoryThumb(c)?.visual" :cutout="categoryThumb(c)?.cutout" :rim="false" />
                    </span>
                    <span class="tb-craving-name">{{ c.name }}</span>
                </button>
            </div>
        </div>
    </section>
</template>

<style scoped>
.tb {
    position: relative;
    padding: 64px 16px 40px;
    background: var(--cream);
    color: var(--ink);
}
.tb-wrap {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 28px;
}
.tb-table-col {
    display: grid;
    place-items: center;
}
.tb-table {
    position: relative;
    width: min(92vw, 520px);
    aspect-ratio: 1;
    border-radius: 50%;
    background: radial-gradient(circle at 50% 50%, #d9c7b0 0 60%, #c9b396 100%);
    box-shadow:
        0 0 0 14px var(--wood),
        0 0 0 16px #3d2214,
        0 30px 60px -20px #24231e80,
        inset 0 0 50px #5a352133;
}
.tb-cloth {
    position: absolute;
    inset: 10%;
    border-radius: 50%;
    background: radial-gradient(circle, #e8dccb 0, #dcccb5 100%);
    box-shadow: inset 0 2px 12px #5a352126;
}
.tb-plates {
    position: absolute;
    inset: 0;
}
.tb-plate {
    position: absolute;
    aspect-ratio: 1;
    transform: translate(-50%, -50%);
    transition:
        left 0.5s cubic-bezier(0.3, 1.3, 0.5, 1),
        top 0.5s cubic-bezier(0.3, 1.3, 0.5, 1),
        width 0.5s ease;
}
.plate-enter-active {
    transition:
        opacity 0.25s ease,
        transform 0.6s cubic-bezier(0.3, 1.55, 0.5, 1);
}
/* Dropped onto the table from above, lands with a small bounce */
.plate-enter-from {
    opacity: 0;
    transform: translate(-50%, -150%) scale(1.15);
}
.plate-leave-active {
    z-index: 2;
    transition:
        opacity 0.35s ease 0.08s,
        transform 0.4s cubic-bezier(0.5, 0, 0.75, 0);
}
/* Lifted off the table */
.plate-leave-to {
    opacity: 0;
    transform: translate(-50%, -130%) scale(1.12) rotate(-8deg);
}
.tb-empty {
    position: absolute;
    inset: 22%;
    display: grid;
    place-content: center;
    gap: 8px;
    margin: 0;
    text-align: center;
    color: #5a3521;
    font-size: 13px;
}
.tb-empty .display {
    font-size: clamp(30px, 8vw, 44px);
    color: #5a3521b3;
}
.tb-more {
    position: absolute;
    right: 8%;
    bottom: 8%;
    padding: 6px 12px;
    border-radius: 999px;
    background: var(--night);
    color: var(--gold);
    font-weight: 800;
    font-size: 13px;
}

.tb-eyebrow {
    color: var(--rust);
}
.tb-title {
    margin: 10px 0 16px;
    font-size: clamp(52px, 14vw, 96px);
    color: var(--grill);
}
.tb-title .hot {
    color: var(--ink);
}
.tb-pills {
    display: flex;
    gap: 8px;
    margin: 0 -16px 14px;
    padding: 2px 16px 6px;
    overflow-x: auto;
    scrollbar-width: none;
}
.tb-pill {
    flex: none;
    min-height: 44px;
    padding: 0 16px;
    border: 1.5px solid #24231e26;
    border-radius: 999px;
    background: var(--card);
    color: var(--ink);
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        color 0.2s ease,
        border-color 0.2s ease;
}
.tb-pill.is-active {
    border-color: var(--grill);
    background: var(--grill);
    color: #fffcf6;
}
.tb-list {
    display: grid;
    gap: 4px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.tb-row {
    display: grid;
    grid-template-columns: 52px minmax(0, 1fr) auto;
    grid-template-areas:
        'thumb text price'
        'thumb text qty';
    align-items: center;
    gap: 2px 12px;
    padding: 10px 8px;
    border-radius: 16px;
    border-bottom: 1px dashed #24231e1a;
    transition: background-color 0.2s ease;
}
.tb-row.is-on {
    background: #ef5b2a12;
}
.tb-row.is-out {
    opacity: 0.55;
}
.tb-thumb {
    grid-area: thumb;
    width: 52px;
}
.tb-row-text {
    grid-area: text;
    display: grid;
    gap: 2px;
    min-width: 0;
}
.tb-row-name {
    font-family: var(--display);
    font-weight: 900;
    font-size: 17px;
    letter-spacing: 0.02em;
    text-transform: uppercase;
    color: var(--rust);
    overflow-wrap: anywhere;
}
.tb-row-desc {
    display: -webkit-box;
    overflow: hidden;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    font-size: 12.5px;
    line-height: 1.4;
    color: #24231e99;
}
.tb-badge {
    justify-self: start;
    padding: 2px 8px;
    border-radius: 999px;
    background: #ffb35c40;
    color: #8a4a08;
    font-size: 11px;
    font-weight: 700;
}
.tb-badge.is-out {
    background: #ef5b2a26;
    color: var(--rust);
}
.tb-row-price {
    grid-area: price;
    justify-self: end;
    font-family: var(--display);
    font-weight: 900;
    font-size: 18px;
}
.tb-qty {
    grid-area: qty;
    display: inline-flex;
    align-items: center;
    justify-self: end;
    gap: 6px;
}
.tb-qty-btn {
    display: inline-grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 1.5px solid #24231e33;
    border-radius: 50%;
    background: var(--card);
    color: var(--ink);
    cursor: pointer;
    transition:
        transform 0.15s ease,
        background-color 0.2s ease;
}
.tb-qty-btn.is-add {
    border-color: var(--grill);
    background: var(--grill);
    color: #fffcf6;
}
.tb-qty-btn:hover:not(:disabled) {
    transform: scale(1.08);
}
.tb-qty-btn:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}
.tb-qty-n {
    min-width: 18px;
    text-align: center;
    font-weight: 800;
}
.tb-all {
    margin-top: 12px;
}

/* Receipt */
.tb-receipt {
    position: relative;
    align-self: start;
    overflow: hidden;
    border-radius: 22px;
    background: var(--card);
    box-shadow:
        0 24px 50px -24px #24231e66,
        0 0 0 1px #24231e14;
}
.tb-receipt-head {
    position: relative;
    padding: 18px 20px 16px;
    background: linear-gradient(135deg, var(--grill), var(--rust));
    color: #fffcf6;
}
.tb-receipt-head .eyebrow {
    color: #fffcf6b3;
}
.tb-receipt-head h3 {
    margin: 6px 0 0;
    font-size: 34px;
}
.tb-receipt-head svg {
    position: absolute;
    right: 18px;
    top: 18px;
    opacity: 0.8;
}
.tb-receipt-lines {
    display: grid;
    gap: 8px;
    max-height: 220px;
    margin: 0;
    padding: 16px 20px;
    overflow: auto;
    list-style: none;
    font-size: 13.5px;
}
.tb-receipt-lines li {
    display: grid;
    grid-template-columns: 30px minmax(0, 1fr) auto;
    gap: 8px;
}
.tb-receipt-name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.tb-receipt-empty {
    margin: 0;
    padding: 18px 20px;
    color: #24231e80;
    font-size: 13.5px;
}
.tb-receipt-total {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 2px 10px;
    margin: 0 20px;
    padding: 14px 0;
    border-top: 2px dashed #24231e26;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: #24231e99;
}
.tb-receipt-total span {
    white-space: nowrap;
}
.tb-receipt-total b {
    display: inline-block;
    font-size: 38px;
    color: var(--grill);
    letter-spacing: 0;
}
.tb-receipt-cta {
    display: flex;
    width: calc(100% - 40px);
    margin: 0 20px;
}
.tb-receipt-link {
    display: block;
    width: 100%;
    min-height: 44px;
    border: 0;
    background: none;
    color: var(--rust);
    font-weight: 700;
    font-size: 13px;
    text-decoration: underline;
    cursor: pointer;
}
.tb-receipt-link:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}
.tb-barcode {
    height: 30px;
    margin: 4px 20px 18px;
    background: repeating-linear-gradient(90deg, #24231e 0 2px, transparent 2px 4px, #24231e 4px 5px, transparent 5px 9px, #24231e 9px 12px, transparent 12px 14px);
    opacity: 0.55;
}

/* Phone running-total bar */
.tb-bar {
    position: sticky;
    bottom: max(12px, env(safe-area-inset-bottom));
    z-index: 20;
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto auto;
    align-items: center;
    gap: 10px;
    margin: 20px -4px 0;
    padding: 6px 6px 6px 18px;
    border-radius: 999px;
    background: var(--night);
    color: var(--cream);
    box-shadow: 0 18px 40px -16px #0d0c0acc;
}
.tb-bar-count {
    overflow: hidden;
    font-size: 12px;
    font-weight: 700;
    color: #f6f2e9cc;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.tb-bar-total {
    font-size: 22px;
    color: var(--gold);
}
.tb-bar-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    min-height: 44px;
    padding: 0 16px;
    border: 0;
    border-radius: 999px;
    background: var(--gold);
    color: var(--night);
    font: inherit;
    font-size: 13px;
    font-weight: 800;
    cursor: pointer;
}
.tb-bar-enter-active,
.tb-bar-leave-active {
    transition:
        transform 0.3s cubic-bezier(0.3, 1.3, 0.5, 1),
        opacity 0.2s ease;
}
.tb-bar-enter-from,
.tb-bar-leave-to {
    opacity: 0;
    transform: translateY(24px);
}
@media (prefers-reduced-motion: reduce) {
    .tb-bar-enter-active,
    .tb-bar-leave-active {
        transition: opacity 0.2s ease;
    }
    .tb-bar-enter-from,
    .tb-bar-leave-to {
        transform: none;
    }
}

/* Cravings row */
.tb-cravings {
    display: grid;
    gap: 10px;
    margin-top: 34px;
    padding-top: 22px;
    border-top: 1px solid #24231e1a;
}
.tb-cravings-label {
    display: flex;
    align-items: baseline;
    gap: 8px;
    margin: 0;
    color: var(--rust);
}
.tb-cravings-label .serif-em {
    font-size: 26px;
    color: var(--grill);
}
.tb-cravings-row {
    display: flex;
    gap: 6px;
    margin: 0 -16px;
    padding: 4px 16px 8px;
    overflow-x: auto;
    scrollbar-width: none;
}
.tb-craving {
    display: grid;
    justify-items: center;
    gap: 8px;
    flex: none;
    width: 92px;
    padding: 10px 6px;
    border: 0;
    border-radius: 18px;
    background: transparent;
    color: var(--ink);
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        transform 0.2s ease;
}
.tb-craving:hover {
    transform: translateY(-4px);
}
.tb-craving.is-active {
    background: var(--card);
    box-shadow: 0 10px 24px -16px #24231e80;
}
.tb-craving-icon {
    width: 60px;
}
.tb-craving-name {
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-align: center;
    text-transform: uppercase;
}

@media (min-width: 720px) {
    .tb {
        padding: 90px 32px 48px;
    }
    .tb-row {
        grid-template-columns: 56px minmax(0, 1fr) auto auto;
        grid-template-areas: 'thumb text price qty';
    }
    .tb-thumb {
        width: 56px;
    }
}
@media (min-width: 1100px) {
    .tb {
        padding: 110px clamp(32px, 4vw, 72px) 56px;
    }
    .tb-wrap {
        grid-template-columns: minmax(0, 1.05fr) minmax(0, 1.1fr) minmax(260px, 0.62fr);
        align-items: start;
        gap: 36px;
    }
    .tb-table-col {
        position: sticky;
        top: calc(var(--header-h) + 24px);
    }
    .tb-table {
        width: 100%;
        max-width: 560px;
    }
    .tb-receipt {
        position: sticky;
        top: calc(var(--header-h) + 24px);
    }
    .tb-title {
        font-size: clamp(64px, 6vw, 104px);
    }
    .tb-cravings {
        grid-template-columns: auto minmax(0, 1fr);
        align-items: center;
        gap: 28px;
    }
    .tb-cravings-label {
        flex-direction: column;
        gap: 0;
    }
    /* The sticky receipt is in view beside the list */
    .tb-bar {
        display: none;
    }
}
</style>
