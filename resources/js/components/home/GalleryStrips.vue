<script setup lang="ts">
import { ref } from 'vue';
import { displayName } from './types';
import type { HomeProduct } from './types';

defineProps<{ dishes: HomeProduct[] }>();
const open = ref(0);
const failed = ref<Record<number, boolean>>({});
const tones = [
    'linear-gradient(160deg, #ad3b19, #2a1408)',
    'linear-gradient(160deg, #ef5b2a, #5a1d0a)',
    'linear-gradient(160deg, #24231e, #0d0c0a)',
    'linear-gradient(160deg, #c3441c, #171612)',
    'linear-gradient(160deg, #5a3521, #0d0c0a)',
    'linear-gradient(160deg, #ffb35c, #ad3b19)',
    'linear-gradient(160deg, #201e19, #ad3b19)',
];
</script>

<template>
    <section class="gs" aria-labelledby="gs-title" data-anim="gallery">
        <header class="gs-head">
            <p class="eyebrow gs-eyebrow">— Fire &amp; friends</p>
            <h2 id="gs-title" class="display gs-title" data-anim="title">DINING AT <span class="hot">BYPASS GRILL</span></h2>
            <p class="gs-sub">Long tables, loud laughs and a grill that never really cools down. Come hungry, leave smoky.</p>
        </header>
        <ul class="gs-strips">
            <li
                v-for="(d, i) in dishes"
                :key="d.id"
                class="gs-strip"
                :class="{ 'is-open': open === i }"
                :style="{ '--tone': tones[i % tones.length] }"
                data-anim="gallery-strip"
                @mouseenter="open = i"
            >
                <button type="button" class="gs-strip-btn" :aria-expanded="open === i" @focus="open = i" @click="open = i">
                    <img
                        v-if="d.visual && !d.cutout && !failed[d.id]"
                        :src="d.visual"
                        :alt="displayName(d.name)"
                        loading="lazy"
                        @error="failed = { ...failed, [d.id]: true }"
                    />
                    <span v-else class="gs-fallback" aria-hidden="true">
                        <img v-if="d.visual && d.cutout" :src="d.visual" alt="" loading="lazy" class="gs-cutout" />
                    </span>
                    <span class="gs-shade" aria-hidden="true"></span>
                    <span class="gs-label">
                        <span class="gs-num">{{ String(i + 1).padStart(2, '0') }}</span>
                        <span class="gs-name display">{{ displayName(d.name) }}</span>
                    </span>
                </button>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.gs {
    padding: 24px 0 64px;
    background: var(--cream);
}
.gs-head {
    padding: 0 20px;
    text-align: center;
}
.gs-eyebrow {
    color: var(--rust);
}
.gs-title {
    margin: 10px 0 10px;
    font-size: clamp(44px, 11vw, 110px);
    color: var(--ink);
}
.gs-sub {
    max-width: 50ch;
    margin: 0 auto 28px;
    font-size: 15px;
    line-height: 1.6;
    color: #24231e99;
}
.gs-strips {
    display: flex;
    gap: 10px;
    margin: 0;
    padding: 0 16px 8px;
    overflow-x: auto;
    list-style: none;
    scroll-snap-type: x mandatory;
    scrollbar-width: none;
}
.gs-strip {
    flex: none;
    width: 70vw;
    max-width: 320px;
    height: 420px;
    scroll-snap-align: center;
}
.gs-strip-btn {
    position: relative;
    display: block;
    width: 100%;
    height: 100%;
    padding: 0;
    overflow: hidden;
    border: 0;
    border-radius: 22px;
    background: var(--tone);
    cursor: pointer;
    text-align: left;
}
.gs-strip-btn > img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform 0.8s ease;
}
.gs-strip.is-open .gs-strip-btn > img {
    transform: scale(1.06);
}
.gs-fallback {
    position: absolute;
    inset: 0;
    background:
        radial-gradient(60% 40% at 50% 40%, #ffb35c33, transparent 70%),
        var(--tone);
}
.gs-cutout {
    position: absolute;
    left: 50%;
    top: 40%;
    width: 120%;
    max-width: 380px;
    transform: translate(-50%, -50%);
    filter: drop-shadow(0 20px 30px #000000aa);
}
.gs-shade {
    position: absolute;
    inset: 0;
    background: linear-gradient(180deg, transparent 45%, #0d0c0ae6);
}
.gs-label {
    position: absolute;
    left: 18px;
    right: 18px;
    bottom: 18px;
    display: grid;
    gap: 6px;
    color: var(--cream);
}
.gs-num {
    font-size: 12px;
    font-weight: 800;
    letter-spacing: 0.2em;
    color: var(--gold);
}
.gs-name {
    font-size: 30px;
}
@media (min-width: 900px) {
    .gs {
        padding: 40px 0 100px;
    }
    .gs-strips {
        gap: 12px;
        height: 560px;
        padding: 0 28px;
        overflow: visible;
    }
    .gs-strip {
        flex: 1 1 0;
        width: auto;
        max-width: none;
        height: 100%;
        min-width: 0;
        transition: flex-grow 0.7s cubic-bezier(0.65, 0, 0.25, 1);
    }
    .gs-strip.is-open {
        flex-grow: 4.2;
    }
    .gs-strip:not(.is-open) .gs-name {
        writing-mode: vertical-rl;
        transform: rotate(180deg);
        font-size: 24px;
        white-space: nowrap;
    }
    .gs-strip:not(.is-open) .gs-label {
        left: 50%;
        right: auto;
        transform: translateX(-50%);
        justify-items: center;
    }
    .gs-strip.is-open .gs-name {
        font-size: 48px;
    }
}
</style>
