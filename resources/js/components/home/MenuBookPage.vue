<script setup lang="ts">
import { Flame, Plus } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeCategory, HomeProduct } from './types';

export type BookPage =
    | { kind: 'blank' }
    | { kind: 'cover' }
    | { kind: 'photo'; category: HomeCategory; number: number }
    | { kind: 'list'; category: HomeCategory; number: number }
    /** Phones: the photo and the list of one category on a single page */
    | { kind: 'chapter'; category: HomeCategory; number: number }
    | { kind: 'starter'; dishes: HomeProduct[]; number: number }
    | { kind: 'thanks'; number: number };

const props = defineProps<{ page: BookPage; quantities: Record<number, number>; side: 'left' | 'right' }>();
const emit = defineEmits<{ add: [id: number]; addMany: [ids: number[]]; book: [] }>();

const photo = computed(() => {
    if (props.page.kind !== 'photo' && props.page.kind !== 'chapter') {
        return null;
    }

    return props.page.category.products.find((p) => p.visual && !p.cutout) ?? props.page.category.products.find((p) => p.visual) ?? null;
});
const failed = ref(false);
const starterTotal = computed(() => (props.page.kind === 'starter' ? props.page.dishes.reduce((s, p) => s + p.price, 0) : 0));
</script>

<template>
    <div class="bp" :class="[`is-${page.kind}`, `is-${side}`]">
        <template v-if="page.kind === 'cover'">
            <div class="bp-cover">
                <p class="eyebrow">Est. over live coals</p>
                <p class="bp-cover-mark display"><span>BYPASS</span><Flame :size="38" aria-hidden="true" /><span class="hot">GRILL</span></p>
                <p class="bp-cover-title serif-em">The Menu</p>
                <p class="bp-cover-hint">Turn the page →</p>
            </div>
        </template>

        <template v-else-if="page.kind === 'photo'">
            <img v-if="photo && !failed" :src="photo.visual!" :alt="displayName(photo.name)" :class="{ 'is-cutout': photo.cutout }" @error="failed = true" />
            <span class="bp-photo-shade" aria-hidden="true"></span>
            <div class="bp-photo-copy">
                <p class="eyebrow">Chapter {{ String(page.number).padStart(2, '0') }}</p>
                <p class="display bp-photo-title">{{ page.category.name }}</p>
                <p class="bp-photo-sub">{{ page.category.products.length }} {{ page.category.products.length === 1 ? 'dish' : 'dishes' }} off the grill</p>
            </div>
        </template>

        <template v-else-if="page.kind === 'list' || page.kind === 'chapter'">
            <div v-if="page.kind === 'chapter'" class="bp-banner">
                <img v-if="photo && !failed" :src="photo.visual!" :alt="displayName(photo.name)" :class="{ 'is-cutout': photo.cutout }" @error="failed = true" />
                <span class="bp-photo-shade" aria-hidden="true"></span>
                <div class="bp-photo-copy">
                    <p class="eyebrow">Chapter {{ String(page.number).padStart(2, '0') }}</p>
                    <h3 class="display bp-photo-title">{{ page.category.name }}</h3>
                </div>
            </div>
            <div class="bp-list">
                <template v-if="page.kind === 'list'">
                    <p class="eyebrow bp-kicker">— {{ page.category.name }}</p>
                    <h3 class="display bp-list-title">{{ page.category.name }}</h3>
                </template>
                <p v-else class="bp-chapter-sub">
                    {{ page.category.products.length }} {{ page.category.products.length === 1 ? 'dish' : 'dishes' }} off the grill
                </p>
                <ul>
                    <li v-for="p in page.category.products.slice(0, 9)" :key="p.id" :class="{ 'is-out': p.soldOut }">
                        <span class="bp-item">
                            <b>{{ displayName(p.name) }}</b>
                            <span class="bp-dots" aria-hidden="true"></span>
                            <span class="bp-price">{{ peso(p.price) }}</span>
                        </span>
                        <span v-if="p.description" class="bp-desc">{{ p.description }}</span>
                        <button
                            type="button"
                            class="bp-add"
                            :disabled="p.soldOut"
                            :aria-label="`Add ${displayName(p.name)}`"
                            @click="emit('add', p.id)"
                        >
                            <Plus :size="14" aria-hidden="true" />{{ p.soldOut ? 'Sold out' : quantities[p.id] ? `${quantities[p.id]} on table` : 'Add' }}
                        </button>
                    </li>
                </ul>
                <p v-if="page.category.products.length > 9" class="bp-more">+ {{ page.category.products.length - 9 }} more in “Set your own table”</p>
            </div>
            <span class="bp-num">{{ page.number }}</span>
        </template>

        <template v-else-if="page.kind === 'starter'">
            <div class="bp-list bp-starter">
                <p class="eyebrow bp-kicker">— Can't decide?</p>
                <h3 class="display bp-list-title">THE <span class="hot">FIRE</span> STARTER</h3>
                <ul>
                    <li v-for="p in page.dishes" :key="p.id">
                        <span class="bp-item">
                            <b>{{ displayName(p.name) }}</b>
                            <span class="bp-dots" aria-hidden="true"></span>
                            <span class="bp-price">{{ peso(p.price) }}</span>
                        </span>
                    </li>
                </ul>
                <div class="bp-starter-plates" aria-hidden="true">
                    <DishPlate v-for="(p, i) in page.dishes" :key="p.id" :name="p.name" :src="p.visual" :cutout="p.cutout" :style="{ '--r': `${(i - 1) * 8}deg` }" />
                </div>
                <p class="bp-starter-total display">{{ peso(starterTotal) }}</p>
                <button type="button" class="btn btn-fire" @click="emit('addMany', page.dishes.filter((d) => !d.soldOut).map((d) => d.id))">
                    Add all to my table
                </button>
            </div>
            <span class="bp-num">{{ page.number }}</span>
        </template>

        <template v-else-if="page.kind === 'thanks'">
            <div class="bp-thanks">
                <p class="display bp-thanks-word">SALAMAT!</p>
                <p class="bp-cover-mark display is-small"><span>BYPASS</span><Flame :size="22" aria-hidden="true" /><span class="hot">GRILL</span></p>
                <p class="bp-thanks-copy">
                    Thanks for reading all the way to the back. The grill is lit, the rice is hot and there's a seat with your name on it.
                </p>
                <button type="button" class="btn btn-gold" @click="emit('book')">Book a table</button>
            </div>
            <span class="bp-num">{{ page.number }}</span>
        </template>
    </div>
</template>

<style scoped>
.bp {
    position: absolute;
    inset: 0;
    overflow: hidden;
    background:
        radial-gradient(120% 90% at 50% 0%, #fffcf6 0%, transparent 60%),
        linear-gradient(180deg, #f3ead9, #ecdfc8);
    color: var(--ink);
}
.bp.is-blank {
    display: none;
}
.bp.is-left {
    border-radius: 14px 4px 4px 14px;
    box-shadow: inset -24px 0 30px -24px #5a352166;
}
.bp.is-right {
    border-radius: 4px 14px 14px 4px;
    box-shadow: inset 24px 0 30px -24px #5a352166;
}
.bp-num {
    position: absolute;
    bottom: 12px;
    font-size: 11px;
    font-weight: 700;
    color: #5a352199;
}
.is-left .bp-num {
    left: 18px;
}
.is-right .bp-num {
    right: 18px;
}

/* Cover */
.bp.is-cover {
    background:
        radial-gradient(70% 50% at 50% 30%, #ad3b1940, transparent 70%),
        linear-gradient(160deg, #2a1408, #0d0c0a 70%);
    color: var(--cream);
    box-shadow:
        inset 8px 0 0 #00000066,
        inset 12px 0 18px -6px #000000aa;
}
.bp-cover {
    position: absolute;
    inset: 8%;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: 10px;
    border: 1.5px solid #f2c23066;
    border-radius: 6px;
    text-align: center;
}
.bp-cover .eyebrow {
    color: var(--amber);
}
.bp-cover-mark {
    display: flex;
    align-items: center;
    gap: 4px;
    margin: 0;
    font-size: clamp(34px, 5vw, 64px);
}
.bp-cover-mark svg {
    color: var(--orange);
}
.bp-cover-mark.is-small {
    font-size: 26px;
    color: var(--ink);
}
.bp-cover-title {
    margin: 0;
    font-size: clamp(26px, 3vw, 40px);
    color: var(--gold);
}
.bp-cover-hint {
    margin: 18px 0 0;
    font-size: 11px;
    letter-spacing: 0.2em;
    text-transform: uppercase;
    color: #f6f2e980;
}

/* Photo page */
.bp.is-photo {
    background:
        radial-gradient(70% 60% at 50% 35%, #ffb35c55, transparent 70%),
        linear-gradient(160deg, #ad3b19, #2a1408 75%);
    color: var(--cream);
}
.bp.is-photo img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.bp.is-photo img.is-cutout {
    inset: 6% 6% 30%;
    width: 88%;
    height: 64%;
    object-fit: contain;
    filter: drop-shadow(0 24px 30px #000000aa);
}
.bp-photo-shade {
    position: absolute;
    inset: 0;
    background: linear-gradient(180deg, transparent 40%, #0d0c0ae6);
}
.bp-photo-copy {
    position: absolute;
    left: 24px;
    right: 24px;
    bottom: 24px;
}
.bp-photo-copy .eyebrow {
    color: var(--gold);
}
.bp-photo-title {
    margin: 8px 0 6px;
    font-size: clamp(38px, 4.4vw, 64px);
}
.bp-photo-sub {
    margin: 0;
    font-size: 13px;
    color: #f6f2e9b3;
}

/* Phone chapter page: photo banner over the list */
.bp-banner {
    position: relative;
    height: 230px;
    overflow: hidden;
    border-radius: 16px 16px 0 0;
    background:
        radial-gradient(70% 60% at 50% 35%, #ffb35c55, transparent 70%),
        linear-gradient(160deg, #ad3b19, #2a1408 75%);
    color: var(--cream);
}
.bp-banner img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
}
.bp-banner img.is-cutout {
    inset: 4% 22% 44%;
    width: 56%;
    height: 52%;
    object-fit: contain;
    filter: drop-shadow(0 18px 22px #000000aa);
}
.bp-banner .bp-photo-copy {
    left: 20px;
    right: 20px;
    bottom: 16px;
}
.bp-banner .bp-photo-title {
    margin: 4px 0 0;
    font-size: 40px;
}
.bp-chapter-sub {
    margin: 0 0 14px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--rust);
}

/* List pages */
.bp-list {
    position: absolute;
    inset: 0;
    padding: 28px 26px 36px;
    overflow: auto;
    scrollbar-width: thin;
}
.bp-kicker {
    color: var(--rust);
}
.bp-list-title {
    margin: 6px 0 14px;
    font-size: clamp(30px, 3.2vw, 46px);
    color: var(--grill);
}
.bp-list ul {
    display: grid;
    gap: 10px;
    margin: 0;
    padding: 0;
    list-style: none;
}
.bp-list li {
    display: grid;
    gap: 3px;
}
.bp-list li.is-out {
    opacity: 0.55;
}
.bp-item {
    display: flex;
    align-items: baseline;
    gap: 6px;
    font-size: 14px;
}
.bp-item b {
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.02em;
}
.bp-dots {
    flex: 1;
    min-width: 16px;
    border-bottom: 1.5px dotted #5a352166;
    transform: translateY(-3px);
}
.bp-price {
    font-weight: 800;
    color: var(--rust);
    white-space: nowrap;
}
.bp-desc {
    font-size: 12px;
    line-height: 1.4;
    color: #24231e99;
}
.bp-add {
    justify-self: start;
    display: inline-flex;
    align-items: center;
    gap: 4px;
    min-height: 44px;
    min-width: 88px;
    justify-content: center;
    padding: 0 14px;
    border: 1.5px solid #c3441c55;
    border-radius: 999px;
    background: transparent;
    color: var(--grill);
    font-size: 11px;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    cursor: pointer;
}
.bp-add:hover:not(:disabled) {
    background: var(--grill);
    color: #fffcf6;
}
.bp-add:disabled {
    cursor: not-allowed;
}
.bp-more {
    margin: 14px 0 0;
    font-size: 12px;
    color: #24231e80;
}
.bp-starter-plates {
    display: flex;
    margin: 22px 0 4px;
}
.bp-starter-plates > * {
    width: 110px;
    margin-right: -18px;
    transform: rotate(var(--r));
    filter: drop-shadow(0 14px 16px #5a352155);
}
.bp-starter-total {
    margin: 16px 0 12px;
    font-size: 40px;
    color: var(--grill);
}
.bp-thanks {
    position: absolute;
    inset: 0;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: 12px;
    padding: 30px;
    text-align: center;
}
.bp-thanks-word {
    margin: 0;
    font-size: clamp(54px, 6vw, 88px);
    color: var(--grill);
}
.bp-thanks-copy {
    max-width: 32ch;
    margin: 0;
    font-size: 13.5px;
    line-height: 1.6;
    color: #24231eb3;
}
@media (max-width: 899px) {
    .bp {
        position: relative;
        inset: auto;
        min-height: 100%;
    }
    .bp.is-left,
    .bp.is-right {
        border-radius: 16px;
        box-shadow: 0 1px 0 #5a352126;
    }
    .bp.is-photo {
        min-height: 240px;
    }
    .bp-list,
    .bp-thanks {
        position: relative;
    }
    .bp-list {
        overflow: visible;
    }
    .bp.is-cover {
        min-height: 420px;
    }
}
</style>
