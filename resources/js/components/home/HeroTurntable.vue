<script setup lang="ts">
import { ArrowDown, ArrowLeft, ArrowRight, Plus } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeProduct } from './types';
import { gsap, motionOk } from './useHomeMotion';

const props = defineProps<{
    dishes: HomeProduct[];
    quantities: Record<number, number>;
    ticker: string[];
    still: boolean;
    ready: boolean;
}>();
const emit = defineEmits<{ add: [id: number]; menu: [] }>();

const active = ref(0);
// Turns accumulate so the tray always spins the short way and never unwinds
const turns = ref(0);
const count = computed(() => Math.max(1, props.dishes.length));
const step = computed(() => 360 / count.value);
const dish = computed(() => props.dishes[active.value] ?? null);
const titleWords = computed(() => (dish.value ? displayName(dish.value.name).toUpperCase().split(/\s+/) : []));

// Desktop: the front dish faces the copy on the left. Phone: it sits at the top of the tray.
const front = ref(180);
let media: MediaQueryList | undefined;
const setFront = () => (front.value = media?.matches ? 180 : 270);

function go(index: number) {
    if (!props.dishes.length) {
        return;
    }

    const target = ((index % count.value) + count.value) % count.value;
    let delta = target - active.value;

    if (delta > count.value / 2) {
        delta -= count.value;
    }

    if (delta < -count.value / 2) {
        delta += count.value;
    }

    turns.value += delta;
    active.value = target;
}
const next = () => go(active.value + 1);
const prev = () => go(active.value - 1);

// Rotation of the whole tray, in degrees: the active dish lands on `front`
// The tray starts wound back and spins into place when the hero enters
const spinOffset = ref(motionOk() ? -150 : 0);
const rotation = computed(() => front.value - turns.value * step.value + spinOffset.value);
const dishStyle = (index: number) => {
    const angle = index * step.value + rotation.value;

    return { '--angle': `${angle}deg` };
};

// Auto-advance, paused on hover/focus, when hidden, before the intro ends, or with reduced motion
const paused = ref(false);
let timer: ReturnType<typeof setInterval> | undefined;
function startTimer() {
    clearInterval(timer);
    timer = setInterval(() => {
        if (!paused.value && !props.still && props.ready && !document.hidden && props.dishes.length > 1) {
            next();
        }
    }, 5200);
}
const section = ref<HTMLElement | null>(null);
function onFocusOut(event: FocusEvent) {
    if (!section.value?.contains(event.relatedTarget as Node | null)) {
        paused.value = false;
    }
}

// Swipe on the tray
let startX = 0;
let startY = 0;
let tracking = false;
function onPointerDown(event: PointerEvent) {
    tracking = true;
    startX = event.clientX;
    startY = event.clientY;
}
function onPointerUp(event: PointerEvent) {
    if (!tracking) {
        return;
    }

    tracking = false;
    const dx = event.clientX - startX;
    const dy = event.clientY - startY;

    if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
        if (dx < 0) {
            next();
        } else {
            prev();
        }
    }
}

watch(
    () => props.dishes.length,
    () => {
        if (active.value >= props.dishes.length) {
            active.value = 0;
            turns.value = 0;
        }
    },
);

// ── Motion ────────────────────────────────────────────────────────────────
let ctx: gsap.Context | null = null;
let entrance: gsap.core.Timeline | null = null;

// Price on screen; counts from the last dish's price to the new one
const priceShown = ref(dish.value?.price ?? 0);
const priceTween = { v: priceShown.value };
watch(
    () => dish.value?.price ?? 0,
    (price) => {
        gsap.killTweensOf(priceTween);

        if (!motionOk() || !ctx) {
            priceTween.v = price;
            priceShown.value = price;

            return;
        }

        ctx.add(() => {
            gsap.to(priceTween, {
                v: price,
                duration: 0.8,
                delay: 0.3,
                ease: 'power2.out',
                onUpdate: () => (priceShown.value = Math.round(priceTween.v)),
                onComplete: () => (priceShown.value = price),
            });
        });
    },
);

function playEntrance() {
    if (entrance) {
        entrance.play();
    } else {
        spinOffset.value = 0;
    }
}

/** Dish swap: the old title slides up out of its mask, the new one rises in */
function onLeave(el: Element, done: () => void) {
    if (!motionOk() || !ctx) {
        return done();
    }

    ctx.add(() => {
        gsap.timeline({ onComplete: done })
            .to(el.querySelectorAll('.hero-word-in'), { yPercent: -115, duration: 0.32, ease: 'power2.in', stagger: 0.03 }, 0)
            .to(el.querySelectorAll('.hero-meta, .hero-desc'), { opacity: 0, y: -10, duration: 0.25, ease: 'power1.in' }, 0);
    });
}
function onEnter(el: Element, done: () => void) {
    if (!motionOk() || !ctx) {
        return done();
    }

    ctx.add(() => {
        gsap.timeline({ onComplete: done })
            .from(el.querySelectorAll('.hero-word-in'), { yPercent: 115, duration: 0.7, ease: 'power4.out', stagger: 0.07 }, 0)
            .from(el.querySelectorAll('.hero-meta, .hero-desc'), { opacity: 0, y: 14, duration: 0.45, ease: 'power2.out', stagger: 0.08 }, 0.15);
    });
}

onMounted(() => {
    media = window.matchMedia('(min-width: 900px)');
    setFront();
    media.addEventListener('change', setFront);
    startTimer();

    const el = section.value;

    if (el && motionOk()) {
        const q = gsap.utils.selector(el);

        ctx = gsap.context(() => {
            // Hidden until the intro hands over; built paused so the from-states apply now
            entrance = gsap
                .timeline({ paused: true })
                .from(q('.hero-stage'), { opacity: 0, scale: 0.86, duration: 1.2, ease: 'power3.out' }, 0)
                // A frame in, so the wound-back angle has been painted and the CSS transition runs
                .call(() => (spinOffset.value = 0), [], 0.05)
                .from(q('.hero-word-in'), { yPercent: 115, duration: 0.9, ease: 'power4.out', stagger: 0.08 }, 0.2)
                .from(
                    q('.hero-eyebrow, .hero-meta, .hero-desc, .hero-actions > *, .hero-controls'),
                    { opacity: 0, y: 22, duration: 0.6, ease: 'power3.out', stagger: 0.07, clearProps: 'transform,opacity' },
                    0.45,
                )
                .from(q('.hero-ticker'), { yPercent: 100, opacity: 0, duration: 0.6, ease: 'power3.out' }, 0.7);
        }, el);
    } else {
        spinOffset.value = 0;
    }

    if (props.ready) {
        playEntrance();
    }
});
watch(
    () => props.ready,
    (ready) => ready && playEntrance(),
);
onBeforeUnmount(() => {
    clearInterval(timer);
    media?.removeEventListener('change', setFront);
    gsap.killTweensOf(priceTween);
    ctx?.revert();
});

defineExpose({ go, next, prev, active });
</script>

<template>
    <section
        ref="section"
        class="hero"
        aria-roledescription="carousel"
        aria-label="Signature dishes"
        data-anim="hero"
        @mouseenter="paused = true"
        @mouseleave="paused = false"
        @focusin="paused = true"
        @focusout="onFocusOut"
    >
        <div class="hero-bg" aria-hidden="true"></div>

        <div class="hero-copy" data-anim="hero-copy">
            <p class="eyebrow hero-eyebrow">
                BYPASS GRILL / SIGNATURE
                <span class="hero-count">{{ String(active + 1).padStart(2, '0') }} / {{ String(dishes.length).padStart(2, '0') }}</span>
            </p>
            <Transition mode="out-in" :css="false" @leave="onLeave" @enter="onEnter">
                <div v-if="dish" :key="dish.id" class="hero-dish-copy" aria-live="polite">
                    <h1 class="display hero-title" data-anim="hero-title">
                        <span
                            v-for="(word, i) in titleWords"
                            :key="`${dish.id}-${i}`"
                            class="hero-word"
                            :class="{ 'is-hot': i === titleWords.length - 1 && titleWords.length > 1 }"
                        >
                            <span class="hero-word-in">{{ word }}</span>
                        </span>
                    </h1>
                    <p class="hero-meta">
                        <span class="hero-chip">{{ dish.category }}</span>
                        <b class="hero-price" aria-hidden="true">{{ peso(priceShown) }}</b>
                        <span class="sr-only">{{ peso(dish.price) }}</span>
                        <span v-if="dish.soldOut" class="hero-stock is-out">Sold out today</span>
                        <span v-else-if="dish.lowStock" class="hero-stock">Few left</span>
                    </p>
                    <p class="hero-desc">
                        {{ dish.description || 'Straight off the charcoal: smoky, juicy and made to share. Add it to your table.' }}
                    </p>
                </div>
                <div v-else key="empty" class="hero-dish-copy">
                    <h1 class="display hero-title">
                        <span class="hero-word"><span class="hero-word-in">SMOKED.</span></span>
                        <span class="hero-word is-hot"><span class="hero-word-in">GRILLED.</span></span>
                    </h1>
                    <p class="hero-desc">The menu is warming up. Check back in a moment.</p>
                </div>
            </Transition>

            <div class="hero-actions">
                <button v-if="dish" type="button" class="btn btn-gold" :disabled="dish.soldOut" @click="emit('add', dish.id)">
                    <Plus :size="17" aria-hidden="true" /> Add to my table
                    <span v-if="quantities[dish.id]" class="hero-qty">{{ quantities[dish.id] }}</span>
                </button>
                <button type="button" class="btn btn-ghost-light" @click="emit('menu')">
                    See the menu <ArrowDown :size="16" aria-hidden="true" />
                </button>
            </div>

            <div v-if="dishes.length > 1" class="hero-controls">
                <button type="button" class="icon-btn" aria-label="Previous dish" @click="prev"><ArrowLeft :size="18" /></button>
                <div class="hero-dots" role="tablist" aria-label="Choose a dish">
                    <button
                        v-for="(d, i) in dishes"
                        :key="d.id"
                        type="button"
                        role="tab"
                        class="hero-dot"
                        :class="{ 'is-active': i === active }"
                        :aria-selected="i === active"
                        :aria-label="displayName(d.name)"
                        @click="go(i)"
                    ></button>
                </div>
                <button type="button" class="icon-btn" aria-label="Next dish" @click="next"><ArrowRight :size="18" /></button>
            </div>
        </div>

        <div class="hero-stage" data-anim="hero-stage" @pointerdown="onPointerDown" @pointerup="onPointerUp" @pointercancel="tracking = false">
            <div class="hero-tray" data-anim="hero-tray" :style="{ '--rotation': `${rotation}deg` }">
                <svg class="hero-engrave" viewBox="0 0 400 400" aria-hidden="true">
                    <defs>
                        <path id="hero-ring" d="M200,200 m-168,0 a168,168 0 1,1 336,0 a168,168 0 1,1 -336,0" />
                    </defs>
                    <text>
                        <textPath href="#hero-ring">
                            FIRE &amp; SMOKE ✦ REAL CHARCOAL ✦ BYPASS GRILL ✦ SINCE THE FIRST ORDER ✦ FIRE &amp; SMOKE ✦ REAL CHARCOAL ✦
                        </textPath>
                    </text>
                </svg>
                <div class="hero-tray-inner" aria-hidden="true"></div>
                <button
                    v-for="(d, i) in dishes"
                    :key="d.id"
                    type="button"
                    class="hero-dish"
                    :class="{ 'is-active': i === active }"
                    :style="dishStyle(i)"
                    :tabindex="i === active ? -1 : 0"
                    :aria-label="i === active ? displayName(d.name) : `Show ${displayName(d.name)}`"
                    data-anim="hero-dish"
                    @click="go(i)"
                >
                    <span class="hero-dish-halo" aria-hidden="true"></span>
                    <DishPlate :name="displayName(d.name)" :src="d.visual" :cutout="d.cutout" :eager="i < 3" />
                </button>
            </div>
        </div>

        <div class="ticker hero-ticker" aria-hidden="true">
            <div class="ticker-track" data-anim="ticker">
                <span v-for="n in 2" :key="n" class="ticker-run">
                    <span v-for="word in ticker" :key="word">{{ word }} <i>✦</i></span>
                </span>
            </div>
        </div>
    </section>
</template>

<style scoped>
.hero {
    --tray: 150vw;
    --dish: 21%;
    --radius: calc(var(--tray) * 0.335);

    position: relative;
    display: flex;
    flex-direction: column;
    min-height: 100svh;
    padding: calc(var(--header-h) + 18px) 20px 0;
    overflow: hidden;
    background: var(--night);
    color: var(--cream);
    isolation: isolate;
}
.hero-bg {
    position: absolute;
    inset: 0;
    z-index: -1;
    background:
        radial-gradient(80% 55% at 50% 100%, #ad3b1999 0%, transparent 60%),
        radial-gradient(60% 45% at 15% 20%, #ef5b2a26 0%, transparent 60%),
        linear-gradient(180deg, #171612 0%, #0d0c0a 55%, #2a120a 100%);
}
.hero-bg::after {
    content: '';
    position: absolute;
    inset: 0;
    opacity: 0.35;
    background-image: radial-gradient(#f6f2e90f 1px, transparent 1px);
    background-size: 22px 22px;
}
.hero-copy {
    position: relative;
    z-index: 2;
    max-width: 560px;
}
.hero-eyebrow {
    display: flex;
    gap: 12px;
    align-items: center;
    color: var(--amber);
}
.hero-count {
    color: #f6f2e980;
}
.hero-title {
    display: flex;
    flex-wrap: wrap;
    gap: 0 0.18em;
    margin: 14px 0 14px;
    font-size: clamp(54px, 15.5vw, 132px);
    color: var(--cream);
}
.hero-word {
    /* mask for the rise-in; the padding keeps the caps clear of the clip */
    display: inline-block;
    overflow: hidden;
    padding: 0.08em 0 0.04em;
    margin: -0.08em 0 -0.04em;
}
.hero-word-in {
    display: inline-block;
}
.hero-word.is-hot {
    color: var(--orange);
}
.hero-meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0 0 10px;
}
.hero-chip {
    padding: 5px 12px;
    border: 1px solid #f6f2e94d;
    border-radius: 999px;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    color: #f6f2e9cc;
}
.hero-price {
    font-family: var(--display);
    font-size: 30px;
    font-weight: 900;
    color: var(--gold);
}
.hero-stock {
    padding: 4px 10px;
    border-radius: 999px;
    background: #ffb35c26;
    color: var(--amber);
    font-size: 12px;
    font-weight: 700;
}
.hero-stock.is-out {
    background: #ef5b2a33;
    color: #ffb59a;
}
.hero-desc {
    display: -webkit-box;
    max-width: 44ch;
    margin: 0;
    overflow: hidden;
    -webkit-line-clamp: 3;
    -webkit-box-orient: vertical;
    font-size: 15px;
    line-height: 1.55;
    color: #f6f2e9b3;
}
.hero-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 20px;
}
.hero-qty {
    display: inline-grid;
    place-items: center;
    min-width: 24px;
    height: 24px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--night);
    color: var(--gold);
    font-size: 12px;
}
.hero-controls {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-top: 18px;
    color: var(--cream);
}
.hero-dots {
    display: flex;
    gap: 2px;
}
.hero-dot {
    position: relative;
    width: 22px;
    height: 44px;
    border: 0;
    background: none;
    cursor: pointer;
}
.hero-dot::after {
    content: '';
    position: absolute;
    left: 50%;
    top: 50%;
    width: 8px;
    height: 8px;
    border-radius: 999px;
    background: #f6f2e94d;
    transform: translate(-50%, -50%);
    transition:
        width 0.3s ease,
        background-color 0.3s ease;
}
.hero-dot.is-active::after {
    width: 18px;
    background: var(--gold);
}

/* Tray */
.hero-stage {
    position: relative;
    flex: 1;
    min-height: calc(var(--tray) * 0.62);
    margin: 8px -20px 0;
    touch-action: pan-y;
}
.hero-tray {
    position: absolute;
    left: 50%;
    top: calc(var(--tray) * 0.2);
    width: var(--tray);
    aspect-ratio: 1;
    border-radius: 50%;
    transform: translateX(-50%);
    background:
        radial-gradient(circle at 50% 50%, #fffcf6 0 30%, transparent 30.4%),
        radial-gradient(circle at 50% 50%, #f3ecdf 0 47%, #e6dccb 47.3% 48.2%, #f1e9da 48.5% 100%);
    box-shadow:
        0 40px 80px -30px #000000cc,
        0 0 0 10px #f6f2e914,
        inset 0 -20px 50px #ad3b1926;
}
.hero-tray-inner {
    position: absolute;
    inset: 33%;
    border-radius: 50%;
    border: 1px dashed #ad3b1926;
}
.hero-engrave {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    transform: rotate(var(--rotation));
    transition: transform 1.1s cubic-bezier(0.6, -0.12, 0.25, 1.22);
}
.hero-engrave text {
    font-family: var(--display);
    font-size: 15px;
    font-weight: 900;
    letter-spacing: 4px;
    fill: #ad3b192e;
}
.hero-dish {
    position: absolute;
    left: 50%;
    top: 50%;
    width: var(--dish);
    aspect-ratio: 1;
    padding: 0;
    border: 0;
    border-radius: 50%;
    background: none;
    cursor: pointer;
    transform: translate(-50%, -50%) rotate(var(--angle)) translateX(var(--radius)) rotate(calc(-1 * var(--angle))) scale(0.92);
    transition:
        transform 1.1s cubic-bezier(0.6, -0.12, 0.25, 1.22),
        filter 0.6s ease,
        opacity 0.6s ease;
    filter: saturate(0.85);
}
.hero-dish.is-active {
    z-index: 2;
    cursor: default;
    filter: none;
    transform: translate(-50%, -50%) rotate(var(--angle)) translateX(var(--radius)) rotate(calc(-1 * var(--angle))) scale(1.75);
}
.hero-dish-halo {
    position: absolute;
    inset: -9%;
    border-radius: 50%;
    background:
        radial-gradient(closest-side, transparent 80%, #ef5b2a 81%, #ff8a4c 88%, transparent 90%),
        conic-gradient(from 30deg, #ef5b2a00, #ef5b2a66, #ffb35c00, #ef5b2a55, #ef5b2a00);
    opacity: 0;
    transform: scale(0.85);
    transition:
        opacity 0.6s ease 0.4s,
        transform 0.6s ease 0.4s;
}
.hero-dish.is-active .hero-dish-halo {
    opacity: 1;
    transform: scale(1);
}
.hero-dish :deep(.dish-plate) {
    position: relative;
}

.hero-ticker {
    position: relative;
    z-index: 3;
    margin: 0 -20px;
    padding: 9px 0;
    background: var(--orange);
    color: var(--night);
    font-family: var(--display);
    font-size: 14px;
    letter-spacing: 0.16em;
    text-transform: uppercase;
}
.hero-ticker :deep(i),
.hero-ticker i {
    color: var(--night);
}


@media (min-width: 900px) {
    .hero {
        --tray: min(122vh, 1100px);
        --dish: 19%;

        justify-content: center;
        min-height: max(100vh, 680px);
        padding: calc(var(--header-h) + 24px) 0 0 clamp(28px, 6vw, 96px);
    }
    .hero-copy {
        max-width: min(46vw, 620px);
        padding-bottom: 60px;
    }
    .hero-title {
        font-size: clamp(72px, 8.4vw, 150px);
    }
    .hero-stage {
        position: absolute;
        inset: 0;
        margin: 0;
        min-height: 0;
    }
    .hero-tray {
        left: auto;
        right: calc(var(--tray) * -0.42);
        top: 50%;
        transform: translateY(-50%);
    }
    .hero-ticker {
        position: absolute;
        left: 0;
        right: 0;
        bottom: 0;
        margin: 0;
    }
}
@media (min-width: 1400px) {
    .hero-tray {
        right: calc(var(--tray) * -0.34);
    }
}
</style>
