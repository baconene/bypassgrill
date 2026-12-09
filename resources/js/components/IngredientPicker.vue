<script setup lang="ts">
import { Check, ChevronDown, Search, X } from 'lucide-vue-next';
import { computed, nextTick, ref, useId, watch } from 'vue';
import type { PickableIngredient } from './RecipeBuilder.vue';

/**
 * Type-to-search ingredient picker. A long inventory makes a native <select>
 * a scroll hunt on a phone, so this filters as you type and keeps the same
 * Food / Ingredients grouping the select had.
 */
const props = defineProps<{
    items: PickableIngredient[];
    /** Ids already used by other rows: still pickable, but marked. */
    usedIds?: number[];
    label?: string;
}>();

const model = defineModel<number>({ required: true });
const emit = defineEmits<{ picked: [item: PickableIngredient] }>();

const id = useId();
const open = ref(false);
const query = ref('');
const active = ref(0);
const input = ref<HTMLInputElement | null>(null);
const list = ref<HTMLElement | null>(null);

const selected = computed(() => props.items.find((i) => i.id === model.value));

const norm = (s: string) => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

// Every word typed must appear somewhere in the name, so "pork bel" finds
// "Pork Belly (raw)". Names that start with the query come first.
const matches = computed(() => {
    const words = norm(query.value).split(/\s+/).filter(Boolean);
    const hits = props.items.filter((i) => {
        const name = norm(i.name);

        return words.every((w) => name.includes(w));
    });
    const first = words[0] ?? '';

    return hits.sort((a, b) => {
        const as = norm(a.name).startsWith(first) ? 0 : 1;
        const bs = norm(b.name).startsWith(first) ? 0 : 1;

        return as - bs || a.name.localeCompare(b.name);
    });
});

const groups = computed(() => {
    const food = matches.value.filter((i) => i.item_type === 'food');
    const raw = matches.value.filter((i) => i.item_type !== 'food');

    return [
        { label: 'Food', items: food },
        { label: 'Ingredients', items: raw },
    ].filter((g) => g.items.length);
});

// Flat order the arrow keys walk through, matching what is on screen.
const flat = computed(() => groups.value.flatMap((g) => g.items));

watch(query, () => (active.value = 0));

function show() {
    if (open.value) {
        return;
    }

    open.value = true;
    query.value = '';
    const at = flat.value.findIndex((i) => i.id === model.value);
    active.value = Math.max(0, at);
    nextTick(scrollActive);
}

function close() {
    open.value = false;
    query.value = '';
}

function pick(item: PickableIngredient) {
    model.value = item.id;
    emit('picked', item);
    close();
    input.value?.blur();
}

function scrollActive() {
    list.value?.querySelector<HTMLElement>(`[data-index="${active.value}"]`)?.scrollIntoView({ block: 'nearest' });
}

function onKey(e: KeyboardEvent) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();

        if (!open.value) {
            show();

            return;
        }

        const n = flat.value.length;

        if (n) {
            active.value = (active.value + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
            nextTick(scrollActive);
        }
    } else if (e.key === 'Enter') {
        if (open.value && flat.value[active.value]) {
            e.preventDefault();
            pick(flat.value[active.value]);
        }
    } else if (e.key === 'Escape') {
        if (open.value) {
            // Close the list only, not the whole product sheet.
            e.stopPropagation();
            close();
        }
    } else if (e.key === 'Tab') {
        close();
    }
}

// Let a tap on an option land before the blur closes the list.
function onBlur() {
    setTimeout(() => {
        if (document.activeElement !== input.value) {
            close();
        }
    }, 120);
}

const display = computed(() =>
    open.value ? query.value : selected.value ? `${selected.value.name} (${selected.value.unit})` : '',
);

const indexOf = (item: PickableIngredient) => flat.value.indexOf(item);
</script>

<template>
    <div class="relative min-w-0">
        <div class="relative">
            <Search class="pointer-events-none absolute top-1/2 left-2.5 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground" />
            <input
                ref="input"
                type="text"
                role="combobox"
                autocomplete="off"
                :aria-label="label ?? 'Ingredient'"
                :aria-expanded="open"
                :aria-controls="`${id}-list`"
                :aria-activedescendant="open && flat[active] ? `${id}-opt-${flat[active].id}` : undefined"
                :value="display"
                :placeholder="open && selected ? `${selected.name}…` : 'Search ingredient…'"
                class="min-h-11 w-full rounded-md border bg-background py-1.5 pr-8 pl-8 text-xs focus:ring-1 focus:ring-primary focus:outline-none"
                :class="!selected && !open ? 'text-muted-foreground' : ''"
                @focus="show"
                @click="show"
                @input="query = ($event.target as HTMLInputElement).value; open = true"
                @keydown="onKey"
                @blur="onBlur"
            />
            <button
                v-if="open && query"
                type="button"
                tabindex="-1"
                aria-label="Clear search"
                class="absolute top-1/2 right-1 flex !min-h-0 h-8 w-8 -translate-y-1/2 items-center justify-center text-muted-foreground"
                @mousedown.prevent="query = ''"
            >
                <X class="h-3.5 w-3.5" />
            </button>
            <ChevronDown
                v-else
                class="pointer-events-none absolute top-1/2 right-2.5 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground"
            />
        </div>

        <div
            v-if="open"
            :id="`${id}-list`"
            ref="list"
            role="listbox"
            class="ingredient-picker-list absolute right-0 left-0 z-30 mt-1 max-h-64 overflow-y-auto rounded-md border bg-background py-1 shadow-lg"
            @mousedown.prevent
        >
            <p v-if="!flat.length" class="px-3 py-3 text-xs text-muted-foreground">
                No ingredient matches “{{ query }}”.
            </p>
            <template v-for="g in groups" :key="g.label">
                <p class="px-3 pt-2 pb-1 text-[10px] font-bold tracking-wider text-muted-foreground uppercase">
                    {{ g.label }}
                </p>
                <div
                    v-for="item in g.items"
                    :id="`${id}-opt-${item.id}`"
                    :key="item.id"
                    role="option"
                    :data-index="indexOf(item)"
                    :aria-selected="item.id === model"
                    class="flex min-h-11 cursor-pointer items-center gap-2 px-3 py-2 text-xs"
                    :class="indexOf(item) === active ? 'bg-muted' : ''"
                    @mouseenter="active = indexOf(item)"
                    @click="pick(item)"
                >
                    <Check class="h-3.5 w-3.5 shrink-0" :class="item.id === model ? 'text-primary' : 'invisible'" />
                    <span class="min-w-0 flex-1 truncate">{{ item.name }}</span>
                    <span
                        v-if="usedIds?.includes(item.id) && item.id !== model"
                        class="shrink-0 rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800"
                    >Added</span>
                    <span class="shrink-0 text-muted-foreground">{{ item.unit }}</span>
                </div>
            </template>
        </div>
    </div>
</template>
