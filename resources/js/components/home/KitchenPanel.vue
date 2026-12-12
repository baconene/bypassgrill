<script setup lang="ts">
import { ArrowDown, Plus } from 'lucide-vue-next';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeProduct } from './types';

defineProps<{ dishes: HomeProduct[]; quantities: Record<number, number> }>();
const emit = defineEmits<{ add: [id: number]; menu: [] }>();
const embers = Array.from({ length: 18 }, (_, i) => ({
    left: `${(i * 53) % 100}%`,
    size: `${3 + (i % 4)}px`,
    delay: `${(i * 0.37) % 5}s`,
    duration: `${4 + (i % 5)}s`,
}));
</script>

<template>
    <section class="kp" aria-labelledby="kp-title" data-anim="kitchen">
        <div class="kp-panel">
            <div class="kp-bg" aria-hidden="true" data-anim="kitchen-bg">
                <div class="kp-smoke kp-smoke-a"></div>
                <div class="kp-smoke kp-smoke-b"></div>
                <div class="kp-embers" data-anim="embers">
                    <i
                        v-for="(e, i) in embers"
                        :key="i"
                        :style="{ left: e.left, width: e.size, height: e.size, animationDelay: e.delay, animationDuration: e.duration }"
                    ></i>
                </div>
            </div>
            <div class="kp-copy">
                <p class="eyebrow kp-eyebrow">— The kitchen</p>
                <h2 id="kp-title" class="display kp-title" data-anim="title">
                    REAL CHARCOAL.<br />SLOW SMOKE.<br /><span class="kp-gold">HONEST CUTS.</span>
                </h2>
                <p class="kp-sub">
                    Every rack, belly and skewer goes over live coals, not gas. We baste by hand, rest the meat and send it out
                    while it still crackles.
                </p>
                <button type="button" class="btn btn-ghost-light" @click="emit('menu')">Open the menu <ArrowDown :size="16" aria-hidden="true" /></button>
            </div>
            <ul class="kp-cards" data-anim="kitchen-cards">
                <li v-for="d in dishes" :key="d.id" class="kp-card" data-anim="kitchen-card">
                    <span class="kp-card-img"><DishPlate :name="displayName(d.name)" :src="d.visual" :cutout="d.cutout" /></span>
                    <b class="kp-card-name">{{ displayName(d.name) }}</b>
                    <span class="kp-card-foot">
                        <span class="kp-card-price">{{ peso(d.price) }}</span>
                        <button
                            type="button"
                            class="kp-add"
                            :disabled="d.soldOut"
                            :aria-label="`Add ${displayName(d.name)}`"
                            @click="emit('add', d.id)"
                        >
                            <Plus :size="16" />
                            <span v-if="quantities[d.id]" class="kp-add-n">{{ quantities[d.id] }}</span>
                        </button>
                    </span>
                </li>
            </ul>
        </div>
    </section>
</template>

<style scoped>
.kp {
    padding: 8px 12px 56px;
    background: var(--cream);
}
.kp-panel {
    position: relative;
    overflow: hidden;
    padding: 40px 20px 24px;
    border-radius: 28px;
    background: var(--night);
    color: var(--cream);
    isolation: isolate;
}
.kp-bg {
    position: absolute;
    inset: 0;
    z-index: -1;
    background:
        radial-gradient(60% 70% at 85% 100%, #ef5b2a73 0%, transparent 60%),
        radial-gradient(50% 50% at 70% 85%, #ffb35c40 0%, transparent 60%),
        radial-gradient(70% 60% at 0% 0%, #2a1408 0%, transparent 70%),
        linear-gradient(160deg, #171612, #0d0c0a 60%, #1d0f08);
}
.kp-smoke {
    position: absolute;
    width: 70%;
    aspect-ratio: 1;
    border-radius: 50%;
    background: radial-gradient(closest-side, #d8cfc014, transparent 70%);
    filter: blur(10px);
}
.kp-smoke-a {
    right: -10%;
    top: -20%;
}
.kp-smoke-b {
    left: 20%;
    bottom: -40%;
}
.kp-embers i {
    position: absolute;
    bottom: -10px;
    border-radius: 50%;
    background: var(--ember);
    box-shadow: 0 0 10px 2px #ff8a4c99;
    animation: kp-rise linear infinite;
    opacity: 0;
}
@keyframes kp-rise {
    0% {
        transform: translate(0, 0);
        opacity: 0;
    }
    15% {
        opacity: 1;
    }
    100% {
        transform: translate(20px, -420px);
        opacity: 0;
    }
}
.kp-eyebrow {
    color: var(--amber);
}
.kp-title {
    margin: 12px 0 14px;
    font-size: clamp(44px, 12vw, 92px);
}
.kp-gold {
    color: var(--gold);
}
.kp-sub {
    max-width: 46ch;
    margin: 0 0 20px;
    font-size: 15px;
    line-height: 1.6;
    color: #f6f2e9b3;
}
.kp-cards {
    display: flex;
    gap: 12px;
    margin: 32px -20px 0;
    padding: 0 20px 8px;
    overflow-x: auto;
    list-style: none;
    scroll-snap-type: x mandatory;
    scrollbar-width: none;
}
.kp-card {
    display: grid;
    gap: 10px;
    flex: none;
    width: 190px;
    padding: 14px;
    border-radius: 20px;
    background: #f6f2e90d;
    border: 1px solid #f6f2e91a;
    backdrop-filter: blur(6px);
    scroll-snap-align: start;
    transition:
        transform 0.25s ease,
        background-color 0.25s ease;
}
.kp-card:hover {
    transform: translateY(-6px);
    background: #f6f2e91a;
}
.kp-card-img {
    width: 78%;
    justify-self: center;
}
.kp-card-name {
    font-family: var(--display);
    font-weight: 900;
    font-size: 18px;
    line-height: 1;
    text-transform: uppercase;
}
.kp-card-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
}
.kp-card-price {
    font-weight: 800;
    color: var(--gold);
}
.kp-add {
    position: relative;
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: 50%;
    background: var(--orange);
    color: #fffcf6;
    cursor: pointer;
}
.kp-add:disabled {
    opacity: 0.4;
    cursor: not-allowed;
}
.kp-add-n {
    position: absolute;
    top: -4px;
    right: -4px;
    min-width: 20px;
    height: 20px;
    padding: 0 5px;
    border-radius: 999px;
    background: var(--gold);
    color: var(--night);
    font-size: 11px;
    font-weight: 800;
    line-height: 20px;
}
@media (min-width: 900px) {
    .kp {
        padding: 16px 28px 90px;
    }
    .kp-panel {
        display: grid;
        grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.2fr);
        align-items: end;
        gap: 40px;
        min-height: 560px;
        padding: 64px;
        border-radius: 36px;
    }
    .kp-cards {
        display: grid;
        /* six dishes: a full 3 × 2 grid with no orphan */
        grid-template-columns: repeat(3, minmax(0, 1fr));
        margin: 0;
        padding: 0;
        overflow: visible;
    }
    .kp-card {
        width: auto;
    }
}
</style>
