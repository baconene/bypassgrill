<script setup lang="ts">
import { ArrowUpRight, Flame, Moon, Sun, Users, Wallet } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeAd, HomeProduct } from './types';

const props = defineProps<{ banners: HomeAd[]; promos: HomeAd[]; specials: HomeProduct[] }>();
const emit = defineEmits<{ add: [id: number]; book: [] }>();

const special = computed(() => props.specials[0] ?? null);
const sides = computed(() => props.specials.slice(1, 3));

const tones = [
    'linear-gradient(150deg, #ef5b2a, #ad3b19)',
    'linear-gradient(150deg, #2a2620, #0d0c0a)',
    'linear-gradient(150deg, #f2c230, #ff8a4c)',
    'linear-gradient(150deg, #ad3b19, #3a1a0c)',
];
const icons = [Users, Moon, Sun, Wallet];
const fallback: HomeAd[] = [
    { title: 'Family Feast', body: 'Big platters, bigger rice. Bring everyone and let the grill do the talking.', badge_text: 'Weekends' },
    { title: 'Barkada Night', body: 'Skewers by the dozen and drinks on ice. Made for long tables and loud stories.', badge_text: 'Fri – Sat' },
    { title: 'Sunday Slow Smoke', body: 'Low fire, long cook. Ribs that fall off the bone after a lazy afternoon.', badge_text: 'Sundays' },
    { title: 'Payday Platter', body: "You earned it. Pile up the liempo, the jerk chicken and the monster ribs.", badge_text: '15th & 30th' },
];
const moods = computed(() => {
    const ads = [...props.promos, ...props.banners].filter((a) => a.title?.trim());

    return (ads.length >= 2 ? ads : fallback).slice(0, 4).map((ad, i) => ({
        ...ad,
        bg: ad.bg_color && /^#[0-9a-f]{3,8}$/i.test(ad.bg_color) ? `linear-gradient(150deg, ${ad.bg_color}, #0d0c0a)` : tones[i % tones.length],
        light: !ad.bg_color && i % tones.length === 2,
        icon: icons[i % icons.length],
    }));
});

const open = ref(0);
</script>

<template>
    <section class="moods" data-anim="moods" aria-labelledby="moods-title">
        <div class="mc-wrap">
            <!-- Today's special -->
            <article v-if="special" class="mc-special" data-anim="special">
                <div class="mc-special-copy">
                    <p class="eyebrow"><Flame :size="14" aria-hidden="true" /> Today's special</p>
                    <h3 class="display mc-special-name">{{ displayName(special.name) }}</h3>
                    <p v-if="special.description" class="mc-special-desc">{{ special.description }}</p>
                    <div class="mc-special-foot">
                        <b class="mc-special-price display">{{ peso(special.price) }}</b>
                        <button type="button" class="btn btn-gold" :disabled="special.soldOut" @click="emit('add', special.id)">
                            {{ special.soldOut ? 'Sold out today' : 'Add to my table' }}
                        </button>
                    </div>
                </div>
                <DishPlate class="mc-special-plate" :name="special.name" :src="special.visual" :cutout="special.cutout" data-anim="special-plate" />
                <span class="mc-sticker" aria-hidden="true">Chef's<br />pick</span>
            </article>

            <div v-if="sides.length" class="mc-sides">
                <button v-for="p in sides" :key="p.id" type="button" class="mc-side" :disabled="p.soldOut" @click="emit('add', p.id)">
                    <DishPlate class="mc-side-plate" :name="p.name" :src="p.visual" :cutout="p.cutout" />
                    <span class="mc-side-copy">
                        <b>{{ displayName(p.name) }}</b>
                        <span>{{ p.soldOut ? 'Sold out' : peso(p.price) }}</span>
                    </span>
                    <span class="mc-side-add" aria-hidden="true">+</span>
                    <span class="sr-only">{{ p.soldOut ? '' : 'Add to my table' }}</span>
                </button>
            </div>

            <!-- Moods -->
            <div class="mc-head">
                <p class="eyebrow">09 / Pick a vibe</p>
                <h2 id="moods-title" class="display mc-title" data-anim="title">EVERY NIGHT<br />HAS A <span class="serif-em">mood.</span></h2>
            </div>

            <div class="mc-cards" data-anim="mood-cards">
                <article
                    v-for="(m, i) in moods"
                    :key="m.id ?? m.title"
                    class="mc-card"
                    :class="{ 'is-open': open === i, 'is-light': m.light }"
                    :style="{ background: m.bg }"
                    data-anim="mood-card"
                    @mouseenter="open = i"
                >
                    <button type="button" class="mc-card-hit" :aria-expanded="open === i" :aria-label="m.title" @click="open = i" @focus="open = i"></button>
                    <span class="mc-num display" aria-hidden="true">{{ String(i + 1).padStart(2, '0') }}</span>
                    <component :is="m.icon" class="mc-icon" :size="26" aria-hidden="true" />
                    <span v-if="m.badge_text" class="mc-badge">{{ m.badge_text }}</span>
                    <h3 class="display mc-card-title">{{ m.title }}</h3>
                    <p v-if="m.body" class="mc-card-body">{{ m.body }}</p>
                    <button type="button" class="mc-card-cta" :tabindex="open === i ? 0 : -1" @click="emit('book')">
                        Book this night <ArrowUpRight :size="16" aria-hidden="true" />
                    </button>
                </article>
            </div>
        </div>
    </section>
</template>

<style scoped>
.moods {
    padding: clamp(72px, 10vw, 128px) 20px;
    background: var(--cream);
    color: var(--ink);
    overflow: hidden;
}
.mc-wrap {
    max-width: 1200px;
    margin: 0 auto;
}
.mc-special {
    position: relative;
    display: grid;
    gap: 24px;
    padding: clamp(26px, 4vw, 48px);
    border-radius: 32px;
    background:
        radial-gradient(60% 80% at 85% 40%, #ef5b2a55, transparent 70%),
        var(--night);
    color: var(--cream);
    overflow: hidden;
}
@media (min-width: 860px) {
    .mc-special {
        grid-template-columns: 1.1fr 0.9fr;
        align-items: center;
    }
}
.mc-special .eyebrow {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--amber);
}
.mc-special-name {
    margin: 10px 0 12px;
    font-size: clamp(40px, 6.4vw, 88px);
    line-height: 0.92;
}
.mc-special-desc {
    max-width: 44ch;
    margin: 0;
    color: #f6f2e9b3;
    line-height: 1.6;
}
.mc-special-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 18px;
    margin-top: 24px;
}
.mc-special-price {
    font-size: 40px;
    font-weight: 900;
    color: var(--gold);
}
.mc-special-plate {
    width: min(380px, 78vw);
    justify-self: center;
    box-shadow: 0 40px 60px -30px #000;
}
.mc-sticker {
    position: absolute;
    top: 22px;
    right: 22px;
    display: grid;
    place-items: center;
    width: 86px;
    height: 86px;
    border-radius: 50%;
    background: var(--gold);
    color: var(--night);
    font-size: 12px;
    font-weight: 900;
    line-height: 1.05;
    letter-spacing: 0.06em;
    text-align: center;
    text-transform: uppercase;
    transform: rotate(12deg);
}
.mc-sides {
    display: grid;
    gap: 14px;
    margin-top: 14px;
}
@media (min-width: 700px) {
    .mc-sides {
        grid-template-columns: 1fr 1fr;
    }
}
.mc-side {
    position: relative;
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 14px 18px 14px 14px;
    border: 1.5px solid var(--line);
    border-radius: 22px;
    background: var(--card);
    color: var(--ink);
    font: inherit;
    text-align: left;
    cursor: pointer;
    transition:
        border-color 0.2s,
        transform 0.2s;
}
.mc-side:hover:not(:disabled) {
    border-color: var(--grill);
    transform: translateY(-3px);
}
.mc-side:disabled {
    opacity: 0.55;
    cursor: not-allowed;
}
.mc-side-plate {
    flex: none;
    width: 72px;
}
.mc-side-copy {
    display: grid;
    gap: 2px;
    flex: 1;
    min-width: 0;
}
.mc-side-copy b {
    font-size: 15px;
    text-transform: uppercase;
}
.mc-side-copy span {
    font-weight: 700;
    color: var(--rust);
}
.mc-side-add {
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--orange);
    color: #fffcf6;
    font-size: 22px;
    font-weight: 700;
}
.mc-head {
    margin: clamp(64px, 9vw, 110px) 0 28px;
}
.mc-head .eyebrow {
    color: var(--rust);
}
.mc-title {
    margin: 10px 0 0;
    font-size: clamp(48px, 8.6vw, 120px);
    line-height: 0.9;
}
.mc-title .serif-em {
    color: var(--grill);
    text-transform: none;
}
.mc-cards {
    display: grid;
    gap: 12px;
}
@media (min-width: 900px) {
    .mc-cards {
        display: flex;
        height: 440px;
    }
}
.mc-card {
    position: relative;
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    gap: 10px;
    min-height: 220px;
    padding: 76px 26px 26px;
    border-radius: 28px;
    color: var(--cream);
    overflow: hidden;
    transition:
        flex-grow 0.6s cubic-bezier(0.6, 0, 0.2, 1),
        translate 0.35s cubic-bezier(0.3, 1.5, 0.5, 1),
        box-shadow 0.35s ease;
}
@media (hover: hover) and (prefers-reduced-motion: no-preference) {
    .mc-card:hover {
        translate: 0 -10px;
        box-shadow: 0 30px 40px -24px #0d0c0acc;
    }
}
@media (min-width: 900px) {
    .mc-card {
        flex: 1 1 0;
        min-width: 0;
    }
    .mc-card.is-open {
        flex-grow: 2.6;
    }
    .mc-card:not(.is-open) .mc-card-body,
    .mc-card:not(.is-open) .mc-card-cta {
        opacity: 0;
        transform: translateY(10px);
        pointer-events: none;
    }
}
.mc-card.is-light {
    color: var(--night);
}
.mc-card-hit {
    position: absolute;
    inset: 0;
    border: 0;
    background: transparent;
    cursor: pointer;
    border-radius: inherit;
}
.mc-num {
    position: absolute;
    top: 18px;
    right: 22px;
    font-size: 64px;
    line-height: 1;
    opacity: 0.18;
}
.mc-icon {
    position: absolute;
    top: 26px;
    left: 26px;
    opacity: 0.85;
}
.mc-badge {
    align-self: flex-start;
    padding: 5px 11px;
    border-radius: 999px;
    background: #fffcf624;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
}
.mc-card.is-light .mc-badge {
    background: #0d0c0a1f;
}
.mc-card-title {
    margin: 0;
    font-size: clamp(30px, 3vw, 44px);
    line-height: 0.95;
    overflow-wrap: anywhere;
}
@media (min-width: 900px) {
    .mc-card:not(.is-open) .mc-card-title {
        font-size: clamp(22px, 2vw, 30px);
    }
}
.mc-card-body {
    max-width: 36ch;
    margin: 0;
    font-size: 14px;
    line-height: 1.55;
    opacity: 0.85;
    transition:
        opacity 0.4s 0.15s,
        transform 0.4s 0.15s;
}
.mc-card-cta {
    position: relative;
    z-index: 1;
    align-self: flex-start;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    min-height: 44px;
    padding: 0 18px;
    border: 1.5px solid currentColor;
    border-radius: 999px;
    background: transparent;
    color: inherit;
    font: inherit;
    font-size: 14px;
    font-weight: 800;
    cursor: pointer;
    transition:
        opacity 0.4s 0.2s,
        transform 0.4s 0.2s,
        background 0.2s;
}
.mc-card-cta:hover {
    background: #fffcf624;
}
</style>
