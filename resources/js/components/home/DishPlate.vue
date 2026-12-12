<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { initials } from './types';

const props = withDefaults(defineProps<{ name: string; src?: string | null; cutout?: boolean; eager?: boolean; rim?: boolean }>(), {
    src: null,
    cutout: false,
    eager: false,
    rim: true,
});
const failed = ref(false);
watch(() => props.src, () => (failed.value = false));
const showImage = computed(() => !!props.src && !failed.value);
</script>

<template>
    <span class="dish-plate" :class="{ 'is-cutout': cutout && showImage, 'has-rim': rim, 'is-empty': !showImage }">
        <img
            v-if="showImage"
            :src="src!"
            :alt="name"
            :loading="eager ? 'eager' : 'lazy'"
            decoding="async"
            draggable="false"
            @error="failed = true"
        />
        <span v-else class="dish-plate-fallback" role="img" :aria-label="name">
            <span class="dish-plate-initials" aria-hidden="true">{{ initials(name) }}</span>
        </span>
    </span>
</template>

<style scoped>
.dish-plate {
    position: relative;
    display: block;
    aspect-ratio: 1;
    width: 100%;
    border-radius: 50%;
    overflow: hidden;
    background: radial-gradient(circle at 50% 45%, #fffcf6 0 58%, #ece4d5 60%, #d9cfbd 100%);
    box-shadow:
        0 18px 30px -14px #0d0c0acc,
        inset 0 -4px 10px #0d0c0a1f;
}
.dish-plate.has-rim::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: 50%;
    box-shadow: inset 0 0 0 3px #fffcf6cc, inset 0 0 0 6px #0d0c0a14;
    pointer-events: none;
}
.dish-plate img {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    object-fit: cover;
    user-select: none;
}
.dish-plate.is-cutout img {
    inset: 8%;
    width: 84%;
    height: 84%;
    object-fit: contain;
    filter: drop-shadow(0 8px 10px #0d0c0a66);
}
.dish-plate-fallback {
    position: absolute;
    inset: 9%;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background:
        radial-gradient(circle at 35% 30%, #ffb35c 0, transparent 38%),
        radial-gradient(circle at 70% 72%, #ad3b19 0, transparent 46%),
        radial-gradient(circle at 50% 50%, #ef5b2a 0, #8a2e12 75%);
    box-shadow: inset 0 0 0 4px #0d0c0a26, inset 0 -10px 22px #0d0c0a59;
}
.dish-plate-initials {
    font-family: var(--display, Impact, sans-serif);
    font-weight: 900;
    font-size: clamp(14px, 28cqw, 64px);
    letter-spacing: 0.02em;
    color: #fffcf6;
    text-shadow: 0 2px 6px #0d0c0a80;
}
.dish-plate { container-type: inline-size; }
</style>
