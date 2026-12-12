<script setup lang="ts">
import { ChevronsLeftRight, Flame, Wind } from 'lucide-vue-next';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { gsap, motionOk } from './useHomeMotion';

defineProps<{ words: string[] }>();
const emit = defineEmits<{ book: [] }>();

const split = ref(50);
const frame = ref<HTMLElement | null>(null);
let dragging = false;

function setFromPointer(clientX: number) {
    const rect = frame.value?.getBoundingClientRect();

    if (!rect) {
        return;
    }

    split.value = Math.round(Math.min(96, Math.max(4, ((clientX - rect.left) / rect.width) * 100)));
}
function onDown(e: PointerEvent) {
    stopHint();
    dragging = true;
    (e.currentTarget as HTMLElement).setPointerCapture?.(e.pointerId);
    setFromPointer(e.clientX);
}
function onMove(e: PointerEvent) {
    if (dragging) {
        setFromPointer(e.clientX);
    }
}
function onUp() {
    dragging = false;
}
function onKey(e: KeyboardEvent) {
    stopHint();
    const steps: Record<string, number> = { ArrowLeft: -5, ArrowDown: -5, ArrowRight: 5, ArrowUp: 5, PageDown: -20, PageUp: 20 };

    if (e.key in steps) {
        split.value = Math.min(96, Math.max(4, split.value + steps[e.key]));
    } else if (e.key === 'Home') {
        split.value = 4;
    } else if (e.key === 'End') {
        split.value = 96;
    } else {
        return;
    }

    e.preventDefault();
}
// First time in view: the handle sweeps 50 → 70 → 30 → 50 to show it can be dragged.
// Any drag or key press takes over at once.
let ctx: gsap.Context | null = null;
let hint: gsap.core.Timeline | null = null;
function stopHint() {
    hint?.kill();
    hint = null;
}
onMounted(() => {
    if (!frame.value || !motionOk()) {
        return;
    }

    const pos = { v: split.value };
    const apply = () => (split.value = Math.round(pos.v));

    ctx = gsap.context(() => {
        hint = gsap
            .timeline({
                onComplete: () => (hint = null),
                scrollTrigger: { trigger: frame.value, start: 'top 65%', once: true },
            })
            .to(pos, { v: 70, duration: 0.7, ease: 'power2.inOut', onUpdate: apply }, 0.3)
            .to(pos, { v: 30, duration: 0.9, ease: 'power2.inOut', onUpdate: apply })
            .to(pos, { v: 50, duration: 0.7, ease: 'back.out(1.6)', onUpdate: apply });
    }, frame.value);
});
onBeforeUnmount(() => ctx?.revert());

const flames = Array.from({ length: 9 }, (_, i) => i);
const puffs = Array.from({ length: 6 }, (_, i) => i);
const hazes = [0, 1, 2];
</script>

<template>
    <section class="stations" data-anim="stations" aria-labelledby="stations-title">
        <div class="st-marquee ticker" data-anim="outline-marquee" aria-hidden="true">
            <div class="ticker-track">
                <div v-for="n in 2" :key="n" class="ticker-run">
                    <span v-for="w in words" :key="w">{{ w }}<i>✦</i></span>
                </div>
            </div>
        </div>

        <div class="st-head">
            <p class="eyebrow">10 / Two stations</p>
            <h2 id="stations-title" class="display st-title" data-anim="title">TWO FIRES.<br /><span class="hot">ONE GRILL.</span></h2>
            <p class="st-sub">Drag across. On one side, open flame that sears and chars. On the other, low smoke that takes its sweet time. Every plate meets both.</p>
        </div>

        <div
            ref="frame"
            class="st-frame"
            :style="{ '--split': `${split}%` }"
            data-anim="stations-frame"
            @pointerdown="onDown"
            @pointermove="onMove"
            @pointerup="onUp"
            @pointercancel="onUp"
        >
            <!-- Fire scene (full) -->
            <div class="st-scene st-fire" aria-hidden="true">
                <div class="st-heat"></div>
                <span v-for="f in flames" :key="f" class="st-flame" :style="{ '--i': f }"></span>
                <div class="st-grate"></div>
                <div class="st-label">
                    <Flame :size="22" />
                    <b class="display">GRILL</b>
                    <span>Open flame · 300°C+ · the char, the crust</span>
                </div>
            </div>
            <!-- Smoke scene, clipped to the right of the handle -->
            <div class="st-scene st-smoke" aria-hidden="true">
                <div class="st-haze-wrap">
                    <span v-for="h in hazes" :key="h" class="st-haze" :style="{ '--i': h }"></span>
                    <span v-for="p in puffs" :key="p" class="st-puff" :style="{ '--i': p }"></span>
                </div>
                <div class="st-coals"></div>
                <div class="st-label st-label-right">
                    <Wind :size="22" />
                    <b class="display">SMOKE</b>
                    <span>Low &amp; slow · hours, not minutes · the tender</span>
                </div>
            </div>

            <div
                class="st-handle"
                role="slider"
                tabindex="0"
                aria-label="Compare the grill and smoke stations"
                aria-valuemin="4"
                aria-valuemax="96"
                :aria-valuenow="split"
                :aria-valuetext="`${split}% grill, ${100 - split}% smoke`"
                data-anim="stations-handle"
                @keydown="onKey"
            >
                <span class="st-knob"><ChevronsLeftRight :size="22" aria-hidden="true" /></span>
            </div>
        </div>

        <div class="st-foot">
            <button type="button" class="btn btn-fire" @click="emit('book')">Taste both tonight</button>
        </div>

        <div class="st-marquee st-marquee-b ticker" data-anim="outline-marquee" data-direction="reverse" aria-hidden="true">
            <div class="ticker-track">
                <div v-for="n in 2" :key="n" class="ticker-run">
                    <span v-for="w in words" :key="w">{{ w }}<i>✦</i></span>
                </div>
            </div>
        </div>
    </section>
</template>

<style scoped>
.stations {
    position: relative;
    padding: clamp(40px, 6vw, 72px) 0;
    background: var(--night);
    color: var(--cream);
    overflow: hidden;
}
.st-marquee {
    font-family: var(--display);
    font-weight: 900;
    font-size: clamp(56px, 10vw, 150px);
    line-height: 1.05;
    text-transform: uppercase;
    color: transparent;
    -webkit-text-stroke: 1.5px #f6f2e955;
}
.st-marquee :deep(i) {
    font-size: 0.4em;
    vertical-align: middle;
    -webkit-text-stroke: 0;
    color: var(--orange);
}
.st-marquee-b {
    -webkit-text-stroke-color: #ef5b2a77;
}
.st-head {
    max-width: 1200px;
    margin: 30px auto 36px;
    padding: 0 20px;
    display: grid;
    gap: 12px;
}
@media (min-width: 900px) {
    .st-head {
        grid-template-columns: 1fr 1fr;
        align-items: end;
        gap: 40px;
    }
    .st-head .eyebrow {
        grid-column: 1 / -1;
    }
}
.st-head .eyebrow {
    color: var(--amber);
}
.st-title {
    margin: 0;
    font-size: clamp(52px, 8.6vw, 120px);
    line-height: 0.9;
}
.st-sub {
    max-width: 44ch;
    margin: 0;
    color: #f6f2e9b3;
    line-height: 1.6;
}
.st-frame {
    position: relative;
    max-width: 1200px;
    height: clamp(360px, 52vw, 560px);
    margin: 0 20px;
    border-radius: 32px;
    overflow: hidden;
    touch-action: pan-y;
    user-select: none;
    cursor: ew-resize;
    box-shadow: 0 0 0 1px #f6f2e91a;
}
@media (min-width: 1240px) {
    .st-frame {
        margin: 0 auto;
    }
}
.st-scene {
    position: absolute;
    inset: 0;
}
.st-fire {
    background:
        radial-gradient(70% 45% at 50% 100%, #ff8a4c99, transparent 70%),
        linear-gradient(180deg, #120905 0%, #2e1106 45%, #6b230c 80%, #ad3b19 100%);
}
/* Heat shimmer above the bed of flames */
.st-heat {
    position: absolute;
    inset: 30% 0 0;
    background: radial-gradient(60% 70% at 50% 100%, #ffb35c55, transparent 70%);
    animation: st-glow 2.6s ease-in-out infinite alternate;
}
@keyframes st-glow {
    from {
        opacity: 0.6;
    }
    to {
        opacity: 1;
    }
}
.st-smoke {
    clip-path: inset(0 0 0 var(--split));
    background:
        radial-gradient(70% 50% at 70% 25%, #5d6b7a66, transparent 70%),
        linear-gradient(180deg, #2b3239 0%, #1d2227 55%, #121416 100%);
}
.st-grate {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 22%;
    height: 12px;
    background: repeating-linear-gradient(90deg, #0d0c0a 0 10px, transparent 10px 34px);
    box-shadow: 0 -3px 0 #0d0c0a;
}
/* Each flame: an orange body with a yellow-white core, flickering out of step */
.st-flame {
    position: absolute;
    bottom: 12%;
    left: calc(2% + var(--i) * 11%);
    width: 12%;
    height: 42%;
    transform-origin: 50% 100%;
    animation: st-flick calc(0.9s + var(--i) * 0.07s) ease-in-out infinite alternate;
    animation-delay: calc(var(--i) * -0.31s);
    mix-blend-mode: screen;
}
.st-flame::before,
.st-flame::after {
    content: '';
    position: absolute;
    left: 50%;
    bottom: 0;
    border-radius: 50% 50% 45% 45% / 65% 65% 35% 35%;
    transform: translateX(-50%);
    transform-origin: 50% 100%;
}
.st-flame::before {
    width: 100%;
    height: 100%;
    background:
        radial-gradient(45% 35% at 50% 85%, #ff8a4c 0%, transparent 100%),
        radial-gradient(50% 60% at 50% 70%, #ef5b2acc 0%, #c3441c88 55%, transparent 75%);
    filter: blur(3px);
}
.st-flame::after {
    width: 46%;
    height: 58%;
    background:
        radial-gradient(50% 40% at 50% 80%, #fffbe6 0%, transparent 100%),
        radial-gradient(50% 60% at 50% 70%, #ffd98a 0%, #ffb35c99 60%, transparent 80%);
    filter: blur(1.5px);
    animation: st-core calc(0.6s + var(--i) * 0.05s) ease-in-out infinite alternate;
    animation-delay: calc(var(--i) * -0.17s);
}
@keyframes st-flick {
    0% {
        transform: scale(0.94, 0.8) skewX(-3deg);
        opacity: 0.85;
    }
    50% {
        transform: scale(1.02, 1.08) skewX(2deg);
    }
    100% {
        transform: scale(0.97, 1.16) skewX(4deg);
        opacity: 1;
    }
}
@keyframes st-core {
    from {
        transform: translateX(-50%) scaleY(0.85);
    }
    to {
        transform: translateX(-50%) scaleY(1.12);
    }
}
.st-coals {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: 16%;
    background:
        radial-gradient(circle at 10% 60%, #ff8a4c 0 6px, transparent 8px),
        radial-gradient(circle at 30% 40%, #ef5b2a 0 5px, transparent 7px),
        radial-gradient(circle at 52% 70%, #ffb35c 0 4px, transparent 6px),
        radial-gradient(circle at 74% 50%, #ef5b2a 0 6px, transparent 8px),
        radial-gradient(circle at 90% 65%, #ff8a4c 0 5px, transparent 7px),
        #0d0c0a;
    /* soft edge so the haze fades into the coal bed instead of meeting a hard line */
    box-shadow: 0 -36px 40px 6px #0d0c0a;
}
/* Smoke: slow grey-blue haze bands plus a few soft puffs, fading out toward the coals */
.st-haze-wrap {
    position: absolute;
    inset: 0;
    overflow: hidden;
    -webkit-mask-image: linear-gradient(180deg, #000 0%, #000 55%, transparent 88%);
    mask-image: linear-gradient(180deg, #000 0%, #000 55%, transparent 88%);
}
.st-haze {
    position: absolute;
    left: -30%;
    width: 160%;
    height: 38%;
    top: calc(8% + var(--i) * 22%);
    border-radius: 50%;
    background: radial-gradient(50% 50% at 50% 50%, #a9b6c4 0%, #7d8a99aa 35%, transparent 70%);
    opacity: calc(0.34 - var(--i) * 0.06);
    filter: blur(24px);
    animation: st-drift calc(18s + var(--i) * 6s) ease-in-out infinite alternate;
    animation-delay: calc(var(--i) * -5s);
}
@keyframes st-drift {
    from {
        transform: translateX(-8%) scaleY(0.9);
    }
    to {
        transform: translateX(10%) scaleY(1.1);
    }
}
.st-puff {
    position: absolute;
    bottom: 14%;
    left: calc(6% + var(--i) * 15%);
    width: 26%;
    aspect-ratio: 1;
    border-radius: 50%;
    background: radial-gradient(closest-side, #b8c3cf66, #8a96a422 60%, transparent);
    filter: blur(14px);
    animation: st-rise 9s linear infinite;
    animation-delay: calc(var(--i) * -1.5s);
}
@keyframes st-rise {
    0% {
        transform: translateY(0) scale(0.6);
        opacity: 0;
    }
    25% {
        opacity: 0.8;
    }
    100% {
        transform: translateY(-260%) translateX(14%) scale(1.8);
        opacity: 0;
    }
}
.st-label {
    position: absolute;
    top: 28px;
    left: 28px;
    display: grid;
    gap: 4px;
    max-width: 44%;
}
.st-label b {
    font-size: clamp(44px, 7vw, 96px);
    font-weight: 900;
    line-height: 0.9;
}
.st-label span {
    font-size: 13px;
    color: #f6f2e9cc;
}
.st-fire .st-label {
    color: #fffcf6;
}
.st-fire .st-label svg {
    color: var(--gold);
}
.st-label-right {
    left: auto;
    right: 28px;
    justify-items: end;
    text-align: right;
}
.st-label-right svg {
    color: #c9d3dd;
}
.st-handle {
    position: absolute;
    top: 0;
    bottom: 0;
    left: var(--split);
    width: 0;
    outline: none;
}
.st-handle::before {
    content: '';
    position: absolute;
    top: 0;
    bottom: 0;
    left: -1.5px;
    width: 3px;
    background: var(--cream);
    box-shadow: 0 0 20px #ffb35caa;
}
.st-knob {
    position: absolute;
    top: 50%;
    left: 0;
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    border-radius: 50%;
    background: var(--gold);
    color: var(--night);
    transform: translate(-50%, -50%);
    box-shadow: 0 10px 30px #0008;
}
.st-handle:focus-visible .st-knob {
    outline: 3px solid var(--cream);
    outline-offset: 3px;
}
.st-foot {
    display: flex;
    justify-content: center;
    margin: 32px 0;
}
@media (max-width: 600px) {
    .st-label {
        top: 18px;
        left: 18px;
    }
    .st-label-right {
        left: auto;
        right: 18px;
    }
    .st-label span {
        display: none;
    }
}
@media (prefers-reduced-motion: reduce) {
    .st-flame,
    .st-flame::after,
    .st-heat,
    .st-haze,
    .st-puff {
        animation: none;
    }
    .st-puff {
        opacity: 0.5;
    }
}
</style>
