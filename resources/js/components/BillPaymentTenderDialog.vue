<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import api from '@/utils/api';

interface Tender {
    id: number;
    name: string;
}

const open = ref(false);
const label = ref('');
const tenders = ref<Tender[]>([]);
const selected = ref<number | ''>('');
const loading = ref(false);
const loadFailed = ref(false);
let resolveChoice: ((id: number | null) => void) | undefined;
let request = 0;
let trigger: HTMLElement | null = null;

async function loadTenders() {
    const current = ++request;
    loading.value = true;
    loadFailed.value = false;
    try {
        const { data } = await api.get<Tender[]>('/api/v1/payment-tenders');
        if (current === request) tenders.value = data;
    } catch {
        if (current === request) loadFailed.value = true;
    } finally {
        if (current === request) loading.value = false;
    }
}

function choose(paymentLabel: string): Promise<number | null> {
    if (open.value) return Promise.resolve(null);
    trigger =
        document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
    label.value = paymentLabel;
    selected.value = '';
    tenders.value = [];
    open.value = true;
    void loadTenders();

    return new Promise((resolve) => {
        resolveChoice = resolve;
    });
}

function finish(id: number | null) {
    ++request;
    open.value = false;
    const complete = resolveChoice;
    resolveChoice = undefined;
    complete?.(id);
}

function confirmTender() {
    if (
        !loading.value &&
        tenders.value.some((tender) => tender.id === selected.value)
    ) {
        finish(Number(selected.value));
    }
}

function restoreFocus(event: Event) {
    event.preventDefault();
    trigger?.focus();
    trigger = null;
}

onBeforeUnmount(() => finish(null));
defineExpose({ choose });
</script>

<template>
    <Dialog
        :open="open"
        @update:open="
            (value) => {
                if (!value) finish(null);
            }
        "
    >
        <DialogContent @close-auto-focus="restoreFocus">
            <DialogHeader>
                <DialogTitle>Mark as paid</DialogTitle>
                <DialogDescription>
                    {{ label }}. Choose the payment method actually used. This
                    records a bill expense in the ledger.
                </DialogDescription>
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="confirmTender">
                <p
                    v-if="loading"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    Loading payment methods…
                </p>
                <p
                    v-else-if="loadFailed"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    Couldn’t load payment methods. No payment has been recorded.
                </p>
                <p
                    v-else-if="!tenders.length"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    No active payment methods. Enable one in Settings → Payment
                    Tenders first.
                </p>
                <label v-else class="grid gap-2 text-sm font-medium">
                    Payment method
                    <select
                        v-model="selected"
                        required
                        class="h-10 w-full rounded-md border border-input bg-background px-3"
                    >
                        <option disabled value="">
                            Select a payment method
                        </option>
                        <option
                            v-for="tender in tenders"
                            :key="tender.id"
                            :value="tender.id"
                        >
                            {{ tender.name }}
                        </option>
                    </select>
                </label>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="finish(null)"
                        >Cancel</Button
                    >
                    <Button v-if="loadFailed" type="button" @click="loadTenders"
                        >Retry</Button
                    >
                    <Button
                        v-else
                        type="submit"
                        :disabled="loading || selected === ''"
                        >Record payment</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
