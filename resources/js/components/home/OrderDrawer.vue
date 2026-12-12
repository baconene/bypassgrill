<script setup lang="ts">
import { CalendarCheck, Minus, Plus, ShoppingBag, X } from 'lucide-vue-next';
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import DishPlate from './DishPlate.vue';
import { displayName, peso } from './types';
import type { HomeProduct } from './types';

type BagItem = HomeProduct & { quantity: number };

const props = defineProps<{ open: boolean; bag: BagItem[]; total: number; count: number }>();
const emit = defineEmits<{ close: []; inc: [id: number]; dec: [id: number]; book: []; browse: [] }>();

const panel = ref<HTMLElement | null>(null);
const closeBtn = ref<HTMLButtonElement | null>(null);
let returnFocus: HTMLElement | null = null;

function onKey(e: KeyboardEvent) {
    if (!props.open) {
        return;
    }

    if (e.key === 'Escape') {
        e.preventDefault();
        emit('close');

        return;
    }

    // Keep Tab inside the drawer while it is open
    if (e.key === 'Tab' && panel.value) {
        const focusable = Array.from(panel.value.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], input, [tabindex]:not([tabindex="-1"])'));

        if (!focusable.length) {
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        if (e.shiftKey && document.activeElement === first) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && document.activeElement === last) {
            e.preventDefault();
            first.focus();
        }
    }
}

watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            returnFocus = document.activeElement as HTMLElement | null;
            document.addEventListener('keydown', onKey);
            document.documentElement.style.overflow = 'hidden';
            await nextTick();
            closeBtn.value?.focus();
        } else {
            document.removeEventListener('keydown', onKey);
            document.documentElement.style.overflow = '';
            returnFocus?.focus?.();
        }
    },
);
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onKey);
    document.documentElement.style.overflow = '';
});

function go(what: 'book' | 'browse') {
    emit('close');

    if (what === 'book') {
        emit('book');
    } else {
        emit('browse');
    }
}
</script>

<template>
    <Teleport to="body">
        <Transition name="od">
            <div v-if="open" class="home od-root" data-anim="drawer">
                <div class="od-scrim" aria-hidden="true" @click="emit('close')"></div>
                <aside ref="panel" class="od-panel" role="dialog" aria-modal="true" aria-labelledby="od-title">
                    <header class="od-head">
                        <div>
                            <p class="eyebrow">Your order</p>
                            <h2 id="od-title" class="display od-title">MY TABLE</h2>
                        </div>
                        <button ref="closeBtn" type="button" class="icon-btn" aria-label="Close my order" @click="emit('close')">
                            <X :size="20" aria-hidden="true" />
                        </button>
                    </header>

                    <div v-if="!bag.length" class="od-empty">
                        <span class="od-empty-icon"><ShoppingBag :size="30" aria-hidden="true" /></span>
                        <p class="display od-empty-title">NOTHING ON THE GRILL YET.</p>
                        <p>Pick a few dishes and they'll show up here, ready to book or pre-order.</p>
                        <button type="button" class="btn btn-gold" @click="go('browse')">Set my table</button>
                    </div>

                    <template v-else>
                        <ul class="od-list">
                            <li v-for="p in bag" :key="p.id" class="od-item">
                                <DishPlate class="od-plate" :name="p.name" :src="p.visual" :cutout="p.cutout" />
                                <div class="od-info">
                                    <b>{{ displayName(p.name) }}</b>
                                    <span>{{ peso(p.price) }} each</span>
                                    <em v-if="p.soldOut" class="od-flag">Sold out · we'll confirm</em>
                                    <em v-else-if="p.lowStock" class="od-flag is-low">Almost gone</em>
                                </div>
                                <div class="od-qty" role="group" :aria-label="`${displayName(p.name)} quantity`">
                                    <button type="button" :aria-label="`One less ${displayName(p.name)}`" @click="emit('dec', p.id)"><Minus :size="15" /></button>
                                    <output>{{ p.quantity }}</output>
                                    <button type="button" :aria-label="`One more ${displayName(p.name)}`" :disabled="p.soldOut" @click="emit('inc', p.id)"><Plus :size="15" /></button>
                                </div>
                                <b class="od-line">{{ peso(p.price * p.quantity) }}</b>
                            </li>
                        </ul>

                        <footer class="od-foot">
                            <p class="od-total">
                                <span>{{ count }} {{ count === 1 ? 'item' : 'items' }} · estimated</span>
                                <b class="display">{{ peso(total) }}</b>
                            </p>
                            <button type="button" class="btn btn-gold od-cta" @click="go('book')">
                                <CalendarCheck :size="18" aria-hidden="true" />Book or pre-order this table
                            </button>
                            <button type="button" class="btn btn-ghost-light od-cta" @click="go('browse')">Add more dishes</button>
                            <p class="od-note">Nothing is charged online. We confirm availability and the final total first.</p>
                        </footer>
                    </template>
                </aside>
            </div>
        </Transition>
    </Teleport>
</template>

<style scoped>
.od-root {
    position: fixed;
    inset: 0;
    z-index: 80;
    min-height: 0;
    background: transparent;
}
.od-scrim {
    position: absolute;
    inset: 0;
    background: #0d0c0aa6;
    backdrop-filter: blur(3px);
}
.od-panel {
    position: absolute;
    top: 0;
    right: 0;
    bottom: 0;
    display: flex;
    flex-direction: column;
    width: min(440px, 100vw);
    background:
        radial-gradient(80% 40% at 100% 0%, #ef5b2a33, transparent 70%),
        var(--charcoal);
    color: var(--cream);
    box-shadow: -30px 0 60px #0008;
}
.od-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    padding: 24px 22px 18px;
    border-bottom: 1px solid #f6f2e91a;
}
.od-head .eyebrow {
    color: var(--amber);
}
.od-title {
    margin: 4px 0 0;
    font-size: 40px;
    line-height: 1;
}
.od-empty {
    display: grid;
    justify-items: center;
    gap: 12px;
    margin: auto 0;
    padding: 30px;
    text-align: center;
    color: #f6f2e9b3;
    line-height: 1.6;
}
.od-empty-icon {
    display: grid;
    place-items: center;
    width: 72px;
    height: 72px;
    border-radius: 50%;
    background: #f6f2e912;
    color: var(--ember);
}
.od-empty-title {
    margin: 0;
    font-size: 30px;
    color: var(--cream);
}
.od-list {
    flex: 1;
    margin: 0;
    padding: 8px 22px;
    list-style: none;
    overflow-y: auto;
}
.od-item {
    display: grid;
    grid-template-columns: 56px minmax(0, 1fr) auto;
    grid-template-areas:
        'plate info line'
        'plate qty qty';
    align-items: center;
    gap: 6px 14px;
    padding: 14px 0;
    border-bottom: 1px dashed #f6f2e926;
}
.od-plate {
    grid-area: plate;
    width: 56px;
}
.od-info {
    grid-area: info;
    display: grid;
    gap: 2px;
    min-width: 0;
}
.od-info b {
    font-size: 14px;
    text-transform: uppercase;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.od-info span {
    font-size: 12px;
    color: #f6f2e999;
}
.od-flag {
    font-size: 11px;
    font-style: normal;
    font-weight: 700;
    color: var(--ember);
}
.od-flag.is-low {
    color: var(--gold);
}
.od-line {
    grid-area: line;
    font-weight: 800;
    color: var(--gold);
}
.od-qty {
    grid-area: qty;
    display: inline-flex;
    align-items: center;
    gap: 2px;
    justify-self: start;
    padding: 2px;
    border: 1px solid #f6f2e933;
    border-radius: 999px;
}
.od-qty button {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: var(--cream);
    cursor: pointer;
}
.od-qty button:hover:not(:disabled) {
    background: var(--orange);
}
.od-qty button:disabled {
    opacity: 0.35;
    cursor: not-allowed;
}
.od-qty output {
    min-width: 28px;
    text-align: center;
    font-weight: 800;
}
.od-foot {
    display: grid;
    gap: 10px;
    padding: 18px 22px 24px;
    border-top: 1px solid #f6f2e91a;
    background: #0d0c0a66;
}
.od-total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin: 0 0 6px;
    font-size: 13px;
    color: #f6f2e9b3;
}
.od-total b {
    font-size: 34px;
    font-weight: 900;
    color: var(--cream);
}
.od-cta {
    width: 100%;
    justify-content: center;
}
.od-note {
    margin: 4px 0 0;
    font-size: 12px;
    text-align: center;
    color: #f6f2e980;
}
.od-enter-active,
.od-leave-active {
    transition: opacity 0.3s ease;
}
.od-enter-active .od-panel,
.od-leave-active .od-panel {
    transition: transform 0.4s cubic-bezier(0.6, 0, 0.2, 1);
}
.od-enter-from,
.od-leave-to {
    opacity: 0;
}
.od-enter-from .od-panel,
.od-leave-to .od-panel {
    transform: translateX(100%);
}
@media (prefers-reduced-motion: reduce) {
    .od-enter-active,
    .od-leave-active,
    .od-enter-active .od-panel,
    .od-leave-active .od-panel {
        transition: none;
    }
}
</style>
