<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import api from '@/utils/api';

type Prediction = {
    date: string; as_of: string; estimate: number | null; actual: number | null;
    error: number | null; baseline_error: number | null; sample_days: number;
    result: 'hit' | 'miss' | 'no_sales_record' | 'no_estimate' | 'pending';
    payday_distance: number; rain_chance: number | null;
    special_day: SpecialDay | null; uplift: number | null; model_version: string;
    range_low: number | null; range_high: number | null;
    observed_rain_mm: number | null; weather_source: 'forecast' | 'history' | 'unavailable';
    sold_out?: boolean | null;
    forecast_rainy_hours?: number | null; rain_factor?: number | null;
    learned_factor?: number | null; learner_setup?: string | null; learner_accuracy?: number | null;
    note?: { tags: string[]; note: string | null; unusual: boolean } | null;
};
type NoteOption = { key: string; label: string; leaves_out: boolean };
type SpecialDay = 'thirteenth_month' | 'payday_long_weekend' | 'long_weekend' | 'holiday' | 'near_payday';
type Report = {
    hits: number; misses: number; no_estimate: number; in_range: number; ranged: number; mean_error: number | null; mean_bias: number | null; baseline_mean_error: number | null;
    sold_out?: number; sold_out_misses?: number; note_options?: NoteOption[];
    first_run: string | null; last_run: string | null; run_days: number; tolerance_pct: number; scored_tolerance_min?: number | null; scored_tolerance_max?: number | null; can_run_replay: boolean;
    predictions: { data: Prediction[]; current_page: number; last_page: number };
};

const type = ref<'replay' | 'live'>('replay');
const asOf = ref('');
const page = ref(1);
const refresh = ref(0);
const report = ref<Report>();
const loadError = ref(false);
const running = ref(false);
const exporting = ref(false);
const replayStatus = ref('');
const shareFrom = ref('');
const shareTo = ref('');
const shareUrl = ref('');
const shareStatus = ref('');
const sharing = ref(false);
watch([shareFrom, shareTo], () => {
    shareUrl.value = '';
    shareStatus.value = '';
});
async function createSalesLink() {
    sharing.value = true;
    shareUrl.value = '';
    shareStatus.value = '';
    try {
        const { data } = await api.post<{ url: string }>('/reports/daily-sales/share', {
            from: shareFrom.value, to: shareTo.value,
        });
        shareUrl.value = data.url;
        shareStatus.value = 'Link created. It expires in one hour.';
    } catch {
        shareStatus.value = 'Could not create a link. Use an inclusive range of up to 366 completed dates.';
    } finally {
        sharing.value = false;
    }
}
async function copySalesLink() {
    try {
        await navigator.clipboard.writeText(shareUrl.value);
        shareStatus.value = 'Link copied. Share it only with your intended recipient.';
    } catch {
        shareStatus.value = 'Select the URL and copy it manually.';
    }
}
const pesos = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (value: number | null) => value === null ? '—' : pesos.format(value);
const monthDay = new Intl.DateTimeFormat('en-PH', { month: 'short', day: 'numeric', timeZone: 'UTC' });
const dayLabel = (date: string) => monthDay.format(new Date(date + 'T00:00:00Z'));
const specialLabel: Record<SpecialDay, string> = {
    thirteenth_month: '13th-month / bonus season', payday_long_weekend: 'Payday + long weekend', long_weekend: 'Long weekend', holiday: 'Holiday', near_payday: 'Near payday',
};
const pct = (uplift: number) => `${uplift >= 1 ? '+' : '−'}${Math.round(Math.abs(uplift - 1) * 100)}%`;
// Admins can note a past night (closed early, short-staffed…) so it is explained and left out of training
const editing = ref<string | null>(null);
const noteTags = ref<string[]>([]);
const noteText = ref('');
const noteSaving = ref(false);
const noteLabel = (key: string) => report.value?.note_options?.find((option) => option.key === key)?.label ?? key;
function editNote(row: Prediction) {
    editing.value = row.date;
    noteTags.value = row.note ? [...row.note.tags] : [];
    noteText.value = row.note?.note ?? '';
}
function toggleTag(key: string) {
    if (noteTags.value.includes(key)) {
        noteTags.value = noteTags.value.filter((tag) => tag !== key);
    } else if (key === 'nothing_unusual') {
        noteTags.value = [key];
    } else {
        noteTags.value = [...noteTags.value.filter((tag) => tag !== 'nothing_unusual'), key];
    }
}
async function saveNote(row: Prediction) {
    noteSaving.value = true;

    try {
        const { data } = await api.post<{ note: Prediction['note'] }>('/api/v1/service-day-notes', {
            date: row.date, tags: noteTags.value, note: noteText.value.trim() || null,
        });
        row.note = data.note;
        editing.value = null;
    } catch {
        replayStatus.value = 'Could not save the note. Try again.';
    } finally {
        noteSaving.value = false;
    }
}
const status = { hit: 'Hit', miss: 'Miss', no_sales_record: 'Closed / no sales', no_estimate: 'No estimate', pending: 'Pending' };

watch([type, asOf, page, refresh], async ([mode, date, current], _old, onCleanup) => {
    report.value = undefined;
    loadError.value = false;
    const request = new AbortController();
    onCleanup(() => request.abort());
    try {
        const { data } = await api.get<Report>('/api/v1/reports/predictions', {
            params: { type: mode, as_of: date || undefined, page: current },
            signal: request.signal, timeout: 15000,
        });
        if (!request.signal.aborted) report.value = data;
    } catch {
        if (!request.signal.aborted) loadError.value = true;
    }
}, { immediate: true });

async function exportCsv() {
    exporting.value = true;

    try {
        const { data } = await api.get<Blob>('/api/v1/reports/predictions/export', {
            params: { type: type.value, as_of: asOf.value || undefined }, responseType: 'blob', timeout: 30000,
        });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(data);
        link.download = `predictions-${type.value}-${asOf.value || 'latest'}.csv`;
        link.click();
        URL.revokeObjectURL(link.href);
    } catch {
        replayStatus.value = 'Could not export the predictions. Try again.';
    } finally {
        exporting.value = false;
    }
}

// The replay is complete once it reaches its last day; after that the button rebuilds it instead.
const replayComplete = computed(() => report.value?.last_run === '2026-11-28');

async function replay() {
    const fresh = replayComplete.value;

    if (fresh && !confirm('Re-run the June replay?\n\nThis rebuilds every saved replay forecast from the sales recorded now and replaces the current results.')) {
        return;
    }

    running.value = true;
    replayStatus.value = '';
    try {
        const { data } = await api.post<{ saved: number; replaced: number; through: string }>(
            '/api/v1/reports/predictions/replay', { fresh }, { timeout: 90000 },
        );
        replayStatus.value = data.saved
            ? `${fresh ? 'Re-ran the replay: saved' : 'Saved'} ${data.saved.toLocaleString('en-PH')} replay forecasts through ${data.through}.`
            : `Replay already saved through ${data.through}.`;
        asOf.value = '';
        page.value = 1;
        refresh.value++;
    } catch {
        replayStatus.value = 'Replay could not be confirmed. Refresh the report to check whether it finished.';
    } finally {
        running.value = false;
    }
}

const chartRows = computed(() => (report.value?.predictions.data ?? []).slice().sort((a, b) => a.date.localeCompare(b.date)));
const chartAmounts = computed(() => chartRows.value.flatMap(row => [row.estimate, row.actual]).filter(value => value !== null));
const chartBottom = computed(() => Math.min(0, ...chartAmounts.value));
const chartTop = computed(() => Math.max(1, ...chartAmounts.value));
const chartWidth = computed(() => Math.max(1, chartRows.value.length) * 66);
const plot = (value: number) => 120 - (value - chartBottom.value) / (chartTop.value - chartBottom.value) * 120;
function trace(name: 'estimate' | 'actual') {
    let connected = false;
    return chartRows.value.map((row, i) => {
        const value = row[name];
        if (value === null) {
            connected = false;
            return '';
        }
        const segment = `${connected ? 'L' : 'M'}${i * 66 + 33},${plot(value)}`;
        connected = true;
        return segment;
    }).join(' ');
}
</script>

<template>
    <section class="grid min-w-0 gap-3" aria-label="Prediction results">
        <div class="rounded-lg border bg-card p-4">
            <h2 class="text-lg font-bold">Predictions</h2>
            <div class="mt-2 flex flex-wrap items-end gap-3">
                <div class="flex gap-1" aria-label="Forecast source">
                    <button v-for="mode in (['replay', 'live'] as const)" :key="mode" type="button"
                        :aria-pressed="type === mode" class="min-h-11 rounded border px-3 text-sm aria-pressed:bg-muted aria-pressed:font-bold"
                        @click="type = mode; page = 1; asOf = ''">{{ mode === 'replay' ? 'June replay' : 'Live forecasts' }}</button>
                </div>
                <label class="grid gap-1 text-xs font-semibold">Forecast as of
                    <input v-model="asOf" type="date" :min="report?.first_run ?? undefined" :max="report?.last_run ?? undefined"
                        class="min-h-11 rounded border bg-background px-2 text-sm" @change="page = 1" />
                </label>
                <button v-if="asOf" type="button" class="min-h-11 text-sm text-[#ad3b19] underline" @click="asOf = ''; page = 1">Latest per service date</button>
                <button type="button" class="min-h-11 rounded border px-3 text-sm font-semibold disabled:opacity-60" :disabled="exporting" @click="exportCsv">
                    {{ exporting ? 'Exporting…' : 'Export CSV' }}</button>
            </div>
            <p class="mt-2 text-sm text-muted-foreground">
                {{ type === 'replay'
                    ? 'Simulated daily from June 1, 2026. Each forecast uses sales already recorded before that date. Earlier rain observations inform the historical outlook.'
                    : 'Forecasts saved by the daily production batch.' }}
            </p>
            <p v-if="report" class="mt-1 text-xs text-muted-foreground">
                {{ report.first_run ? `${report.first_run} to ${report.last_run} · ${report.run_days} forecast runs` : 'No forecast runs saved yet.' }}
            </p>
            <button v-if="type === 'replay' && report?.can_run_replay" type="button"
                class="mt-2 min-h-11 rounded bg-[#ad3b19] px-3 text-sm font-bold text-white disabled:opacity-60"
                :disabled="running" @click="replay">
                {{ running ? 'Running replay…' : replayComplete ? 'Re-run replay' : 'Run June replay' }}</button>
            <p v-if="type === 'replay' && report?.can_run_replay && replayComplete && !running" class="mt-1 text-xs text-muted-foreground">
                Rebuilds the replay from the sales recorded now. Takes up to a minute.</p>
            <p v-if="replayStatus" role="status" class="mt-1 text-sm">{{ replayStatus }}</p>
            <details v-if="report?.can_run_replay" class="mt-3 rounded border p-3">
                <summary class="cursor-pointer text-sm font-semibold">Share daily net sales</summary>
                <p class="mt-2 text-xs text-muted-foreground">Anyone with the link can see the daily totals for the selected dates for one hour. It does not show orders or customer details.</p>
                <form class="mt-2 flex flex-wrap items-end gap-2" @submit.prevent="createSalesLink">
                    <label class="grid gap-1 text-xs font-semibold">From
                        <input v-model="shareFrom" type="date" required :disabled="sharing" class="min-h-11 rounded border bg-background px-2 text-sm" />
                    </label>
                    <label class="grid gap-1 text-xs font-semibold">To
                        <input v-model="shareTo" type="date" required :min="shareFrom || undefined" :disabled="sharing" class="min-h-11 rounded border bg-background px-2 text-sm" />
                    </label>
                    <button type="submit" :disabled="sharing" class="min-h-11 rounded border px-3 text-sm font-semibold disabled:opacity-60">
                        {{ sharing ? 'Creating…' : 'Create 1-hour link' }}
                    </button>
                </form>
                <div v-if="shareUrl" class="mt-2 flex flex-wrap items-end gap-2">
                    <label class="grid min-w-0 flex-1 gap-1 text-xs font-semibold">Sales link
                        <input :value="shareUrl" readonly class="min-h-11 min-w-0 rounded border bg-background px-2 text-sm" />
                    </label>
                    <button type="button" class="min-h-11 rounded border px-3 text-sm" @click="copySalesLink">Copy link</button>
                </div>
                <p v-if="shareStatus" role="status" class="mt-2 text-sm">{{ shareStatus }}</p>
            </details>
        </div>

        <template v-if="report">
            <dl class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-6">
                <div class="rounded border bg-card p-3"><dt class="text-sm">Hits</dt><dd class="text-lg font-bold">{{ report.hits }} / {{ report.hits + report.misses }}</dd></div>
                <div class="rounded border bg-card p-3"><dt class="text-sm">Misses</dt><dd class="text-lg font-bold">{{ report.misses }}</dd></div>
                <div class="rounded border bg-card p-3"><dt class="text-sm">Average absolute error</dt><dd class="text-lg font-bold">{{ money(report.mean_error) }}</dd></div>
                <div class="rounded border bg-card p-3"><dt class="text-sm">Weekday baseline error</dt><dd class="text-lg font-bold">{{ money(report.baseline_mean_error) }}</dd></div>
                <div class="rounded border bg-card p-3"><dt class="text-sm">In likely range</dt>
                    <dd class="text-lg font-bold">{{ report.ranged ? `${report.in_range} / ${report.ranged}` : '—' }}</dd>
                    <dd class="text-xs text-muted-foreground">Aims for about 6 in 10</dd>
                </div>
                <div class="rounded border bg-card p-3"><dt class="text-sm">Average bias</dt>
                    <dd class="text-lg font-bold">{{ money(report.mean_bias) }}</dd>
                    <dd v-if="report.mean_bias" class="text-xs text-muted-foreground">
                        {{ report.mean_bias > 0 ? 'Forecasts usually run low' : 'Forecasts usually run high' }}</dd>
                </div>
            </dl>
            <p v-if="asOf && !report.hits && !report.misses && !report.no_estimate" role="note"
                class="rounded border border-dashed p-3 text-sm text-muted-foreground">
                Forecasts made on {{ dayLabel(asOf) }} are for that day and the days after it, which haven't been scored yet.
                Pick an earlier date, or use <button type="button" class="text-[#ad3b19] underline" @click="asOf = ''; page = 1">latest per service date</button>
                to see how each day's forecast turned out.</p>
            <p class="text-sm text-muted-foreground">A hit is within {{ report.scored_tolerance_min ?? report.tolerance_pct }}<template v-if="report.scored_tolerance_max != null && report.scored_tolerance_max !== report.scored_tolerance_min">–{{ report.scored_tolerance_max }}</template>% of the estimate (threshold saved with each forecast). The likely range is where most past days landed around a similar forecast, so it shows how far a normal day can swing.
                {{ report.no_estimate }} completed dates had sales but too little history for an estimate. Days the store was closed are left out of training and scoring.
                <template v-if="report.sold_out"> {{ report.sold_out }} scored dates sold out of something with service time left ({{ report.sold_out_misses }} of them misses): sales there were capped by stock, not demand.</template></p>
            <div v-if="chartAmounts.length" class="min-w-0 rounded-lg border bg-card p-4">
                <h3 class="font-bold">Forecast vs. actual net sales</h3>
                <p class="mt-1 text-xs text-muted-foreground">Orange forecast · blue actual · {{ money(chartBottom) }}–{{ money(chartTop) }}</p>
                <div class="mt-2 min-w-0 overflow-x-auto pb-1">
                    <div :style="{ width: chartWidth + 'px' }">
                        <svg role="img" aria-label="Forecast and actual sales for the dates on this page" class="block w-full overflow-visible" :viewBox="'0 0 ' + chartWidth + ' 120'" height="120">
                            <line v-for="y in [30, 60, 90, 120]" :key="y" x1="0" :x2="chartWidth" :y1="y" :y2="y" stroke="#ded7cb" />
                            <path :d="trace('estimate')" fill="none" stroke="#ad3b19" stroke-width="2" />
                            <path :d="trace('actual')" fill="none" stroke="#285c81" stroke-width="2" />
                            <g v-for="(row, i) in chartRows" :key="row.date">
                                <circle v-if="row.estimate !== null" :cx="i * 66 + 33" :cy="plot(row.estimate)" r="3" fill="#ad3b19" />
                                <circle v-if="row.actual !== null" :cx="i * 66 + 33" :cy="plot(row.actual)" r="3" fill="#285c81" />
                            </g>
                        </svg>
                        <div class="mt-1 flex text-center text-xs text-muted-foreground">
                            <time v-for="row in chartRows" :key="row.date" :datetime="row.date" class="w-[66px] shrink-0">{{ dayLabel(row.date) }}</time>
                        </div>
                    </div>
                </div>
            </div>
            <div v-if="report.predictions.data.length" class="grid gap-2 sm:grid-cols-2">
                <article v-for="row in report.predictions.data" :key="row.date" class="rounded border bg-card p-3 text-sm">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <strong>{{ row.date }}
                            <span v-if="row.special_day" class="ml-1 rounded bg-[#f2e5d8] px-1.5 py-0.5 text-xs font-bold text-[#ad3b19]">
                                {{ specialLabel[row.special_day] }}<template v-if="row.uplift !== null">{{ ' ' + pct(row.uplift) }}</template></span></strong>
                        <span class="font-semibold" :class="row.result === 'hit' ? 'text-emerald-800' : row.result === 'miss' ? 'text-[#ad3b19]' : 'text-muted-foreground'">{{ status[row.result] }}</span>
                    </div>
                    <p class="text-xs text-muted-foreground">As of {{ row.as_of }} · {{ row.sample_days }} training dates for this weekday</p>
                    <dl class="mt-2 grid grid-cols-2 gap-2">
                        <div><dt>Forecast</dt><dd class="font-bold">{{ money(row.estimate) }}</dd>
                            <dd v-if="row.range_low !== null && row.range_high !== null" class="text-xs text-muted-foreground">Likely {{ money(row.range_low) }}–{{ money(row.range_high) }}</dd></div>
                        <div><dt>Actual</dt><dd class="font-bold">{{ money(row.actual) }}</dd></div>
                        <div><dt>Actual minus forecast</dt><dd>{{ money(row.error) }}</dd></div>
                        <div><dt>Weekday baseline error</dt><dd>{{ money(row.baseline_error === null ? null : Math.abs(row.baseline_error)) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-muted-foreground">{{ row.payday_distance }} days from payday ·
                        {{ row.weather_source === 'history' ? 'Historical rain frequency' : 'Rain outlook' }}
                        {{ row.rain_chance === null ? '—' : Math.round(row.rain_chance) + '%' }} ·
                        Observed rain {{ row.observed_rain_mm === null ? '—' : row.observed_rain_mm + ' mm' }}<template v-if="row.sold_out"> ·
                        <strong class="text-[#ad3b19]">Sold out</strong></template><template v-if="row.rain_factor"> ·
                        Rain all evening expected ({{ row.forecast_rainy_hours }} h), lowered {{ pct(row.rain_factor) }}</template><template v-if="row.learned_factor"> ·
                        Learned correction {{ pct(row.learned_factor) }}</template><template v-if="row.learner_accuracy != null"> ·
                        Learner {{ row.learner_setup === 'off' ? 'off' : row.learner_setup }}, {{ row.learner_accuracy }}% on recent dates</template>
                    </p>
                    <p v-if="row.note && editing !== row.date" class="mt-2 rounded bg-[#f6f2e9] p-2 text-xs">
                        <strong>Night note:</strong> {{ row.note.tags.map(noteLabel).join(', ') }}<template v-if="row.note.note"> — {{ row.note.note }}</template>
                        <span v-if="row.note.unusual" class="text-muted-foreground"> · left out of training</span>
                    </p>
                    <template v-if="report.can_run_replay && report.note_options && row.result !== 'pending'">
                        <button v-if="editing !== row.date" type="button" class="mt-2 min-h-11 text-xs font-semibold text-[#ad3b19] underline" @click="editNote(row)">
                            {{ row.note ? 'Edit night note' : 'Add night note' }}</button>
                        <form v-else class="mt-2 grid gap-2" @submit.prevent="saveNote(row)">
                            <div class="flex flex-wrap gap-1.5" role="group" :aria-label="`What happened on ${row.date}`">
                                <button v-for="option in report.note_options" :key="option.key" type="button" :aria-pressed="noteTags.includes(option.key)"
                                    class="min-h-9 rounded-full border px-2.5 text-xs aria-pressed:border-[#ad3b19] aria-pressed:bg-[#f2e5d8] aria-pressed:text-[#ad3b19]"
                                    @click="toggleTag(option.key)">{{ option.label }}</button>
                            </div>
                            <label class="grid gap-1 text-xs">Details (optional)
                                <input v-model="noteText" type="text" maxlength="500" class="min-h-10 rounded border px-2 text-sm" /></label>
                            <div class="flex gap-2">
                                <button type="submit" :disabled="noteSaving || !noteTags.length" class="min-h-10 rounded border px-3 text-xs font-semibold disabled:opacity-50">
                                    {{ noteSaving ? 'Saving…' : 'Save note' }}</button>
                                <button type="button" class="min-h-10 px-2 text-xs underline" @click="editing = null">Cancel</button>
                            </div>
                        </form>
                    </template>
                </article>
            </div>
            <p v-else class="rounded border bg-card p-4 text-sm">No predictions for this view.</p>
            <nav v-if="report.predictions.last_page > 1" aria-label="Prediction pages" class="flex items-center justify-between gap-2">
                <button type="button" :disabled="page <= 1" class="min-h-11 rounded border px-3 disabled:opacity-50" @click="page--">Previous</button>
                <span class="text-sm">{{ page }} / {{ report.predictions.last_page }}</span>
                <button type="button" :disabled="page >= report.predictions.last_page" class="min-h-11 rounded border px-3 disabled:opacity-50" @click="page++">Next</button>
            </nav>
            <a v-if="report.predictions.data.some(row => row.rain_chance !== null || row.observed_rain_mm !== null)"
                href="https://www.visualcrossing.com/" target="_blank" rel="noopener noreferrer" class="w-fit text-xs text-[#ad3b19] underline">Weather Data Provided by Visual Crossing</a>
        </template>
        <p v-else role="status" class="rounded border bg-card p-4 text-sm">
            <template v-if="loadError">Could not load predictions. <button type="button" class="min-h-11 text-[#ad3b19] underline" @click="refresh++">Try again</button></template>
            <template v-else>Loading predictions…</template>
        </p>
    </section>
</template>
