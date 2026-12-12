<script setup lang="ts">
import { BookOpen, ChevronLeft, ChevronRight } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import MenuBookPage from './MenuBookPage.vue';
import type { BookPage } from './MenuBookPage.vue';
import type { HomeCategory, HomeProduct } from './types';
import { gsap, ScrollTrigger, motionOk } from './useHomeMotion';

const props = defineProps<{ categories: HomeCategory[]; quantities: Record<number, number> }>();
const emit = defineEmits<{ add: [id: number]; book: [] }>();

const chapters = computed(() => props.categories.filter((c) => c.products.length).slice(0, 10));
const starterDishes = computed<HomeProduct[]>(() => {
    const picks: HomeProduct[] = [];

    for (const c of chapters.value) {
        const p = c.products.find((x) => !x.soldOut);

        if (p && !picks.some((x) => x.id === p.id)) {
            picks.push(p);
        }

        if (picks.length === 3) {
            break;
        }
    }

    return picks;
});

/** Every page in reading order (cover first, thank-you last). */
const pages = computed<BookPage[]>(() => {
    const list: BookPage[] = [{ kind: 'cover' }];
    let n = 1;
    chapters.value.forEach((category) => {
        list.push({ kind: 'photo', category, number: n++ });
        list.push({ kind: 'list', category, number: n++ });
    });

    if (starterDishes.value.length) {
        list.push({ kind: 'starter', dishes: starterDishes.value, number: n++ });
    }

    list.push({ kind: 'thanks', number: n++ });

    return list;
});

/** Phones read one page at a time, so each category gets one page: photo banner over its list. */
const mobilePages = computed<BookPage[]>(() => {
    const list: BookPage[] = [{ kind: 'cover' }];
    let n = 1;
    chapters.value.forEach((category) => list.push({ kind: 'chapter', category, number: n++ }));

    if (starterDishes.value.length) {
        list.push({ kind: 'starter', dishes: starterDishes.value, number: n++ });
    }

    list.push({ kind: 'thanks', number: n++ });

    return list;
});

/** Desktop spreads: the cover sits alone on the right, then pages pair up. */
const spreads = computed(() => {
    const flat: BookPage[] = [{ kind: 'blank' }, ...pages.value];

    if (flat.length % 2) {
        flat.push({ kind: 'blank' });
    }

    const out: [BookPage, BookPage][] = [];

    for (let i = 0; i < flat.length; i += 2) {
        out.push([flat[i], flat[i + 1]]);
    }

    return out;
});

// ── Layout mode ──────────────────────────────────────────────────────────
const wide = ref(true);
const still = ref(false);
let mqWide: MediaQueryList | null = null;
let mqStill: MediaQueryList | null = null;
const syncMedia = () => {
    wide.value = mqWide?.matches ?? true;
    still.value = mqStill?.matches ?? false;
};

// ── Desktop: spread index + page-turn leaf ───────────────────────────────
const spread = ref(0);
const turning = ref<null | 'next' | 'prev'>(null);
let turnTimer: number | undefined;

const view = computed(() => {
    const s = spreads.value;
    const cur = s[spread.value] ?? s[0];

    if (turning.value === 'next') {
        const nxt = s[spread.value + 1];

        return { left: cur[0], right: nxt[1], front: cur[1], back: nxt[0] };
    }

    if (turning.value === 'prev') {
        const prv = s[spread.value - 1];

        return { left: prv[0], right: cur[1], front: prv[1], back: cur[0] };
    }

    return { left: cur[0], right: cur[1], front: null, back: null };
});

function finishTurn() {
    if (!turning.value) {
        return;
    }

    spread.value += turning.value === 'next' ? 1 : -1;
    turning.value = null;
    window.clearTimeout(turnTimer);
}

function turn(dir: 'next' | 'prev') {
    if (turning.value) {
        finishTurn();
    }

    if (dir === 'next' && spread.value >= spreads.value.length - 1) {
        return;
    }

    if (dir === 'prev' && spread.value <= 0) {
        return;
    }

    if (still.value) {
        spread.value += dir === 'next' ? 1 : -1;

        return;
    }

    turning.value = dir;
    // Fallback in case animationend never fires (leaf turns in 0.7s)
    turnTimer = window.setTimeout(finishTurn, 900);
}

// ── Mobile: one page at a time ───────────────────────────────────────────
const index = ref(0);
const slideDir = ref<'next' | 'prev'>('next');
const mobilePage = computed(() => mobilePages.value[index.value] ?? mobilePages.value[0]);

function step(dir: 'next' | 'prev') {
    touched = true;

    if (wide.value) {
        turn(dir);

        return;
    }

    const target = index.value + (dir === 'next' ? 1 : -1);

    if (target < 0 || target >= mobilePages.value.length) {
        return;
    }

    slideDir.value = dir;
    index.value = target;
}

const canPrev = computed(() => (wide.value ? spread.value > 0 : index.value > 0));
const canNext = computed(() => (wide.value ? spread.value < spreads.value.length - 1 : index.value < mobilePages.value.length - 1));
const position = computed(() =>
    wide.value ? `Spread ${spread.value + 1} of ${spreads.value.length}` : `Page ${index.value + 1} of ${mobilePages.value.length}`,
);

/** Chapter tabs jump straight to a category's photo page. */
const activeChapter = computed(() => {
    const page = wide.value ? spreads.value[spread.value]?.[0] : mobilePage.value;

    return page && (page.kind === 'photo' || page.kind === 'list' || page.kind === 'chapter') ? page.category.name : null;
});
function jump(name: string) {
    touched = true;
    const pageIndex = pages.value.findIndex((p) => p.kind === 'photo' && p.category.name === name);

    if (pageIndex < 0) {
        return;
    }

    turning.value = null;
    const mobileIndex = mobilePages.value.findIndex((p) => p.kind === 'chapter' && p.category.name === name);
    slideDir.value = mobileIndex > index.value ? 'next' : 'prev';
    index.value = Math.max(0, mobileIndex);
    // pages[i] lives in spread floor((i + 1) / 2) because of the blank before the cover
    spread.value = Math.floor((pageIndex + 1) / 2);
}

/** Same page across both layouts: phone page index ↔ index into `pages` (desktop reading order). */
const toFlat = (mobileIndex: number) => {
    const page = mobilePages.value[mobileIndex];

    if (!page || page.kind === 'cover') {
        return 0;
    }

    if (page.kind === 'chapter') {
        return pages.value.findIndex((p) => p.kind === 'photo' && p.category.name === page.category.name);
    }

    return pages.value.findIndex((p) => p.kind === page.kind);
};
const toMobile = (flatIndex: number) => {
    const page = pages.value[Math.max(0, flatIndex)];

    if (!page) {
        return 0;
    }

    if (page.kind === 'photo' || page.kind === 'list') {
        return mobilePages.value.findIndex((p) => p.kind === 'chapter' && p.category.name === page.category.name);
    }

    return Math.max(0, mobilePages.value.findIndex((p) => p.kind === page.kind));
};

watch(wide, (isWide) => {
    // keep roughly the same place when crossing the breakpoint
    turning.value = null;

    if (isWide) {
        spread.value = Math.min(spreads.value.length - 1, Math.floor((toFlat(index.value) + 1) / 2));
    } else {
        index.value = Math.max(0, toMobile(spread.value * 2 - 1));
    }
});
watch(chapters, () => {
    spread.value = Math.min(spread.value, spreads.value.length - 1);
    index.value = Math.min(index.value, mobilePages.value.length - 1);
});

function onKey(e: KeyboardEvent) {
    if ((e.target as HTMLElement)?.closest('button, a, input, textarea, select') && e.target !== e.currentTarget) {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') {
            return;
        }
    }

    if (e.key === 'ArrowRight') {
        e.preventDefault();
        step('next');
    } else if (e.key === 'ArrowLeft') {
        e.preventDefault();
        step('prev');
    }
}

// Swipe to turn on touch screens
let startX = 0;
let startY = 0;
function onPointerDown(e: PointerEvent) {
    startX = e.clientX;
    startY = e.clientY;
}
function onPointerUp(e: PointerEvent) {
    const dx = e.clientX - startX;

    if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(e.clientY - startY) * 1.4) {
        step(dx < 0 ? 'next' : 'prev');
    }
}

function addMany(ids: number[]) {
    ids.forEach((id) => emit('add', id));
}

// ── Motion: the closed book tilts up into view, then its cover swings open ──
const root = ref<HTMLElement | null>(null);
let touched = false;
let ctx: gsap.Context | null = null;

onMounted(() => {
    mqWide = window.matchMedia('(min-width: 900px)');
    mqStill = window.matchMedia('(prefers-reduced-motion: reduce)');
    syncMedia();
    mqWide.addEventListener('change', syncMedia);
    mqStill.addEventListener('change', syncMedia);

    const el = root.value;

    if (!el || !motionOk()) {
        return;
    }

    ctx = gsap.context(() => {
        const stage = el.querySelector('.mb-stage');

        gsap.from(stage, {
            y: 70,
            opacity: 0,
            rotationX: 16,
            transformPerspective: 1600,
            transformOrigin: '50% 100%',
            duration: 1.1,
            ease: 'power3.out',
            clearProps: 'transform,opacity',
            scrollTrigger: { trigger: stage, start: 'top 88%', once: true },
        });
        // Open the cover once, unless the visitor already turned a page themselves
        ScrollTrigger.create({
            trigger: stage,
            start: 'top 45%',
            once: true,
            onEnter: () => {
                gsap.delayedCall(0.35, () => {
                    if (!touched && wide.value && spread.value === 0 && !turning.value) {
                        turn('next');
                    }
                });
            },
        });
    }, el);
});
onBeforeUnmount(() => {
    ctx?.revert();
    mqWide?.removeEventListener('change', syncMedia);
    mqStill?.removeEventListener('change', syncMedia);
    window.clearTimeout(turnTimer);
});
</script>

<template>
    <section ref="root" class="menu-book" data-anim="menu" aria-labelledby="menu-title">
        <div class="mb-head">
            <p class="eyebrow">06 / The menu</p>
            <h2 id="menu-title" class="display mb-title" data-anim="title">OPEN THE <span class="hot">MENU</span></h2>
            <p class="mb-sub">Flip through every chapter of the grill. Tap <b>Add</b> on anything that catches your eye — it lands on your table.</p>
        </div>

        <div class="mb-tabs" role="toolbar" aria-label="Menu chapters">
            <button
                v-for="c in chapters"
                :key="c.name"
                type="button"
                class="mb-tab"
                :class="{ 'is-active': activeChapter === c.name }"
                :aria-pressed="activeChapter === c.name"
                @click="jump(c.name)"
            >
                {{ c.name }}
            </button>
        </div>

        <div
            class="mb-stage"
            data-anim="book"
            tabindex="0"
            role="region"
            aria-roledescription="menu book"
            :aria-label="`Menu book. ${position}. Use the left and right arrow keys to turn pages.`"
            @keydown="onKey"
            @pointerdown="onPointerDown"
            @pointerup="onPointerUp"
        >
            <!-- Desktop: open book with a turning leaf -->
            <div v-if="wide" class="mb-book" :class="{ 'is-closed': spread === 0 && !turning, [`is-turning-${turning}`]: turning }">
                <div class="mb-half mb-left">
                    <MenuBookPage :key="`l-${spread}-${turning}`" :page="view.left" :quantities="quantities" side="left" @add="emit('add', $event)" @add-many="addMany" @book="emit('book')" />
                </div>
                <div class="mb-half mb-right">
                    <MenuBookPage :key="`r-${spread}-${turning}`" :page="view.right" :quantities="quantities" side="right" @add="emit('add', $event)" @add-many="addMany" @book="emit('book')" />
                </div>
                <div v-if="turning && view.front && view.back" class="mb-leaf" :class="`is-${turning}`" data-anim="book-leaf" aria-hidden="true" @animationend="finishTurn">
                    <div class="mb-face mb-front"><MenuBookPage :page="view.front" :quantities="quantities" side="right" /></div>
                    <div class="mb-face mb-back"><MenuBookPage :page="view.back" :quantities="quantities" side="left" /></div>
                </div>
                <span class="mb-spine" aria-hidden="true"></span>
            </div>

            <!-- Mobile: one page, slides sideways -->
            <div v-else class="mb-single">
                <Transition :name="still ? '' : `mb-slide-${slideDir}`" mode="out-in">
                    <div :key="index" class="mb-single-page">
                        <MenuBookPage :page="mobilePage" :quantities="quantities" side="right" @add="emit('add', $event)" @add-many="addMany" @book="emit('book')" />
                    </div>
                </Transition>
            </div>
        </div>

        <div class="mb-controls">
            <button type="button" class="icon-btn" :disabled="!canPrev" aria-label="Previous page" @click="step('prev')">
                <ChevronLeft :size="20" aria-hidden="true" />
            </button>
            <p class="mb-pos" aria-live="polite"><BookOpen :size="15" aria-hidden="true" />{{ position }}</p>
            <button type="button" class="icon-btn" :disabled="!canNext" aria-label="Next page" @click="step('next')">
                <ChevronRight :size="20" aria-hidden="true" />
            </button>
        </div>
    </section>
</template>

<style scoped>
.menu-book {
    position: relative;
    padding: clamp(72px, 10vw, 128px) 20px;
    background:
        radial-gradient(60% 50% at 50% 60%, #ffb35c22, transparent 70%),
        var(--cream);
    overflow: hidden;
}
.mb-head {
    max-width: 720px;
    margin: 0 auto;
    text-align: center;
}
.mb-head .eyebrow {
    color: var(--rust);
}
.mb-title {
    margin: 10px 0 12px;
    font-size: clamp(48px, 9vw, 120px);
    line-height: 0.9;
}
.mb-sub {
    max-width: 46ch;
    margin: 0 auto;
    color: #24231eb3;
    line-height: 1.6;
}
.mb-tabs {
    position: relative;
    z-index: 5;
    display: flex;
    gap: 8px;
    max-width: 1100px;
    margin: 28px auto 40px;
    padding: 4px 2px;
    overflow-x: auto;
    scrollbar-width: none;
    justify-content: safe center;
}
.mb-tabs::-webkit-scrollbar {
    display: none;
}
.mb-tab {
    flex: none;
    min-height: 44px;
    padding: 0 16px;
    border: 1.5px solid var(--line);
    border-radius: 999px;
    background: var(--card);
    color: var(--ink);
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
    transition:
        background 0.2s,
        color 0.2s,
        border-color 0.2s;
}
.mb-tab:hover {
    border-color: var(--grill);
}
.mb-tab.is-active {
    border-color: var(--ink);
    background: var(--ink);
    color: var(--cream);
}
.mb-stage {
    position: relative;
    max-width: 1100px;
    margin: 0 auto;
    /* deep perspective: a standing leaf grows only slightly toward the viewer */
    perspective: 4800px;
    outline: none;
    touch-action: pan-y;
}
.mb-stage:focus-visible {
    border-radius: 20px;
    box-shadow: 0 0 0 3px var(--gold);
}
.mb-book {
    position: relative;
    display: grid;
    grid-template-columns: 1fr 1fr;
    height: min(640px, 76vh);
    min-height: 520px;
    border-radius: 18px;
    filter: drop-shadow(0 40px 50px #24231e40) drop-shadow(0 8px 12px #24231e30);
    perspective: 4800px;
    transition: transform 0.9s cubic-bezier(0.6, 0, 0.2, 1);
}
.mb-book.is-closed {
    transform: translateX(-25%);
}
.mb-half {
    position: relative;
}
.mb-book.is-closed .mb-left {
    visibility: hidden;
}
.mb-spine {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 50%;
    width: 2px;
    transform: translateX(-1px);
    background: linear-gradient(180deg, transparent, #5a352155 20%, #5a352155 80%, transparent);
    pointer-events: none;
}
.mb-book.is-closed .mb-spine {
    display: none;
}
.mb-leaf {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 50%;
    width: 50%;
    transform-origin: left center;
    transform-style: preserve-3d;
    z-index: 3;
    /* ≈ power2.inOut */
    animation: mb-turn-next 0.7s cubic-bezier(0.45, 0, 0.55, 1) forwards;
}
.mb-leaf.is-prev {
    animation-name: mb-turn-prev;
}
.mb-face {
    position: absolute;
    inset: 0;
    backface-visibility: hidden;
}
.mb-back {
    transform: rotateY(180deg);
}
/* Curl shading: darkest along the fold as the leaf stands up, with a soft sheen */
.mb-front::after,
.mb-back::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background:
        linear-gradient(90deg, #0000004d, #00000014 22%, transparent 45%, #ffffff1f 78%, #00000026);
    pointer-events: none;
    animation: mb-shade 0.7s cubic-bezier(0.45, 0, 0.55, 1) forwards;
}
.mb-back::after {
    background: linear-gradient(270deg, #0000004d, #00000014 22%, transparent 45%, #ffffff1f 78%, #00000026);
}
/* Shadow the turning leaf casts on the page underneath */
.mb-book.is-turning-next .mb-right::after,
.mb-book.is-turning-prev .mb-left::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: 2;
    pointer-events: none;
    background: linear-gradient(90deg, #00000059, transparent 55%);
    animation: mb-cast 0.7s cubic-bezier(0.45, 0, 0.55, 1) forwards;
}
.mb-book.is-turning-prev .mb-left::after {
    background: linear-gradient(270deg, #00000059, transparent 55%);
}
@keyframes mb-cast {
    0% {
        opacity: 0.9;
    }
    100% {
        opacity: 0;
    }
}
@keyframes mb-turn-next {
    from {
        transform: rotateY(0deg);
    }
    to {
        transform: rotateY(-180deg);
    }
}
@keyframes mb-turn-prev {
    from {
        transform: rotateY(-180deg);
    }
    to {
        transform: rotateY(0deg);
    }
}
@keyframes mb-shade {
    0%,
    100% {
        opacity: 0;
    }
    50% {
        opacity: 1;
    }
}
.mb-single {
    position: relative;
    max-width: 460px;
    margin: 0 auto;
    min-height: 480px;
    border-radius: 16px;
    filter: drop-shadow(0 24px 30px #24231e33);
}
.mb-single-page {
    position: relative;
    min-height: 480px;
    display: grid;
}
.mb-single-page > :deep(.bp) {
    min-height: 480px;
}
.mb-slide-next-enter-active,
.mb-slide-next-leave-active,
.mb-slide-prev-enter-active,
.mb-slide-prev-leave-active {
    transition:
        transform 0.28s ease,
        opacity 0.28s ease;
}
.mb-slide-next-enter-from,
.mb-slide-prev-leave-to {
    transform: translateX(40px) rotate(1.5deg);
    opacity: 0;
}
.mb-slide-next-leave-to,
.mb-slide-prev-enter-from {
    transform: translateX(-40px) rotate(-1.5deg);
    opacity: 0;
}
.mb-controls {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 16px;
    margin-top: 24px;
}
.mb-pos {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-width: 150px;
    justify-content: center;
    margin: 0;
    font-size: 13px;
    font-weight: 700;
    color: #24231eb3;
}
.mb-controls .icon-btn:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}
@media (prefers-reduced-motion: reduce) {
    .mb-book {
        transition: none;
    }
    .mb-leaf {
        animation-duration: 0.01ms;
    }
}
</style>
