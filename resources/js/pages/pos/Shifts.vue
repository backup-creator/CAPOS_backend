<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';

type Shift = { id: number; uuid: string; cashier: { name: string }; opened_at: string; closed_at: string | null; opening_cash: string; total_cash_sales: string; total_ewallet_sales: string; total_cash_in: string; total_cash_out: string; expected_cash: string; actual_cash: string | null; short_over: string | null; status: string };
type StoreOption = { store_uuid: string; name: string };
type Page<T> = { data: T[]; links: Array<{ url: string | null; label: string; active: boolean }> };
defineProps<{
    shifts: Page<Shift>;
    reportsLevel: string;
    stores: StoreOption[];
    selectedStoreUuid: string;
}>();
const actualCash = reactive<Record<number, number>>({});
const shiftPin = reactive<Record<number, string>>({});
function closeShift(shift: Shift) {
    router.post(`/shifts/${shift.id}/close`, { actual_cash: Number(actualCash[shift.id] ?? shift.expected_cash), pin: shiftPin[shift.id] });
}
function reading(shift: Shift) { window.open(`/api/shifts/${shift.uuid}/summary`, '_blank', 'noopener'); }
function selectStore(storeUuid: string) {
    router.get('/shifts', { store_uuid: storeUuid }, { preserveScroll: true, replace: true });
}
</script>

<template>
    <Head title="Shifts" />
    <AppLayout :breadcrumbs="[{ title: 'Shifts', href: '/shifts' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div><h1 class="text-2xl font-semibold">Shift history · SOD / EOD</h1><p class="text-sm text-muted-foreground">Review cash reconciliation and e-wallet totals by cashier shift.</p></div>
                <label v-if="stores.length > 1" class="grid gap-1 text-sm">Branch
                    <select :value="selectedStoreUuid" class="min-h-11 rounded-md border bg-background px-3" @change="selectStore(($event.target as HTMLSelectElement).value)">
                        <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                    </select>
                </label>
            </header>
            <section class="overflow-x-auto rounded-xl border bg-card p-5">
                <table class="w-full min-w-[1050px] text-left text-sm">
                    <thead class="border-b text-muted-foreground"><tr><th class="py-2">Cashier / opened</th><th>Opening cash</th><th>Cash in / out</th><th>Cash sales</th><th>E-wallet</th><th>Expected / actual</th><th v-if="reportsLevel === 'full'">Short / over</th><th>Status</th><th></th></tr></thead>
                    <tbody class="divide-y">
                        <tr v-for="shift in shifts.data" :key="shift.id" class="align-top">
                            <td class="py-3"><strong>{{ shift.cashier.name }}</strong><div class="text-xs text-muted-foreground">{{ new Date(shift.opened_at).toLocaleString() }}</div><div v-if="shift.closed_at" class="text-xs text-muted-foreground">Closed {{ new Date(shift.closed_at).toLocaleString() }}</div></td>
                            <td>₱{{ shift.opening_cash }}</td><td>+₱{{ shift.total_cash_in }}<div class="text-rose-700">−₱{{ shift.total_cash_out }}</div></td>
                            <td>₱{{ shift.total_cash_sales }}</td><td>₱{{ shift.total_ewallet_sales }}</td>
                            <td>₱{{ shift.expected_cash }}<div v-if="shift.actual_cash">₱{{ shift.actual_cash }}</div></td>
                            <td v-if="reportsLevel === 'full'" :class="Number(shift.short_over) < 0 ? 'font-semibold text-rose-700' : 'font-semibold text-emerald-700'">{{ shift.short_over === null ? '—' : `${Number(shift.short_over) > 0 ? '+' : ''}₱${shift.short_over}` }}</td>
                            <td><span class="rounded-full px-2 py-1 text-xs" :class="shift.status === 'open' ? 'bg-emerald-100 text-emerald-800' : 'bg-muted text-muted-foreground'">{{ shift.status }}</span></td>
                            <td class="space-y-2">
                                <button class="min-h-11 text-xs underline" @click="reading(shift)">X / Z reading</button>
                                <form v-if="shift.status === 'open'" class="flex items-center gap-1" @submit.prevent="closeShift(shift)">
                                    <input v-model.number="actualCash[shift.id]" type="number" min="0" step="0.01" :placeholder="shift.expected_cash" aria-label="Actual cash" class="min-h-11 w-24 rounded border bg-background px-2">
                                    <input v-model="shiftPin[shift.id]" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" required aria-label="POS PIN" placeholder="PIN" class="min-h-11 w-20 rounded border bg-background px-2">
                                    <button class="min-h-11 rounded bg-primary px-3 text-xs text-primary-foreground">Close</button>
                                </form>
                            </td>
                        </tr>
                        <tr v-if="!shifts.data.length"><td :colspan="reportsLevel === 'full' ? 9 : 8" class="py-8 text-center text-muted-foreground">No shifts recorded yet. <a href="/pos/terminal" class="ml-1 font-medium underline">Open a shift at the POS terminal</a></td></tr>
                    </tbody>
                </table>
                <nav class="mt-4 flex flex-wrap gap-2"><button v-for="link in shifts.links" :key="link.label" :disabled="!link.url" class="rounded border px-3 py-1 text-sm disabled:opacity-40" :class="{ 'bg-primary text-primary-foreground': link.active }" @click="link.url && router.get(link.url)">{{ link.label.replace('&laquo;', '‹').replace('&raquo;', '›') }}</button></nav>
            </section>
        </main>
    </AppLayout>
</template>
