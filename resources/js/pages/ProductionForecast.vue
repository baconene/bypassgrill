<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted, ref } from 'vue';
import api from '@/utils/api';
import ForecastAccuracy from '@/pages/reports/ForecastAccuracy.vue';
import MonthlyForecastChart from '@/pages/reports/MonthlyForecastChart.vue';
import ForecastHistoryChart from '@/pages/reports/ForecastHistoryChart.vue';

defineOptions({ layout: { breadcrumbs: [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Production forecast', href: '/production-forecast' }] } });

type Day = {
    date: string; payday: boolean; rain_chance: number | null; sample_days: number;
    near_payday: boolean; payday_distance: number;
    special_day: SpecialDay | null; holiday: string | null; uplift: number | null;
    orders: number | null; typical_orders: number | null;
    weekday_rank: { days: number; lowest: number | null; typical_low: number | null; typical_high: number | null };
    units: number | null; weekday_units: number | null; net_sales: number | null;
    range_low: number | null; range_high: number | null;
    net_sales_samples: { date: string; net_sales: number; condition: 'clear' | 'cloud' | 'rain' | null; rain_mm: number | null; rainy_hours: number | null; near_payday: boolean }[];
    products: { id: number; name: string; suggested: number; busy: number; sold_out_days: number }[];
    forecast_rainy_hours: number | null; rain_factor: number | null;
    learned_factor?: number | null; learned_from?: string[];
    money: { food_cost: number; gross_profit: number; after_expenses: number | null; below_break_even: boolean } | null;
    stock: {
        short: { id: number; name: string; unit: string; on_hand: number; needed: number; short: number; action: 'buy' | 'make'; cost: number }[];
        cost_to_cover: number;
        limited: { id: number; name: string | null; suggested: number; can_make: number }[];
    };
};
type Economics = {
    days: number; service_days: number; food_cost_pct: number | null; food_cost_source: 'cogs_ledger' | 'purchases' | null;
    expenses_per_service_day: number | null; break_even: number | null;
};

type SpecialDay = 'thirteenth_month' | 'payday_long_weekend' | 'long_weekend' | 'holiday' | 'near_payday';
type Model = {
    training_days: number; weather_days: number; test_days: number; weekday_mae: number | null; context_mae: number | null;
    factor_mae: number | null; level_mae: number | null; recency_mae: number | null; use_context: boolean; mode: 'baseline' | 'context' | 'factors' | 'level' | 'recency'; bias: number;
    recency: { half_life: number; skip_sold_out: boolean } | null; sold_out_days: number;
    rain?: { factor: number; days: number };
    season?: { factor: number; days: number; source: 'off' | 'starting' | 'learned' };
    settings: string | null; tested_settings: number; forced_baseline?: boolean;
    learner?: Learner;
};
type Learner = {
    active: boolean; reason: string | null; dates: number; holdout?: number; base_mae: number | null; learned_mae: number | null;
    gain_pct?: number; rounds: number; factors: { factor: string; label: string; effect_pct: number; dates: number }[];
    accuracy?: number; base_accuracy?: number; target?: number; target_met?: boolean;
    attempts?: { name: string; label: string; accuracy: number }[];
};
const specialLabel: Record<SpecialDay, string> = {
    thirteenth_month: '13th-month / bonus season', payday_long_weekend: 'Payday + long weekend', long_weekend: 'Long weekend', holiday: 'Holiday', near_payday: 'Near payday',
};
const learnedLabels = (keys: string[] | undefined) => (keys ?? []).map((k) => learnerLabel[k] ?? k).join(', ') || 'overall level';
const learnerLabel: Record<string, string> = {
    base: 'overall level', 'wd:5': 'Fridays', 'wd:6': 'Saturdays', 'wd:7': 'Sundays', near_payday: 'near payday', holiday: 'holiday',
    long_weekend: 'long weekend', payday_long_weekend: 'payday long weekend', rain: 'rainy evening',
};
const pct = (uplift: number) => `${uplift >= 1 ? '+' : '−'}${Math.round(Math.abs(uplift - 1) * 100)}%`;
const modelLabel = {
    baseline: 'Using the weekday average: no tuned setting beat it clearly enough on your past sales.',
    context: 'Weather and payday matching are active.',
    factors: 'Tuned forecast is active.',
    level: 'Following the recent trend: your last 12 service dates set the level and each weekday keeps its usual share, blended with the weekday average.',
    recency: 'Following the recent trend: every past service date counts, recent ones more, and each weekday keeps its usual share.',
};
const qty = (value: number) => Number.isInteger(value) ? String(value) : value.toFixed(2).replace(/\.?0+$/, '');
type Month = InstanceType<typeof MonthlyForecastChart>['$props']['days'];
type Accuracy = InstanceType<typeof ForecastAccuracy>['$props']['accuracy'];
type HeatmapPace = {
    service_date: string;
    cutoff_hour: number;
    morning_forecast: number;
    paid_at_cutoff: number;
    typical_share_pct: number;
    typical_remaining: number | null;
    sample_days: number;
    closing_estimate: number;
};
const heatmapPace = ref<HeatmapPace | null>(null);
const paceTime = computed(() => `${(heatmapPace.value?.cutoff_hour ?? 19) - 12} PM`);
const days = ref<Day[]>([]);
const month = ref<Month>([]);
const accuracy = ref<Accuracy>();
const model = ref<Model>();
const economics = ref<Economics>();
const selected = ref(0);
const day = computed(() => days.value[selected.value]);
const sum = (values: (number | null)[]) => values.every((value) => value !== null) ? (values as number[]).reduce((a, b) => a + b, 0) : null;
const weekend = computed(() => ({
    net: sum(days.value.map((entry) => entry.net_sales)),
    low: sum(days.value.map((entry) => entry.range_low)),
    high: sum(days.value.map((entry) => entry.range_high)),
}));
const state = ref<'loading' | 'error' | 'ready'>('loading');
const scope = new AbortController();
const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const dateLabel = (date: string) => new Date(`${date}T00:00:00Z`).toLocaleDateString('en-PH', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
function plan(day: Day) {
    if (day.units === null || !day.weekday_units) return 'Collect more sales history';
    if (day.units >= day.weekday_units * 1.15) return 'Prep above typical';
    if (day.units <= day.weekday_units * 0.85) return 'Prep below typical';
    return 'Prep near typical';
}

async function load() {
    state.value = 'loading';
    try {
        const { data } = await api.get<{ days: Day[]; model: Model; month: Month; accuracy: Accuracy; economics?: Economics; heatmap_pace?: HeatmapPace | null }>('/api/v1/reports/production-forecast', { signal: scope.signal, timeout: 26000 });
        days.value = data.days;
        model.value = data.model;
        economics.value = data.economics;
        month.value = data.month ?? [];
        accuracy.value = data.accuracy;
        heatmapPace.value = data.heatmap_pace ?? null;
        state.value = 'ready';
    } catch {
        if (!scope.signal.aborted) state.value = 'error';
    }
}

onMounted(load);
onUnmounted(() => scope.abort());
</script>

<template>
    <Head title="Production forecast" />
    <main class="grid min-h-full min-w-0 content-start gap-4 bg-[#f6f2e9] p-4 text-[#24231e] sm:p-8">
        <header>
            <Link href="/dashboard" class="text-sm font-semibold text-[#ad3b19]">← Dashboard</Link>
            <h1 class="mt-2 text-3xl font-extrabold">Production forecast</h1>
            <p class="mt-1 text-sm text-[#68665f]">Plan stock for your next three Friday–Sunday service dates.</p>
        </header>

        <p v-if="state === 'loading'" role="status" class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">Checking sales history and weather…</p>
        <div v-else-if="state === 'error'" role="status" class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">
            Forecast unavailable. <button type="button" class="min-h-11 px-2 text-[#ad3b19] underline" @click="load">Try again</button>
        </div>
        <template v-else-if="day">
            <section class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4" aria-label="Heatmap sales pace">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-bold">{{ heatmapPace ? paceTime + ' sales pace' : 'Evening sales pace' }}</h2>
                    <Link href="/reports?tab=heatmap" class="text-sm font-semibold text-[#ad3b19] underline">Peak Hours</Link>
                </div>
                <template v-if="heatmapPace">
                    <p class="text-sm text-[#68665f]">{{ dateLabel(heatmapPace.service_date) }} · uses sales recorded before {{ paceTime }} Manila</p>
                    <dl class="mt-3 grid gap-2 sm:grid-cols-3">
                        <div><dt class="text-sm text-[#68665f]">Morning forecast</dt><dd class="font-bold">{{ pesos.format(heatmapPace.morning_forecast) }}</dd></div>
                        <div><dt class="text-sm text-[#68665f]">Paid by {{ paceTime }}</dt><dd class="font-bold">{{ pesos.format(heatmapPace.paid_at_cutoff) }}</dd></div>
                        <div><dt class="text-sm text-[#68665f]">Estimated closing sales</dt><dd class="font-bold">{{ pesos.format(heatmapPace.closing_estimate) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-[#68665f]"><template v-if="heatmapPace.typical_remaining != null">On {{ heatmapPace.sample_days }} comparable weekdays, typical sales after {{ paceTime }} were {{ pesos.format(heatmapPace.typical_remaining) }}.</template>
                        <template v-else>On {{ heatmapPace.sample_days }} comparable weekdays, about {{ heatmapPace.typical_share_pct }}% of sales arrived before {{ paceTime }}.</template>
                        The estimate updates at 7, 8 and 9 PM without changing the morning stock plan.</p>
                </template>
                <p v-else class="text-sm text-[#68665f]">Available after 7 PM on a service day with a saved morning forecast, paid sales and at least four comparable past dates.</p>
                <button type="button" class="mt-2 min-h-11 rounded border border-[#ded7cb] px-3 text-sm font-semibold" @click="load">Refresh sales pace</button>
            </section>
            <MonthlyForecastChart v-if="month.length" :days="month" />

            <nav aria-label="Service dates" class="grid grid-cols-1 gap-2 sm:grid-cols-3">
                <button v-for="(entry, i) in days" :key="entry.date" type="button" :aria-pressed="selected === i"
                    class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-3 text-left aria-pressed:border-[#ad3b19] aria-pressed:ring-1 aria-pressed:ring-[#ad3b19]"
                    @click="selected = i">
                    <span class="block font-bold">{{ dateLabel(entry.date) }}</span>
                    <span class="block text-sm text-[#68665f]">{{ plan(entry) }}<span v-if="entry.payday"> · Payday</span></span>
                    <span v-if="entry.special_day && entry.special_day !== 'near_payday'" class="mt-1 inline-block rounded bg-[#f2e5d8] px-1.5 py-0.5 text-xs font-bold text-[#ad3b19]">
                        {{ specialLabel[entry.special_day] }}<template v-if="entry.uplift !== null">{{ ' ' + pct(entry.uplift) }}</template></span>
                </button>
            </nav>
            <p v-if="weekend.net !== null && days.length > 1" class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-3 text-sm">
                <strong>Weekend total: {{ pesos.format(weekend.net) }}</strong>
                <span v-if="weekend.low !== null && weekend.high !== null" class="text-[#68665f]"> · likely {{ pesos.format(weekend.low) }} – {{ pesos.format(weekend.high) }} across these {{ days.length }} days.
                    A slow day and a busy day often even out, so the total is steadier than any single day.</span>
            </p>

            <section :key="day.date" class="grid gap-3 rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="text-lg font-bold">{{ dateLabel(day.date) }} · {{ plan(day) }}</h2>
                    <strong class="text-sm text-[#ad3b19]">{{ day.payday ? 'Scheduled payday' : day.near_payday ? 'Near payday' : `${day.payday_distance} days from payday` }}</strong>
                </div>
                <p v-if="day.special_day && day.special_day !== 'near_payday'" class="rounded-md border border-[#e4c4ab] bg-[#f2e5d8] p-3 text-sm">
                    <strong>{{ specialLabel[day.special_day] }}<template v-if="day.holiday"> · {{ day.holiday }}</template>.</strong>
                    <template v-if="day.uplift !== null && day.uplift > 1"> Past days like this sold about {{ pct(day.uplift) }} more, so sales and prep below are raised to match.</template>
                    <template v-else-if="day.uplift !== null && day.uplift < 1"> Past days like this sold about {{ pct(day.uplift) }} less, so sales and prep below are lowered to match.</template>
                    <template v-else> Not enough past days like this yet to adjust the estimate. Watch for a busier shift.</template>
                </p>
                <p v-if="day.special_day === 'thirteenth_month' && model && model.season && model.season.factor > 1" class="rounded-md border border-[#e4c4ab] bg-[#f2e5d8] p-3 text-sm">
                    <strong>13th-month / bonus season.</strong>
                    <template v-if="model.season.source === 'starting'"> No past December yet, so sales and prep are raised a set {{ pct(model.season.factor) }} for the pay-and-bonus weeks. Watch the first weekend and tell me if it is too high or low.</template>
                    <template v-else> Past December dates like this sold about {{ pct(model.season.factor) }}, so sales and prep are raised to match.</template></p>
                <p v-if="day.rain_factor !== null" class="rounded-md border border-[#b9cbd8] bg-[#e8eff4] p-3 text-sm">
                    <strong>Rain expected all evening</strong> ({{ day.forecast_rainy_hours }} service hours with a likely chance of rain).
                    Past nights like this sold about {{ pct(day.rain_factor) }}, so sales and prep below are lowered to match. Check the sky before prepping the last batch.</p>
                <p v-if="day.learned_factor != null && Math.abs(day.learned_factor - 1) >= 0.01" class="rounded-md border border-[#ded7cb] bg-[#fffcf6] p-3 text-sm">
                    <strong>Learned correction {{ pct(day.learned_factor) }}.</strong>
                    The forecast checks itself against what actually sold and has learned that dates like this ({{ learnedLabels(day.learned_from) }}) usually land {{ day.learned_factor > 1 ? 'higher' : 'lower' }}, so sales and prep are adjusted.</p>
                <p v-else-if="day.forecast_rainy_hours !== null && day.forecast_rainy_hours >= 3" class="text-sm text-[#68665f]">
                    Rain likely for {{ day.forecast_rainy_hours }} service hours. A few rainy hours have not lowered sales before; rain through the whole evening has.</p>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Estimated units</dt><dd class="text-lg font-bold">{{ day.units === null ? '—' : Math.ceil(day.units) }}</dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Estimated paid orders</dt><dd class="text-lg font-bold">{{ day.orders === null ? '—' : Math.round(day.orders) }} <span v-if="day.typical_orders !== null" class="block text-xs font-normal">Typical: {{ Math.round(day.typical_orders) }}</span></dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Estimated net sales</dt><dd class="text-lg font-bold">{{ day.net_sales === null ? '—' : pesos.format(day.net_sales) }}</dd>
                        <dd v-if="day.range_low !== null && day.range_high !== null" class="text-xs">Likely {{ pesos.format(day.range_low) }} – {{ pesos.format(day.range_high) }}</dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Peak hourly rain chance</dt><dd class="text-lg font-bold">{{ day.rain_chance === null ? 'Unavailable' : `${Math.round(day.rain_chance)}%` }}</dd></div>
                </dl>
                <p v-if="day.range_low !== null" class="text-sm text-[#68665f]">
                    About 6 in 10 past days landed inside the likely range around their forecast; the rest swung further, mostly lower. Prep for the estimate and keep a buffer toward the top of the range.
                </p>
                <p v-if="day.weekday_rank.days" class="text-sm text-[#68665f]">
                    Typical net sales (80th–100th percentile): {{ pesos.format(day.weekday_rank.typical_low!) }} – {{ pesos.format(day.weekday_rank.typical_high!) }}.
                    Recorded low: {{ pesos.format(day.weekday_rank.lowest!) }} across {{ day.weekday_rank.days }} same-weekday dates.
                </p>
                <div v-if="model" class="text-sm text-[#68665f]">
                    <p>{{ model.training_days }} service dates in training · {{ model.weather_days }} with observed weather · {{ day.sample_days }} matching this weekday.</p>
                    <p v-if="model.forced_baseline">Using the weekday average: on your sales it has been the most accurate so far. The tuned model keeps running in the background for comparison.</p>
                    <template v-else>
                        <p>{{ modelLabel[model.mode ?? (model.use_context ? 'context' : 'baseline')] }}
                            <template v-if="model.mode === 'factors' && model.settings"> {{ model.settings }}</template>
                            <template v-if="model.mode === 'recency' && model.recency"> A date counts half after {{ Math.round(model.recency.half_life / 7) }} weeks<template v-if="model.recency.skip_sold_out">; days that sold out are left out, since stock, not customers, capped them</template>.</template></p>
                        <p v-if="model.season && model.season.factor > 1">13th-month / bonus season: {{ model.season.source === 'learned' ? `learned ${pct(model.season.factor)} from ${model.season.days} past December dates` : `a set ${pct(model.season.factor)} until December sales build up history` }}.</p>
                        <p v-if="model.rain && model.rain.days">Rain through the service hours ({{ model.rain.days }} past nights) has meant sales about {{ pct(model.rain.factor) }} against the forecast; applied when the hourly forecast expects it.</p>
                        <p v-if="model.sold_out_days">{{ model.sold_out_days }} past service dates sold out of something with service time left.</p>
                        <p v-if="model.learner && model.learner.active">Self-correcting: replayed {{ model.learner.dates }} past dates, compared each forecast with actual sales and adjusted the factors over {{ model.learner.rounds }} rounds until it stopped improving. On the last {{ model.learner.holdout }} dates it cut the average error from {{ pesos.format(model.learner.base_mae!) }} to {{ pesos.format(model.learner.learned_mae!) }} ({{ model.learner.gain_pct }}% better)<template v-if="model.learner.factors.length">. Learned: {{ model.learner.factors.slice(0, 4).map((f) => `${f.label} ${f.effect_pct > 0 ? '+' : '−'}${Math.abs(Math.round(f.effect_pct))}%`).join(' · ') }}</template>.</p>
                        <p v-else-if="model.learner && model.learner.reason">Self-correction is off: {{ model.learner.reason }}</p>
                        <p v-if="model.learner && model.learner.accuracy != null && model.learner.target != null">
                            <strong :class="model.learner.target_met ? 'text-[#2f6b3a]' : 'text-[#ad3b19]'">Accuracy {{ model.learner.accuracy }}%</strong> on the last {{ model.learner.holdout }} dates (target {{ model.learner.target }}%<template v-if="model.learner.active && model.learner.base_accuracy != null">; {{ model.learner.base_accuracy }}% before correcting</template>).
                            <template v-if="model.learner.attempts && model.learner.attempts.length > 1"> Retried {{ model.learner.attempts.length }} setups: {{ model.learner.attempts.map((a) => `${a.label} ${a.accuracy}%`).join(' → ') }}.</template>
                            <template v-if="!model.learner.target_met"> Not there yet: the rest is day-to-day swing the recorded factors do not explain. It keeps retrying as new sales come in.</template></p>
                        <p v-if="model.tested_settings">Tuned on your sales: {{ model.tested_settings }} settings tested; a setting is used only if it beats the weekday average by at least 3%.</p>
                    </template>
                    <p v-if="model.test_days && model.weekday_mae !== null && model.context_mae !== null">
                        Average backtest error over {{ model.test_days }} dates · Weekday {{ pesos.format(model.weekday_mae) }}<template v-if="model.recency_mae != null"> · Recent trend (weighted) {{ pesos.format(model.recency_mae) }}</template><template v-if="model.level_mae !== null"> · Recent trend (12 dates) {{ pesos.format(model.level_mae) }}</template> · Weather + payday {{ pesos.format(model.context_mae) }}<template v-if="model.factor_mae !== null"> · Best tuned setting {{ pesos.format(model.factor_mae) }}</template>
                    </p>
                    <p v-if="model.weather_days < model.training_days">Historical weather is loaded in batches. Dates with missing weather still count toward the sales forecast.</p>
                </div>
                <a v-if="day.rain_chance !== null" href="https://www.visualcrossing.com/" target="_blank" rel="noopener noreferrer" class="w-fit text-xs text-[#ad3b19] underline">Weather Data Provided by Visual Crossing</a>
            </section>

            <ForecastHistoryChart :key="day.date" :samples="day.net_sales_samples" />

            <section v-if="day.money && economics" class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">
                <h2 class="text-lg font-bold">Money</h2>
                <p class="mt-1 text-sm text-[#68665f]">From the last {{ economics.days }} days: food cost {{ economics.food_cost_pct }}% of sales<template v-if="economics.food_cost_source === 'purchases'"> (from stock purchases until the cost ledger has entries)</template><template v-if="economics.expenses_per_service_day !== null">, operating expenses and payroll {{ pesos.format(economics.expenses_per_service_day) }} per service date</template>.</p>
                <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Expected food cost</dt><dd class="text-lg font-bold">{{ pesos.format(day.money.food_cost) }}</dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Gross profit</dt><dd class="text-lg font-bold">{{ pesos.format(day.money.gross_profit) }}</dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">After expenses</dt><dd class="text-lg font-bold" :class="{ 'text-[#ad3b19]': (day.money.after_expenses ?? 0) < 0 }">{{ day.money.after_expenses === null ? '—' : pesos.format(day.money.after_expenses) }}</dd></div>
                    <div class="rounded-md bg-[#f6f2e9] p-3"><dt class="text-sm">Break-even sales</dt><dd class="text-lg font-bold">{{ economics.break_even === null ? '—' : pesos.format(economics.break_even) }}</dd></div>
                </dl>
                <p v-if="day.money.below_break_even" class="mt-3 rounded-md border border-[#e4c4ab] bg-[#f2e5d8] p-3 text-sm">
                    The estimate is below break-even. Keep prep at the target rather than the busy-day level, and check staffing and spending for this date.</p>
            </section>

            <section class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">
                <h2 class="text-lg font-bold">Stock check</h2>
                <p class="mt-1 text-sm text-[#68665f]">Today’s stock against the suggested prep, counting earlier service dates first and no restocks in between.</p>
                <p v-if="day.stock.limited.length" class="mt-3 rounded-md border border-[#e4c4ab] bg-[#f2e5d8] p-3 text-sm">
                    <strong>Stock limits sales:</strong>
                    <template v-for="(item, i) in day.stock.limited" :key="item.id">{{ i ? ', ' : ' ' }}{{ item.name }} (can make {{ item.can_make }} of {{ item.suggested }})</template>.</p>
                <table v-if="day.stock.short.length" class="mt-3 w-full text-left text-sm">
                    <thead class="text-[#68665f]"><tr class="border-b border-[#ded7cb]"><th class="py-2">Item</th><th class="px-2">To do</th><th class="px-2 text-right">Short</th><th class="text-right">Cost</th></tr></thead>
                    <tbody>
                        <tr v-for="item in day.stock.short" :key="item.id" class="border-b border-[#ded7cb] last:border-0">
                            <th scope="row" class="py-2 text-left font-medium">{{ item.name }} <span class="block text-xs font-normal text-[#68665f]">Have {{ qty(item.on_hand) }}, need {{ qty(item.needed) }} {{ item.unit }}</span></th>
                            <td class="px-2 capitalize">{{ item.action }}</td>
                            <td class="px-2 text-right font-bold tabular-nums">{{ qty(item.short) }} {{ item.unit }}</td>
                            <td class="text-right tabular-nums">{{ pesos.format(item.cost) }}</td>
                        </tr>
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="3" class="pt-2 text-left">Cost to cover</th><td class="pt-2 text-right font-bold tabular-nums">{{ pesos.format(day.stock.cost_to_cover) }}</td></tr></tfoot>
                </table>
                <p v-else-if="day.products.length" class="mt-3 text-sm text-[#68665f]">Tracked stock covers the suggested prep through this date.</p>
            </section>

            <section class="rounded-lg border border-[#ded7cb] bg-[#fffcf6] p-4">
                <h2 class="text-lg font-bold">Suggested stock by product</h2>
                <p class="mt-1 text-sm text-[#68665f]">Compare these demand targets with ready-to-sell stock before producing. Busy-day units use the 75th percentile of comparable sales.</p>
                <table v-if="day.products.length" class="mt-3 w-full text-left text-sm">
                    <thead class="text-[#68665f]"><tr class="border-b border-[#ded7cb]"><th class="py-2">Product</th><th class="px-2 text-right">Target</th><th class="text-right">Busy day</th></tr></thead>
                    <tbody>
                        <tr v-for="product in day.products" :key="product.id" class="border-b border-[#ded7cb] last:border-0">
                            <th scope="row" class="py-2 text-left font-medium">{{ product.name }}<span v-if="product.sold_out_days" class="block text-xs font-normal text-[#ad3b19]">Sold out on {{ product.sold_out_days }} past {{ product.sold_out_days === 1 ? 'date' : 'dates' }}; those dates count as busy days</span></th><td class="px-2 text-right font-bold tabular-nums">{{ product.suggested }}</td><td class="text-right tabular-nums">{{ product.busy }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="mt-3 text-sm text-[#68665f]">There isn’t enough paid order history to estimate product quantities for this day.</p>
            </section>
            <ForecastAccuracy v-if="accuracy" :accuracy="accuracy" />
        </template>
    </main>
</template>
