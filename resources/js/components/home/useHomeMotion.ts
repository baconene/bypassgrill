import { gsap } from 'gsap';
import { ScrollTrigger } from 'gsap/ScrollTrigger';
import { SplitText } from 'gsap/SplitText';
import { onBeforeUnmount, onMounted, watch } from 'vue';
import type { Ref } from 'vue';

gsap.registerPlugin(ScrollTrigger, SplitText);

/** Motion only runs when the visitor has not asked for less of it. */
export const MOTION_OK = '(prefers-reduced-motion: no-preference)';
export const motionOk = () => typeof window !== 'undefined' && window.matchMedia(MOTION_OK).matches;

export { gsap, ScrollTrigger };

/** Run a looping tween only while its element is on screen. Returns the cleanup. */
function whileVisible(el: Element, tween: gsap.core.Animation) {
    const io = new IntersectionObserver(([entry]) => (entry.isIntersecting ? tween.play() : tween.pause()));

    io.observe(el);

    return () => io.disconnect();
}

/**
 * Page-wide motion for the homepage: tickers, section title reveals, card staggers,
 * scroll scrubs and the header. Section-specific motion (intro, hero, table, menu book,
 * stations hint) lives in those components.
 *
 * Every hidden state is set here with GSAP, never in CSS, so the page stays readable if
 * this never runs. Everything is created inside one gsap.context() and reverted on unmount.
 */
export function useHomeMotion(root: Ref<HTMLElement | null>, opts: { itemCount: Ref<number>; introDone: Ref<boolean> }) {
    let ctx: gsap.Context | null = null;
    // Titles already revealed once; SplitText re-splits on resize and must not replay them
    const revealed = new WeakSet<Element>();
    // Set while the header hide/show trigger exists (motion on only)
    let revealHeader: (() => void) | null = null;

    onMounted(() => {
        const el = root.value;

        if (!el) {
            return;
        }

        ctx = gsap.context(() => {
            const mm = gsap.matchMedia();

            mm.add({ motion: MOTION_OK, wide: '(min-width: 900px)' }, (mc) => {
                const { motion, wide } = mc.conditions as { motion: boolean; wide: boolean };

                if (!motion) {
                    return;
                }

                const q = gsap.utils.selector(el);
                const below = { start: 'top 86%', once: true } as const;

                // ── Tickers and outline marquees: seamless -50% loops ──────────────────
                const loops: gsap.core.Tween[] = [];
                const cleanups: (() => void)[] = [];

                (q('.ticker') as HTMLElement[]).forEach((ticker) => {
                    const track = ticker.querySelector<HTMLElement>('.ticker-track');

                    if (!track) {
                        return;
                    }

                    const reverse = ticker.dataset.direction === 'reverse';
                    const outline = ticker.dataset.anim === 'outline-marquee';
                    // ~70px a second whatever the run length, so long and short tickers feel the same
                    const duration = Math.max(12, track.scrollWidth / 2 / 70);
                    const loop = gsap.fromTo(
                        track,
                        { xPercent: reverse ? -50 : 0 },
                        { xPercent: reverse ? 0 : -50, duration, ease: 'none', repeat: -1, paused: true },
                    );

                    loops.push(loop);
                    cleanups.push(whileVisible(ticker, loop));

                    // Stations: the outline words also slide with the scroll, on top of the loop
                    if (outline) {
                        gsap.fromTo(
                            track,
                            { x: reverse ? -160 : 160 },
                            {
                                x: reverse ? 160 : -160,
                                ease: 'none',
                                scrollTrigger: { trigger: ticker, start: 'top bottom', end: 'bottom top', scrub: 0.6 },
                            },
                        );
                    }
                });

                // Scroll faster, tickers run faster, then settle back
                const speed = { v: 1 };
                const applySpeed = () => loops.forEach((t) => t.timeScale(speed.v));

                ScrollTrigger.create({
                    start: 0,
                    end: 'max',
                    onUpdate(self) {
                        const boost = 1 + Math.min(Math.abs(self.getVelocity()) / 1200, 2.5);

                        if (boost > speed.v + 0.05) {
                            gsap.to(speed, {
                                v: boost,
                                duration: 0.2,
                                overwrite: true,
                                onUpdate: applySpeed,
                                onComplete: () => {
                                    gsap.to(speed, { v: 1, duration: 1.1, ease: 'power2.out', onUpdate: applySpeed });
                                },
                            });
                        }
                    },
                });

                // ── Section titles: each line rises out of a mask ───────────────────────
                (q('[data-anim="title"]') as HTMLElement[]).forEach((title) => {
                    SplitText.create(title, {
                        type: 'lines',
                        mask: 'lines',
                        linesClass: 'm-line',
                        autoSplit: true,
                        onSplit(self) {
                            if (revealed.has(title)) {
                                return;
                            }

                            return gsap.from(self.lines, {
                                yPercent: 110,
                                duration: 0.9,
                                ease: 'power4.out',
                                stagger: 0.09,
                                scrollTrigger: { trigger: title, ...below },
                                onComplete: () => {
                                    revealed.add(title);
                                },
                            });
                        },
                    });
                });

                // ── Cards, rows and strips: stagger in ──────────────────────────────────
                const rise = (items: Element[], trigger: Element | null, vars: gsap.TweenVars = {}) => {
                    if (!items.length || !trigger) {
                        return;
                    }

                    // CSS transform transitions would fight the tween frame by frame
                    gsap.set(items, { transition: 'none' });
                    gsap.from(items, {
                        y: 48,
                        opacity: 0,
                        duration: 0.8,
                        ease: 'power3.out',
                        stagger: 0.08,
                        // Hand transforms back to the CSS (hover lifts, tilts) once in place
                        clearProps: 'transform,opacity,transformOrigin,transition',
                        scrollTrigger: { trigger, ...below },
                        ...vars,
                    });
                };
                const one = (sel: string) => q(sel)[0] ?? null;

                rise(q('[data-anim="kitchen-card"]'), one('[data-anim="kitchen-cards"]'));
                rise(q('[data-anim="gallery-strip"]'), one('[data-anim="gallery"] .gs-strips'), { y: 80, stagger: 0.07 });
                rise(q('[data-anim="table-row"]'), one('[data-anim="table-row"]'), { y: 24, stagger: 0.05, duration: 0.6 });
                rise(q('[data-anim="book-field"], [data-anim="book-submit"]'), one('[data-anim="book-field"]'), { y: 28, stagger: 0.06 });
                rise(q('[data-anim="ticket"]'), one('[data-anim="ticket"]'), { y: 60, rotation: 4, duration: 1 });
                rise(q('[data-anim="drink-card"]'), one('[data-anim="drink-cards"]'), { y: 70, stagger: 0.07 });
                rise(q('[data-anim="special"]'), one('[data-anim="special"]'), { y: 60 });

                // Moods: the cards fan in from a hand, then settle flat
                const moods = q('[data-anim="mood-card"]');
                const mid = (moods.length - 1) / 2;

                rise(moods, one('[data-anim="mood-cards"]'), {
                    y: 140,
                    rotation: (i: number) => (i - mid) * 7,
                    transformOrigin: '50% 130%',
                    duration: 1,
                    stagger: 0.09,
                });

                // Today's special: the plate turns slowly while it is on screen
                const plate = one('[data-anim="special-plate"] img');

                if (plate) {
                    const spin = gsap.to(plate, { rotation: 360, duration: 60, ease: 'none', repeat: -1, paused: true });

                    cleanups.push(whileVisible(plate, spin));
                }

                // ── Kitchen panel: grows to full size, corners opening up ──────────────
                const kitchen = one('[data-anim="kitchen"]');
                const panel = one('[data-anim="kitchen"] .kp-panel');

                if (kitchen && panel) {
                    gsap.fromTo(
                        panel,
                        // Phones: transform only. Desktop also eases the corner radius open.
                        wide ? { scale: 0.92, borderRadius: 64 } : { scale: 0.92 },
                        {
                            scale: 1,
                            ...(wide ? { borderRadius: 28 } : {}),
                            ease: 'none',
                            scrollTrigger: { trigger: kitchen, start: 'top bottom', end: 'top 20%', scrub: 0.5 },
                        },
                    );
                }

                // ── Drinks: the big title slides with the scroll, cards drift and tilt ──
                const drinks = one('[data-anim="drinks"]');

                if (drinks) {
                    const scrub = { trigger: drinks, start: 'top bottom', end: 'bottom top', scrub: 0.6 };

                    gsap.fromTo(one('[data-anim="drinks"] [data-anim="title"]'), wide ? { xPercent: 6 } : { xPercent: 4 }, { xPercent: wide ? -10 : -4, ease: 'none', scrollTrigger: scrub });
                    // Cards read these variables through the `translate` and `rotate` properties,
                    // which stack on top of their own tilt and hover transform
                    gsap.fromTo(
                        one('[data-anim="drink-cards"]'),
                        // Per-card multipliers differ by at most 0.3, so ±50px never closes the 20px gap
                        { '--drift-x': '50px', '--drift-r': '2deg' },
                        { '--drift-x': '-50px', '--drift-r': '-2deg', ease: 'none', scrollTrigger: scrub },
                    );
                }

                // ── Header: hides going down, comes back going up ──────────────────────
                const header = one('[data-anim="header"]');

                if (header) {
                    let hidden = false;
                    const setHidden = (hide: boolean) => {
                        if (hide === hidden) {
                            return;
                        }

                        hidden = hide;
                        gsap.to(header, { yPercent: hide ? -110 : 0, duration: hide ? 0.35 : 0.45, ease: hide ? 'power2.in' : 'power3.out', overwrite: true });
                    };

                    // After a dish is added the header (and its bag count) stays put for a moment
                    let holdUntil = 0;

                    ScrollTrigger.create({
                        start: 0,
                        end: 'max',
                        onUpdate: (self) =>
                            setHidden(
                                self.direction === 1 && self.scroll() > 240 && Date.now() > holdUntil && !header.contains(document.activeElement),
                            ),
                    });
                    const reveal = () => setHidden(false);

                    revealHeader = () => {
                        holdUntil = Date.now() + 2500;
                        setHidden(false);
                    };
                    cleanups.push(() => (revealHeader = null));

                    header.addEventListener('focusin', reveal);
                    cleanups.push(() => header.removeEventListener('focusin', reveal));
                }

                return () => cleanups.forEach((stop) => stop());
            });
        }, el);

        window.addEventListener('load', refresh);
    });

    // Images and the intro can move things around; measure again once they settle
    const refresh = () => ScrollTrigger.refresh();

    watch(opts.introDone, (done) => done && refresh());

    // Bag count: bring the header back into view, then a quick bump whenever it changes
    watch(opts.itemCount, (count, before) => {
        if (count !== before) {
            revealHeader?.();
        }

        const badge = root.value?.querySelector('[data-anim="bag-count"]');

        if (!badge || count === before || !motionOk() || !ctx) {
            return;
        }

        ctx.add(() => {
            gsap.fromTo(badge, { scale: count > before ? 1.55 : 0.7 }, { scale: 1, duration: 0.55, ease: 'back.out(3)', overwrite: true });
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('load', refresh);
        ctx?.revert();
        ctx = null;
    });
}
