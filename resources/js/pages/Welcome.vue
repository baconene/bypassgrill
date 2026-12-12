<script setup lang="ts">
import { Head, Link, usePage, usePoll } from '@inertiajs/vue3';
import { ArrowUpRight, Flame, ShoppingBag } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import BookTable from '@/components/home/BookTable.vue';
import DrinksMarquee from '@/components/home/DrinksMarquee.vue';
import GalleryStrips from '@/components/home/GalleryStrips.vue';
import HeroTurntable from '@/components/home/HeroTurntable.vue';
import HomeIntro from '@/components/home/HomeIntro.vue';
import KitchenPanel from '@/components/home/KitchenPanel.vue';
import MenuBook from '@/components/home/MenuBook.vue';
import MoodCards from '@/components/home/MoodCards.vue';
import OrderDrawer from '@/components/home/OrderDrawer.vue';
import StationsSlider from '@/components/home/StationsSlider.vue';
import TableBuilder from '@/components/home/TableBuilder.vue';
import { displayName, peso } from '@/components/home/types';
import type { HomeAd, HomeCategory, HomeProduct } from '@/components/home/types';
import { useHomeMotion } from '@/components/home/useHomeMotion';

interface Product {
    id: number;
    name: string;
    price: number;
    description: string | null;
    image: string | null;
    soldOut: boolean;
    lowStock: boolean;
}

const props = withDefaults(
    defineProps<{
        categories?: { name: string; products: Product[] }[];
        canRegister?: boolean;
        banners?: HomeAd[];
        promos?: HomeAd[];
        beforeSections?: unknown[];
        afterSections?: unknown[];
        cutouts?: Record<string, string>;
        models?: Record<string, string>;
    }>(),
    {
        categories: () => [],
        canRegister: false,
        banners: () => [],
        promos: () => [],
        beforeSections: () => [],
        afterSections: () => [],
        cutouts: () => ({}),
        models: () => ({}),
    },
);

const page = usePage<{ logoUrl?: string | null; auth?: { user?: unknown } }>();
const logoUrl = computed(() => page.props.logoUrl ?? null);
const signedIn = computed(() => !!page.props.auth?.user);
const facebook = 'https://www.facebook.com/profile.php?id=61588899475779';

// Keep prices and stock in sync with the POS
usePoll(10000, { only: ['categories'] });

// ── Menu data ────────────────────────────────────────────────────────────
const slug = (name: string) =>
    displayName(name)
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-|-$/g, '');
const isAccessory = (name: string) => /\b(accessor(?:y|ies))\b/i.test(name);
const isDrink = (name: string) => /\b(drinks?|beverages?|refreshments?)\b/i.test(name);

const categories = computed<HomeCategory[]>(() =>
    props.categories
        .filter((c) => !isAccessory(c.name) && c.products.length)
        .map((c) => ({
            name: c.name,
            products: c.products.map((p) => {
                const cutout = props.cutouts[slug(p.name)] ?? null;

                return {
                    ...p,
                    category: c.name,
                    visual: cutout ?? p.image ?? null,
                    cutout: !!cutout,
                };
            }),
        })),
);
const allProducts = computed<HomeProduct[]>(() => categories.value.flatMap((c) => c.products));
const foodCategories = computed(() => categories.value.filter((c) => !isDrink(c.name)));
const foodProducts = computed(() => foodCategories.value.flatMap((c) => c.products));

// Signature dishes first, then anything with a picture, then the rest; one per dish name
const signatures = [/monster\s*ribs/i, /jerk/i, /liempo/i, /skewer/i];
const featured = computed<HomeProduct[]>(() => {
    const pool = foodProducts.value.length ? foodProducts.value : allProducts.value;
    const rank = (p: HomeProduct) => {
        const sig = signatures.findIndex((re) => re.test(p.name));

        return (sig === -1 ? 10 : sig) + (p.visual ? 0 : 20) + (p.soldOut ? 40 : 0);
    };
    const seen = new Set<string>();

    return [...pool]
        .sort((a, b) => rank(a) - rank(b))
        .filter((p) => {
            const key = displayName(p.name).toLowerCase();

            if (seen.has(key)) {
                return false;
            }

            seen.add(key);

            return true;
        });
});
const heroDishes = computed(() => featured.value.slice(0, 8));
const kitchenDishes = computed(() => featured.value.slice(0, 6));
const galleryDishes = computed(() => {
    const withPictures = featured.value.filter((p) => p.visual);

    return (withPictures.length >= 5 ? withPictures : featured.value).slice(0, 7);
});
const drinkProducts = computed(() => {
    const drinks = categories.value.filter((c) => isDrink(c.name)).flatMap((c) => c.products);

    return (drinks.length >= 3 ? drinks : featured.value.slice(2)).slice(0, 8);
});

// ── Order bag ────────────────────────────────────────────────────────────
const quantities = ref<Record<number, number>>({});
const bag = computed(() =>
    allProducts.value
        .filter((p) => (quantities.value[p.id] ?? 0) > 0)
        .map((p) => ({ ...p, quantity: quantities.value[p.id] })),
);
const itemCount = computed(() => bag.value.reduce((sum, p) => sum + p.quantity, 0));
const total = computed(() => bag.value.reduce((sum, p) => sum + Math.round(p.price * 100) * p.quantity, 0) / 100);
const announce = ref('');

function inc(id: number) {
    const product = allProducts.value.find((p) => p.id === id);

    if (!product || product.soldOut) {
        return;
    }

    quantities.value = { ...quantities.value, [id]: Math.min(99, (quantities.value[id] ?? 0) + 1) };
    announce.value = `${displayName(product.name)} added. ${itemCount.value} on your table.`;
}
function dec(id: number) {
    const next = Math.max(0, (quantities.value[id] ?? 0) - 1);
    const copy = { ...quantities.value };

    if (next) {
        copy[id] = next;
    } else {
        delete copy[id];
    }

    quantities.value = copy;
    announce.value = `${itemCount.value} on your table.`;
}
function clearBag() {
    quantities.value = {};
}

const drawerOpen = ref(false);
const still = ref(false);

function scrollToId(id: string) {
    drawerOpen.value = false;
    document.getElementById(id)?.scrollIntoView({ behavior: still.value ? 'auto' : 'smooth', block: 'start' });
}

// ── Header ───────────────────────────────────────────────────────────────
const headerSolid = ref(false);
const onScroll = () => (headerSolid.value = window.scrollY > 40);
const introDone = ref(false);
const homeRoot = ref<HTMLElement | null>(null);

useHomeMotion(homeRoot, { itemCount, introDone });

onMounted(() => {
    still.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));

const tickerWords = ['Smoked', 'Grilled', 'Unforgettable', 'Real charcoal', 'Order ahead', 'Book a table'];
const outroWords = ['Charcoal', 'Smoke', 'Fire', 'Since the first order'];
const year = new Date().getFullYear();
</script>

<template>
    <Head title="Bypass Grill — Smoked. Grilled. Unforgettable.">
        <meta
            name="description"
            content="Bypass Grill: Pork Monster Ribs, liempo, chicken and skewers over real charcoal. Set your own table, open the menu and book a table online."
        />
        <meta name="theme-color" content="#0d0c0a" />
    </Head>

    <div ref="homeRoot" class="home" :class="{ 'is-still': still }">
        <HomeIntro @done="introDone = true" />

        <a class="skip-link" href="#main">Skip to content</a>

        <header class="home-header" :class="{ 'is-solid': headerSolid }" data-anim="header">
            <a href="#top" class="home-brand" aria-label="Bypass Grill home">
                <img v-if="logoUrl" :src="logoUrl" alt="" class="home-brand-logo" />
                <span class="home-wordmark"><span>BYPASS</span><Flame :size="16" aria-hidden="true" /><span class="hot">GRILL</span></span>
            </a>
            <!-- Desktop: centred links. Phones: a scrollable chip row under the bar -->
            <nav class="home-nav" aria-label="Sections">
                <a href="#menu">Menu</a>
                <a href="#table">Table</a>
                <a href="#book">Book</a>
                <a href="#moods">Moods</a>
            </nav>
            <button type="button" class="home-order" :aria-label="`Open order, ${itemCount} items`" @click="drawerOpen = true">
                <ShoppingBag :size="17" aria-hidden="true" />
                <span>Order</span>
                <b class="home-order-count" :class="{ 'is-empty': !itemCount }" data-anim="bag-count">{{ itemCount }}</b>
            </button>
        </header>
        <p class="sr-only" aria-live="polite">{{ announce }}</p>

        <main id="main">
            <!-- 02 Hero turntable -->
            <HeroTurntable
                id="top"
                :dishes="heroDishes"
                :quantities="quantities"
                :ticker="tickerWords"
                :still="still"
                :ready="introDone"
                @add="inc"
                @menu="scrollToId('menu')"
            />

            <!-- 03 Set your own table -->
            <TableBuilder
                id="table"
                :categories="categories"
                :quantities="quantities"
                :bag="bag"
                :total="total"
                :count="itemCount"
                @inc="inc"
                @dec="dec"
                @open-bag="drawerOpen = true"
                @book="scrollToId('book')"
            />

            <!-- 04 Kitchen panel -->
            <KitchenPanel :dishes="kitchenDishes" :quantities="quantities" @add="inc" @menu="scrollToId('menu')" />

            <!-- 05 Gallery -->
            <GalleryStrips :dishes="galleryDishes" />

            <!-- 06 Flip-book menu -->
            <MenuBook id="menu" :categories="categories" :quantities="quantities" @add="inc" @book="scrollToId('book')" />

            <!-- 07 Book a table -->
            <BookTable
                id="book"
                :bag="bag"
                :total="total"
                :count="itemCount"
                :hero-image="featured.find((p) => p.visual && !p.cutout)?.visual ?? null"
                @sent="clearBag"
                @edit-table="scrollToId('table')"
            />

            <!-- 08 Marquee + drinks -->
            <DrinksMarquee :products="drinkProducts" :quantities="quantities" @add="inc" />

            <!-- 09 Specials + moods -->
            <MoodCards id="moods" :banners="banners" :promos="promos" :specials="featured.slice(0, 3)" @add="inc" @book="scrollToId('book')" />

            <!-- 10 Two stations -->
            <StationsSlider :words="outroWords" @book="scrollToId('book')" />
        </main>

        <!-- 11 Footer -->
        <footer class="home-footer" data-anim="footer">
            <div class="footer-cta">
                <p class="eyebrow">BYPASS GRILL / SEE YOU TONIGHT</p>
                <h2 class="display footer-title">LET'S FIRE UP<br />THE GRILL <em>together.</em></h2>
                <div class="footer-actions">
                    <button type="button" class="btn btn-gold" @click="drawerOpen = true">
                        Order now <span v-if="itemCount">· {{ itemCount }} · {{ peso(total) }}</span><ArrowUpRight :size="17" aria-hidden="true" />
                    </button>
                    <button type="button" class="btn btn-ghost-light" @click="scrollToId('book')">Book a table</button>
                </div>
                <div class="footer-wordmark" aria-hidden="true">
                    <span>BYPASS</span><Flame :size="28" /><span>GRILL</span>
                </div>
            </div>
            <div class="footer-cols">
                <div>
                    <h3>Visit</h3>
                    <p>Fire's on every night.<br />Message us for hours and directions.</p>
                </div>
                <div>
                    <h3>Talk to us</h3>
                    <a :href="facebook" target="_blank" rel="noopener noreferrer">Facebook page <ArrowUpRight :size="14" aria-hidden="true" /></a>
                </div>
                <div>
                    <h3>Order</h3>
                    <button type="button" class="link-btn" @click="drawerOpen = true">Your order ({{ itemCount }})</button>
                    <button type="button" class="link-btn" @click="scrollToId('book')">Reserve a table</button>
                </div>
                <div>
                    <h3>Staff</h3>
                    <Link v-if="signedIn" href="/dashboard">Dashboard</Link>
                    <Link v-else href="/login">Log in</Link>
                    <a href="/classic">Classic site</a>
                </div>
            </div>
            <div class="ticker ticker-footer" aria-hidden="true">
                <div class="ticker-track" data-anim="ticker">
                    <span v-for="n in 2" :key="n" class="ticker-run">
                        <span v-for="word in tickerWords" :key="word">{{ word }} <i>✦</i></span>
                    </span>
                </div>
            </div>
            <p class="footer-legal">© {{ year }} Bypass Grill. Smoked. Grilled. Unforgettable.</p>
        </footer>

        <OrderDrawer
            :open="drawerOpen"
            :bag="bag"
            :total="total"
            :count="itemCount"
            @close="drawerOpen = false"
            @inc="inc"
            @dec="dec"
            @book="scrollToId('book')"
            @browse="scrollToId('table')"
        />
    </div>
</template>

<style>
/* Shared tokens and primitives for the homepage components (scoped under .home) */
.home {
    --night: #0d0c0a;
    --charcoal: #171612;
    --coal: #201e19;
    --ink: #24231e;
    --cream: #f6f2e9;
    --card: #fffcf6;
    --line: #ded7cb;
    --muted: #a8a192;
    --orange: #ef5b2a;
    --grill: #c3441c;
    --ember: #ff8a4c;
    --amber: #ffb35c;
    --rust: #ad3b19;
    --gold: #f2c230;
    --wood: #5a3521;
    --display: 'Anton', 'Bebas Neue', 'Oswald', Impact, Haettenschweiler, 'AvenirNextCondensed-Heavy', 'Futura-CondensedExtraBold',
        'Arial Narrow Bold', 'Roboto Condensed', sans-serif-condensed, 'Inter Display', sans-serif;
    --serif: Georgia, 'Times New Roman', serif;
    --bar-h: 60px;
    --subnav-h: 52px;
    --header-h: calc(var(--bar-h) + var(--subnav-h));

    position: relative;
    min-height: 100vh;
    overflow-x: clip;
    background: var(--cream);
    color: var(--ink);
    font-family: var(--font-sans, 'Instrument Sans', system-ui, sans-serif);
    -webkit-font-smoothing: antialiased;
}
.home *,
.home *::before,
.home *::after {
    box-sizing: border-box;
}
.home .display {
    font-family: var(--display);
    font-weight: 900;
    font-stretch: condensed;
    text-transform: uppercase;
    line-height: 0.88;
    letter-spacing: 0.005em;
}
.home .display em,
.home .serif-em {
    font-family: var(--serif);
    font-style: italic;
    font-weight: 400;
    text-transform: none;
    letter-spacing: 0;
}
.home .eyebrow {
    margin: 0;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.22em;
    text-transform: uppercase;
}
.home .hot {
    color: var(--orange);
}
.home .btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 46px;
    padding: 0 20px;
    border: 1.5px solid transparent;
    border-radius: 999px;
    font-size: 14px;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    cursor: pointer;
    transition:
        transform 0.2s ease,
        background-color 0.2s ease,
        box-shadow 0.2s ease,
        color 0.2s ease;
}
.home .btn:hover {
    transform: translateY(-2px);
}
.home .btn:active {
    transform: translateY(0) scale(0.98);
}
.home .btn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
    transform: none;
}
.home .btn-gold {
    background: var(--gold);
    color: var(--night);
    box-shadow: 0 10px 24px -12px #f2c230cc;
}
.home .btn-gold:hover {
    background: #ffd447;
}
.home .btn-fire {
    /* only the corner glows; from 38% on it is grill orange, so the white label keeps 4.5:1 (4.9:1 on #c3441c) */
    background: linear-gradient(135deg, #e4561f 0%, #c3441c 38%);
    color: #fffcf6;
    box-shadow: 0 10px 28px -12px #ef5b2acc;
}
.home .btn-ghost-light {
    border-color: #f6f2e966;
    color: var(--cream);
    background: #f6f2e90d;
}
.home .btn-ghost-light:hover {
    background: #f6f2e91f;
}
.home .btn-ghost-dark {
    border-color: #24231e40;
    color: var(--ink);
    background: transparent;
}
.home .btn-ghost-dark:hover {
    background: #24231e0d;
}
.home .icon-btn {
    display: inline-grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    border: 1.5px solid currentColor;
    background: transparent;
    color: inherit;
    cursor: pointer;
    transition:
        background-color 0.2s ease,
        transform 0.2s ease;
}
.home .icon-btn:hover {
    transform: scale(1.06);
}
.home .icon-btn:disabled {
    opacity: 0.35;
    cursor: not-allowed;
    transform: none;
}
.home :focus-visible {
    outline: 3px solid var(--gold);
    outline-offset: 3px;
}
.home .sr-only {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    white-space: nowrap;
}

/* Tickers: two identical runs side by side; the animator slides the track by -50% in a loop */
.home .ticker {
    overflow: hidden;
    white-space: nowrap;
}
.home .ticker-track {
    display: inline-flex;
    width: max-content;
}
.home .ticker-run {
    display: inline-flex;
    flex: none;
}
.home .ticker-run > span {
    padding: 0 0.9em;
}
.home .ticker-run i {
    font-style: normal;
    margin-left: 0.9em;
    color: var(--gold);
}

.skip-link {
    position: absolute;
    left: 12px;
    top: -60px;
    z-index: 100;
    padding: 10px 14px;
    border-radius: 8px;
    background: var(--gold);
    color: var(--night);
    font-weight: 800;
}
.skip-link:focus {
    top: 12px;
}

/* Header */
.home-header {
    position: fixed;
    inset: 0 0 auto;
    z-index: 50;
    /* phones: brand and order on the top bar, section chips on a second row */
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    grid-template-rows: var(--bar-h) var(--subnav-h);
    align-items: center;
    column-gap: 16px;
    height: var(--header-h);
    padding: 0 max(16px, env(safe-area-inset-left)) 0 max(16px, env(safe-area-inset-right));
    color: var(--cream);
    transition:
        background-color 0.3s ease,
        box-shadow 0.3s ease,
        backdrop-filter 0.3s ease;
}
.home-header.is-solid {
    background: #0d0c0ae6;
    box-shadow: 0 1px 0 #f6f2e914;
    backdrop-filter: blur(10px);
}
.home-brand {
    grid-area: 1 / 1;
    display: inline-flex;
    align-items: center;
    gap: 10px;
    min-height: 44px;
    color: inherit;
    text-decoration: none;
}
.home-brand-logo {
    width: 34px;
    height: 34px;
    border-radius: 8px;
    object-fit: cover;
}
.home-wordmark {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    font-family: var(--display);
    font-weight: 900;
    font-stretch: condensed;
    font-size: 22px;
    letter-spacing: 0.02em;
}
.home-wordmark svg {
    color: var(--orange);
}
.home-nav {
    grid-area: 2 / 1 / 3 / -1;
    display: flex;
    gap: 8px;
    align-self: start;
    margin: 0 calc(-1 * max(16px, env(safe-area-inset-left)));
    padding: 0 max(16px, env(safe-area-inset-left)) 8px;
    overflow-x: auto;
    scrollbar-width: none;
}
.home-nav::-webkit-scrollbar {
    display: none;
}
.home-nav a {
    display: inline-flex;
    flex: none;
    align-items: center;
    min-height: 44px;
    padding: 0 16px;
    border: 1px solid #f6f2e933;
    background: #0d0c0a8c;
    backdrop-filter: blur(8px);
    border-radius: 999px;
    color: #f6f2e9cc;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    text-decoration: none;
    transition:
        color 0.2s ease,
        background-color 0.2s ease;
}
.home-nav a:hover {
    color: var(--cream);
    background: #f6f2e914;
}
.home-order {
    grid-area: 1 / 3;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    min-height: 44px;
    margin-left: auto;
    padding: 0 8px 0 16px;
    border: 0;
    border-radius: 999px;
    background: var(--gold);
    color: var(--night);
    font-weight: 800;
    font-size: 13px;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    cursor: pointer;
}
.home-order-count {
    display: inline-grid;
    place-items: center;
    min-width: 28px;
    height: 28px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--night);
    color: var(--gold);
    font-size: 13px;
}
.home-order-count.is-empty {
    background: #0d0c0a33;
    color: var(--night);
}
/* Section anchors land just below the fixed header */
.home :is(#top, #table, #menu, #book, #moods) {
    scroll-margin-top: var(--header-h);
}
@media (min-width: 860px) {
    .home {
        --bar-h: 68px;
        --subnav-h: 0px;
        --header-h: 68px;
    }
    .home-header {
        display: flex;
        gap: 16px;
    }
    .home-nav {
        align-self: center;
        gap: 4px;
        margin: 0 auto;
        padding: 0;
        overflow: visible;
    }
    .home-nav a {
        min-height: 44px;
        padding: 0 14px;
        border-color: transparent;
        background: none;
        backdrop-filter: none;
    }
    .home-order {
        margin-left: 0;
    }
}

/* Footer */
.home-footer {
    position: relative;
    background: var(--night);
    color: var(--cream);
    padding: 0 0 24px;
}
.footer-cta {
    position: relative;
    overflow: hidden;
    margin: 0 12px;
    padding: 56px 22px 44px;
    border-radius: 28px;
    background:
        radial-gradient(120% 90% at 90% 110%, #ffb35c55 0, transparent 50%),
        radial-gradient(90% 80% at 0% 0%, #ff8a4c40 0, transparent 55%),
        linear-gradient(140deg, var(--grill), var(--rust) 60%, #7a2a10);
    transform: translateY(-28px);
}
.footer-cta .eyebrow {
    color: #fffcf6cc;
}
.footer-title {
    margin: 14px 0 26px;
    font-size: clamp(44px, 9vw, 120px);
    color: #fffcf6;
}
.footer-title em {
    color: var(--gold);
}
.footer-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
}
.footer-wordmark {
    position: absolute;
    right: -10px;
    bottom: -18px;
    display: flex;
    align-items: center;
    gap: 6px;
    font-family: var(--display);
    font-weight: 900;
    font-size: clamp(60px, 14vw, 200px);
    line-height: 1;
    color: #0d0c0a26;
    pointer-events: none;
}
.footer-wordmark svg {
    width: 0.5em;
    height: 0.5em;
}
.footer-cols {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 26px 20px;
    padding: 8px 22px 32px;
}
.footer-cols h3 {
    margin: 0 0 10px;
    font-size: 11px;
    letter-spacing: 0.22em;
    text-transform: uppercase;
    color: var(--amber);
}
.footer-cols p,
.footer-cols a,
.footer-cols .link-btn {
    display: flex;
    align-items: center;
    gap: 4px;
    min-height: 44px;
    margin: 0;
    padding: 0;
    border: 0;
    background: none;
    color: #f6f2e9cc;
    font: inherit;
    font-size: 14px;
    line-height: 1.5;
    text-align: left;
    text-decoration: none;
    cursor: pointer;
}
.footer-cols a:hover,
.footer-cols .link-btn:hover {
    color: var(--cream);
    text-decoration: underline;
}
.ticker-footer {
    padding: 12px 0;
    border-block: 1px solid #f6f2e91a;
    font-family: var(--display);
    font-size: 15px;
    letter-spacing: 0.14em;
    text-transform: uppercase;
    color: #f6f2e9b3;
}
.footer-legal {
    margin: 16px 22px 0;
    font-size: 12px;
    color: var(--muted);
}
@media (min-width: 860px) {
    .footer-cta {
        margin: 0 28px;
        padding: 80px 64px 64px;
        border-radius: 36px;
    }
    .footer-cols {
        grid-template-columns: repeat(4, minmax(0, 1fr));
        padding: 16px 64px 40px;
    }
    .footer-legal {
        margin: 18px 64px 0;
    }
}
@media (prefers-reduced-motion: reduce) {
    .home *,
    .home *::before,
    .home *::after {
        transition-duration: 0.01ms !important;
        animation-duration: 0.01ms !important;
        animation-iteration-count: 1 !important;
    }
}
</style>
