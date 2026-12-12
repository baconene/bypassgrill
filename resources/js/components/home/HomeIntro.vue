<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { gsap, motionOk } from './useHomeMotion';

const emit = defineEmits<{ done: [] }>();
const KEY = 'bypass.introSeen';
const show = ref(true);
const leaving = ref(false);
const root = ref<HTMLElement | null>(null);
// True while GSAP drives the exit; otherwise the CSS fade in `.is-leaving` does it
const animated = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let ctx: gsap.Context | null = null;
let tl: gsap.core.Timeline | null = null;
let handedOff = false;
let priorBackground: string | null = null;

/** The splash paints the page edge dark so overscroll matches; give it back afterwards */
function restoreBackground() {
    if (priorBackground !== null) {
        document.documentElement.style.backgroundColor = priorBackground;
        priorBackground = null;
    }
}

function markSeen() {
    try {
        sessionStorage.setItem(KEY, '1');
    } catch {
        // Private mode: the intro may show again, which is fine
    }
}

/** Let the hero start its entrance while the panel is still lifting away */
function handOff() {
    if (handedOff) {
        return;
    }

    handedOff = true;
    markSeen();
    emit('done');
}
function close() {
    show.value = false;
    restoreBackground();
    handOff();
}

function finish() {
    if (!show.value || leaving.value) {
        return;
    }

    leaving.value = true;
    clearTimeout(timer);
    window.removeEventListener('keydown', finish);

    if (tl) {
        // Skip straight to the exit (or let it carry on if it is already there)
        if (tl.time() < tl.labels.exit) {
            tl.seek('exit');
            handOff();
        }

        tl.play();

        return;
    }

    markSeen();
    timer = setTimeout(close, 450);
}

/** The splash runs itself; this lets the page skip it too */
defineExpose({ finish });

function build(el: HTMLElement) {
    const q = gsap.utils.selector(el);

    ctx = gsap.context(() => {
        tl = gsap.timeline({ onComplete: close });
        tl.from(q('.intro-glow'), { opacity: 0, scale: 0.6, duration: 0.9, ease: 'power2.out' }, 0)
            // Flame catches: pops up, then flickers
            .from(q('.intro-flame'), { opacity: 0, scale: 0.2, y: 24, duration: 0.55, ease: 'back.out(2.2)', transformOrigin: '50% 100%' }, 0.05)
            .to(
                q('.intro-flame'),
                { scaleY: 1.08, scaleX: 0.95, duration: 0.11, ease: 'sine.inOut', yoyo: true, repeat: 9, transformOrigin: '50% 100%' },
                0.45,
            )
            // Wordmark letters rise out of the line
            .from(q('.intro-letter'), { yPercent: 115, opacity: 0, duration: 0.6, ease: 'power4.out', stagger: 0.045 }, 0.25)
            .from(q('.intro-tag'), { opacity: 0, y: 12, duration: 0.45, ease: 'power2.out' }, 0.85)
            .from(q('.intro-skip'), { opacity: 0, duration: 0.4 }, 0.9)
            // Short hold, then the whole panel wipes up and the hero takes over
            .addLabel('exit', 1.7)
            .call(
                () => {
                    leaving.value = true;
                    window.removeEventListener('keydown', finish);
                    handOff();
                },
                [],
                'exit',
            )
            .to(q('.intro-mark'), { y: -60, opacity: 0, duration: 0.45, ease: 'power2.in' }, 'exit')
            .to(el, { yPercent: -100, duration: 0.7, ease: 'power4.inOut' }, 'exit+=0.05');
    }, el);
    animated.value = true;
}

onMounted(() => {
    let seen = false;

    try {
        seen = sessionStorage.getItem(KEY) === '1';
    } catch {
        seen = false;
    }

    if (seen || !motionOk()) {
        show.value = false;
        emit('done');

        return;
    }

    priorBackground = document.documentElement.style.backgroundColor;
    document.documentElement.style.backgroundColor = '#0d0c0a';
    window.addEventListener('keydown', finish);

    try {
        if (root.value) {
            build(root.value);
        }
    } catch {
        tl = null;
        animated.value = false;
    }

    if (!tl) {
        // Fallback without GSAP: the plain CSS fade
        timer = setTimeout(finish, 1900);
    }
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    window.removeEventListener('keydown', finish);
    restoreBackground();
    ctx?.revert();
});
</script>

<template>
    <div
        v-if="show"
        ref="root"
        class="intro"
        :class="{ 'is-leaving': leaving && !animated, 'is-gsap': animated }"
        role="presentation"
        data-anim="intro"
        @click="finish"
    >
        <div class="intro-glow" aria-hidden="true"></div>
        <div class="intro-mark">
            <svg class="intro-flame" data-anim="intro-flame" viewBox="0 0 64 88" aria-hidden="true">
                <defs>
                    <linearGradient id="intro-fire" x1="0" y1="1" x2="0" y2="0">
                        <stop offset="0" stop-color="#ad3b19" />
                        <stop offset="0.45" stop-color="#ef5b2a" />
                        <stop offset="0.8" stop-color="#ff8a4c" />
                        <stop offset="1" stop-color="#ffb35c" />
                    </linearGradient>
                </defs>
                <path
                    d="M32 2c4 14 22 24 22 48 0 19-10 34-22 34S10 69 10 50c0-12 6-19 10-25 1 8 4 13 9 15-3-14 1-27 3-38z"
                    fill="url(#intro-fire)"
                />
                <path d="M32 44c3 7 10 11 10 22 0 8-5 14-10 14s-10-6-10-14c0-6 3-9 5-12 1 4 2 6 4 7-1-7 0-12 1-17z" fill="#ffd98a" />
            </svg>
            <p class="intro-word" data-anim="intro-word" aria-label="Bypass Grill">
                <span v-for="(letter, i) in 'BYPASS'" :key="`b${i}`" class="intro-letter">{{ letter }}</span>
                <span class="intro-gap"></span>
                <span v-for="(letter, i) in 'GRILL'" :key="`g${i}`" class="intro-letter is-hot">{{ letter }}</span>
            </p>
            <p class="intro-tag" data-anim="intro-tag">Smoked · Grilled · Unforgettable</p>
        </div>
        <p class="intro-skip">Tap to skip</p>
    </div>
</template>

<style scoped>
.intro {
    position: fixed;
    inset: 0;
    z-index: 200;
    display: grid;
    place-items: center;
    background: radial-gradient(70% 60% at 50% 60%, #2a1408 0%, #0d0c0a 70%);
    color: #f6f2e9;
    cursor: pointer;
    transition:
        opacity 0.45s ease,
        transform 0.45s ease;
}
.intro.is-gsap {
    transition: none;
}
.intro.is-leaving {
    opacity: 0;
    transform: translateY(-3%);
}
.intro-glow {
    position: absolute;
    left: 50%;
    top: 55%;
    width: min(70vw, 520px);
    aspect-ratio: 1;
    border-radius: 50%;
    background: radial-gradient(closest-side, #ef5b2a40, transparent);
    transform: translate(-50%, -50%);
}
.intro-mark {
    position: relative;
    display: grid;
    justify-items: center;
    gap: 10px;
}
.intro-flame {
    width: clamp(46px, 9vw, 72px);
    height: auto;
    filter: drop-shadow(0 0 18px #ef5b2a99);
}
.intro-word {
    display: flex;
    margin: 0;
    /* letters rise out of this line */
    overflow: hidden;
    padding: 0.06em 0.04em 0.02em;
    font-family: var(--display);
    font-weight: 900;
    font-stretch: condensed;
    max-width: calc(100vw - 32px);
    font-size: clamp(44px, 11vw, 150px);
    line-height: 0.9;
    letter-spacing: 0.01em;
}
.intro-letter {
    display: inline-block;
}
.intro-letter.is-hot {
    color: #ef5b2a;
}
.intro-gap {
    width: 0.25em;
}
.intro-tag {
    margin: 0;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.3em;
    text-transform: uppercase;
    color: #a8a192;
}
.intro-skip {
    position: absolute;
    bottom: max(24px, env(safe-area-inset-bottom));
    margin: 0;
    font-size: 11px;
    letter-spacing: 0.2em;
    text-transform: uppercase;
    color: #a8a19299;
}
</style>
