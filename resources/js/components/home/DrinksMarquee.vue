<script setup lang="ts">
import { Plus } from 'lucide-vue-next';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeProduct } from './types';

defineProps<{ products: HomeProduct[]; quantities: Record<number, number> }>();
const emit = defineEmits<{ add: [id: number] }>();

const ribbonA = ['Seriously smoky', 'Dangerously good', 'Charcoal kissed', 'Grilled to order'];
const ribbonB = ['Ice cold', 'Fire hot', 'Pass the rice', 'One more round'];
const tilt = (i: number) => [-5, 3, -2, 5, -4, 2, -3, 4][i % 8];
</script>

<template>
    <section class="drinks" data-anim="drinks" aria-labelledby="drinks-title">
        <div class="dm-ribbons" aria-hidden="true">
            <div class="dm-ribbon dm-a ticker" data-anim="ribbon">
                <div class="ticker-track">
                    <div v-for="n in 2" :key="n" class="ticker-run">
                        <span v-for="w in ribbonA" :key="w">{{ w }}<i>✦</i></span>
                    </div>
                </div>
            </div>
            <div class="dm-ribbon dm-b ticker" data-anim="ribbon" data-direction="reverse">
                <div class="ticker-track">
                    <div v-for="n in 2" :key="n" class="ticker-run">
                        <span v-for="w in ribbonB" :key="w">{{ w }}<i>✦</i></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="dm-head">
            <p class="eyebrow">08 / Best with</p>
            <h2 id="drinks-title" class="display dm-title" data-anim="title">
                SERIOUSLY SMOKY.<br /><span class="dm-outline">DANGEROUSLY GOOD.</span>
            </h2>
        </div>

        <ol class="dm-cards" data-anim="drink-cards">
            <li
                v-for="(p, i) in products"
                :key="p.id"
                class="dm-card"
                :class="{ 'is-out': p.soldOut }"
                :style="{ '--tilt': `${tilt(i)}deg` }"
                data-anim="drink-card"
            >
                <span class="dm-num display">{{ String(i + 1).padStart(2, '0') }}</span>
                <DishPlate class="dm-plate" :name="p.name" :src="p.visual" :cutout="p.cutout" />
                <p class="dm-name">{{ displayName(p.name) }}</p>
                <p class="dm-cat">{{ p.category }}</p>
                <div class="dm-foot">
                    <b class="dm-price">{{ peso(p.price) }}</b>
                    <button
                        type="button"
                        class="dm-add"
                        :disabled="p.soldOut"
                        :aria-label="p.soldOut ? `${displayName(p.name)} is sold out` : `Add ${displayName(p.name)}`"
                        @click="emit('add', p.id)"
                    >
                        <span v-if="quantities[p.id]" class="dm-qty">{{ quantities[p.id] }}</span>
                        <Plus v-else :size="18" aria-hidden="true" />
                    </button>
                </div>
                <span v-if="p.soldOut" class="dm-badge">Sold out</span>
                <span v-else-if="p.lowStock" class="dm-badge is-low">Almost gone</span>
            </li>
        </ol>
    </section>
</template>

<style scoped>
.drinks {
    position: relative;
    padding: 0 0 clamp(72px, 9vw, 120px);
    background:
        radial-gradient(60% 60% at 80% 20%, #ffb35c55, transparent 70%),
        linear-gradient(160deg, var(--orange), var(--grill) 55%, var(--rust));
    color: var(--cream);
    overflow: hidden;
}
.dm-ribbons {
    position: relative;
    height: 170px;
}
.dm-ribbon {
    position: absolute;
    left: -10%;
    right: -10%;
    padding: 14px 0;
    font-family: var(--display);
    font-weight: 900;
    font-size: clamp(26px, 3.4vw, 40px);
    text-transform: uppercase;
    letter-spacing: 0.02em;
    box-shadow: 0 14px 30px -14px #00000080;
}
.dm-a {
    top: 44px;
    background: var(--night);
    color: var(--cream);
    transform: rotate(-3deg);
    z-index: 1;
}
.dm-b {
    top: 54px;
    background: var(--gold);
    color: var(--night);
    transform: rotate(2.5deg);
}
.dm-b :deep(i) {
    color: var(--grill);
}
.dm-head {
    max-width: 1200px;
    margin: 0 auto;
    padding: 24px 20px 0;
}
.dm-head .eyebrow {
    color: #fffcf6cc;
}
.dm-title {
    margin: 10px 0 0;
    font-size: clamp(44px, 8.4vw, 120px);
    line-height: 0.92;
}
.dm-outline {
    color: transparent;
    -webkit-text-stroke: 2px var(--cream);
}
.dm-cards {
    display: flex;
    gap: 20px;
    margin: 40px 0 0;
    padding: 24px max(20px, calc((100vw - 1200px) / 2)) 30px;
    list-style: none;
    overflow-x: auto;
    scroll-snap-type: x mandatory;
    scrollbar-width: none;
}
.dm-cards::-webkit-scrollbar {
    display: none;
}
.dm-card {
    position: relative;
    flex: none;
    display: grid;
    gap: 6px;
    width: 230px;
    padding: 18px;
    border-radius: 24px;
    background: var(--card);
    color: var(--ink);
    scroll-snap-align: center;
    transform: rotate(var(--tilt));
    /* Scroll drift set by the animator on the list; stacks on top of the tilt */
    translate: calc(var(--drift-x, 0px) * var(--k, 1)) 0;
    rotate: calc(var(--drift-r, 0deg) * var(--k, 1));
    box-shadow: 0 30px 40px -24px #4a160599;
    transition: transform 0.35s cubic-bezier(0.3, 1.5, 0.5, 1);
}
.dm-card:nth-child(even) {
    --k: 1.15;
}
.dm-card:nth-child(3n) {
    --k: 0.85;
}
.dm-card:hover,
.dm-card:focus-within {
    transform: rotate(0deg) translateY(-8px);
}
.dm-card.is-out {
    filter: grayscale(0.7);
}
.dm-num {
    position: absolute;
    top: 10px;
    left: 16px;
    z-index: 1;
    font-size: 42px;
    line-height: 1;
    color: var(--grill);
}
.dm-plate {
    width: 150px;
    height: 150px;
    justify-self: center;
    margin: 18px 0 6px;
}
.dm-name {
    margin: 0;
    font-size: 15px;
    font-weight: 800;
    line-height: 1.25;
    text-transform: uppercase;
}
.dm-cat {
    margin: 0;
    font-size: 12px;
    color: #24231e80;
}
.dm-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: 8px;
}
.dm-price {
    font-family: var(--display);
    font-size: 24px;
    font-weight: 900;
    color: var(--rust);
}
.dm-add {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border: 0;
    border-radius: 50%;
    background: var(--orange);
    color: #fffcf6;
    cursor: pointer;
    transition: transform 0.2s;
}
.dm-add:hover:not(:disabled) {
    transform: scale(1.1) rotate(90deg);
}
.dm-add:disabled {
    background: var(--line);
    color: var(--muted);
    cursor: not-allowed;
}
.dm-qty {
    font-weight: 800;
}
.dm-badge {
    position: absolute;
    top: 16px;
    right: 14px;
    padding: 4px 9px;
    border-radius: 999px;
    background: var(--ink);
    color: var(--cream);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}
.dm-badge.is-low {
    background: var(--gold);
    color: var(--night);
}
</style>
