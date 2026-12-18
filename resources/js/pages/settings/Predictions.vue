<script setup lang="ts">
import api from '@/utils/api';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Settings', href: '/settings/profile' },
            { title: 'Predictions', href: '/settings/predictions' },
        ],
    },
});

type Policy = {
    rain_cap_pct: number;
    wet_hours: number;
    min_wet_samples: number;
    calibration_pct: number;
    tolerance_pct: number;
};
type Score = { n: number; mae: number | null; bias: number | null; hits: number };
type Group = { from: string | null; to: string | null; saved: Score; candidate: Score };
type Preview = {
    groups: Record<string, Group>;
    rain_caps: { cap: number; early: Score; later: Score }[];
    affected_live_dates: number;
};
const props = defineProps<{ saved: Policy }>();
const form = useForm<Policy>({ ...props.saved });
const result = ref<Preview | null>(null);
const compared = ref('');
const pending = ref(false);
const error = ref('');
const savedMessage = ref('');
const controls: { key: keyof Policy; label: string; min: number; max: number; help: string }[] = [
    { key: 'rain_cap_pct', label: 'Maximum automatic rain cut (%)', min: 0, max: 40, help: 'Set 0 to keep the rain warning but turn off the separate sales cut.' },
    { key: 'wet_hours', label: 'Minimum rainy service hours', min: 3, max: 6, help: 'An hourly forecast must meet this threshold before the separate rain rule can apply.' },
    { key: 'min_wet_samples', label: 'Minimum comparable wet days', min: 3, max: 20, help: 'Require this much past evidence before reducing a forecast for rain.' },
    { key: 'calibration_pct', label: 'Overall sales adjustment (%)', min: -15, max: 15, help: 'Use 0 unless a consistent bias holds up on later dates.' },
    { key: 'tolerance_pct', label: 'Hit tolerance (%)', min: 5, max: 30, help: 'Changes the hit label for newly saved forecasts, not accuracy or forecast amounts.' },
];
const labels: Record<string, string> = {
    replay_train: 'June–October replay (tuning)',
    replay_holdout: 'November replay (holdout)',
    replay_december: 'December replay (longer lead)',
    live_early: 'Saved live forecasts (first week)',
    live_later: 'Saved live forecasts (later dates)',
};
const currency = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
const money = (value: number | null) => value === null ? '—' : currency.format(value);
async function preview() {
    pending.value = true;
    result.value = null;
    error.value = '';
    const data = form.data();
    try {
        result.value = (await api.post('/settings/predictions/compare', data)).data;
        compared.value = JSON.stringify(data);
    } catch (e: any) {
        error.value = e.response?.data?.message ?? 'Could not load the replay comparison.';
    } finally {
        pending.value = false;
    }
}
function save() {
    savedMessage.value = '';
    form.patch('/settings/predictions', {
        preserveScroll: true,
        onSuccess: () => { savedMessage.value = 'Prediction settings saved. Existing live snapshots were not changed.'; },
    });
}
</script>

<template>
    <Head title="Prediction settings" />
    <div class="space-y-6">
        <div>
            <h2 class="text-lg font-semibold">Prediction settings</h2>
            <p class="text-sm text-muted-foreground">Adjust how Bypass Grill forecasts sales. Compare against paid sales before saving.</p>
        </div>

        <form class="space-y-5 rounded-xl border bg-card p-5" @submit.prevent="save">
            <div class="grid gap-5 sm:grid-cols-2">
                <div v-for="control in controls" :key="control.key">
                    <label :for="control.key" class="block text-sm font-medium">{{ control.label }}</label>
                    <input :id="control.key" v-model.number="form[control.key]" type="number" inputmode="numeric" :min="control.min" :max="control.max" step="1" required
                        class="mt-1 min-h-11 w-full rounded-lg border bg-background px-3 text-sm focus:outline-primary"
                        :aria-describedby="control.key + '-help'" />
                    <p :id="control.key + '-help'" class="mt-1 text-xs text-muted-foreground">{{ control.help }}</p>
                    <p v-if="form.errors[control.key]" class="text-sm text-destructive">{{ form.errors[control.key] }}</p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" :disabled="pending" class="min-h-11 rounded-lg border px-4 text-sm font-medium" @click="preview">{{ pending ? 'Comparing…' : 'Preview replay comparison' }}</button>
                <button type="submit" :disabled="form.processing" class="min-h-11 rounded-lg bg-primary px-4 text-sm font-medium text-primary-foreground">Save settings</button>
                <Link href="/reports?tab=predictions" class="inline-flex min-h-11 items-center px-2 text-sm underline">Open Predictions report</Link>
            </div>
            <p v-if="savedMessage" role="status" class="text-sm">{{ savedMessage }}</p>
            <p v-if="error" role="alert" class="text-sm text-destructive">{{ error }}</p>
        </form>

        <section v-if="result" class="space-y-4 rounded-xl border bg-card p-5" aria-live="polite">
            <h3 class="font-semibold">Replay comparison</h3>
            <p v-if="compared !== JSON.stringify(form.data())" class="text-sm text-muted-foreground">Inputs changed. Run the comparison again for the current draft.</p>
            <p class="text-sm text-muted-foreground">Average miss means average absolute peso error. Historical replay has no archived hourly rain outlook. Saved live forecasts test rain caps separately. The preview can remove or cap an existing rain cut, but cannot reconstruct new cuts or changes to the wet-day training threshold. Stockouts can cap sales.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <div v-for="(group, key) in result.groups" :key="key" class="rounded-lg border p-3">
                    <p class="text-sm font-semibold">{{ labels[key] ?? key }}</p>
                    <p class="text-xs text-muted-foreground">{{ group.from ?? 'No dates' }}<template v-if="group.to"> to {{ group.to }}</template> · {{ group.saved.n }} days</p>
                    <p class="mt-2 text-sm">Saved: {{ money(group.saved.mae) }} · Draft: {{ money(group.candidate.mae) }}</p>
                </div>
            </div>
            <p class="text-sm font-semibold">Rain cap trials · {{ result.affected_live_dates }} saved live days with an eligible rain cut</p>
            <ul class="space-y-1 text-sm">
                <li v-for="row in result.rain_caps" :key="row.cap">
                    {{ row.cap }}% cap: {{ money(row.early.mae) }} first week · {{ money(row.later.mae) }} later dates
                </li>
            </ul>
        </section>
    </div>
</template>
