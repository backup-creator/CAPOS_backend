<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router } from '@inertiajs/vue3';

type StoreOption = { store_uuid: string; name: string };
type Reading = {
    id: number | string;
    business_date: string;
    z_reading_number: number;
    opened_at: string;
    closed_at: string;
    opener: { name: string } | null;
    closer: { name: string } | null;
    reopen_reason?: string;
    reopened_at?: string;
    reopened_by?: { id: number; name: string };
    opening_float_total: string | number;
    gross_sales: string | number;
    discounts_total: string | number;
    loyalty_discounts_total: string | number;
    net_sales: string | number;
    cash_total: string | number;
    gcash_total: string | number;
    maya_total: string | number;
    expected_cash_total: string | number;
    actual_cash_total: string | number;
    cash_variance_total: string | number;
    transactions_count: number;
    voided_count: number;
    voided_sales_total: string | number;
    cart_void_count: number;
    cart_void_total: string | number;
    taxable_sales_total: string | number;
    vat_amount_total: string | number;
    vat_exempt_sales_total: string | number;
    zero_rated_sales_total: string | number;
    senior_pwd_discount_total: string | number;
    first_receipt_no: string | null;
    last_receipt_no: string | null;
    cumulative_grand_total: string | number;
};

defineProps<{
    readings: { data: Reading[]; links: Array<{ url: string | null; label: string; active: boolean }> };
    stores: StoreOption[];
    selectedStoreUuid: string | null;
}>();

function selectStore(storeUuid: string) {
    router.get('/eod-reports', { store_uuid: storeUuid }, { preserveScroll: true, replace: true });
}

const money = (value: string | number) => `₱${Number(value).toLocaleString('en-PH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
})}`;
const printReport = () => window.print();
</script>

<template>
    <Head title="EOD Reports" />
    <AppLayout :breadcrumbs="[{ title: 'EOD Reports', href: '/eod-reports' }]">
        <main class="space-y-5 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold">EOD Reports</h1>
                    <p class="text-sm text-muted-foreground">Closed business days and their immutable Z-Reading snapshots.</p>
                </div>
                <div class="flex flex-wrap items-end gap-2">
                    <label v-if="stores.length > 1" class="grid gap-1 text-sm">
                        Store
                        <select
                            :value="selectedStoreUuid ?? ''"
                            class="min-h-11 rounded-lg border border-border bg-card px-3"
                            @change="selectStore(($event.target as HTMLSelectElement).value)"
                        >
                            <option value="" disabled>Select a store</option>
                            <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <a href="/reports" class="inline-flex min-h-11 items-center rounded-lg border px-4 text-sm font-medium hover:bg-muted">Cloud HQ Reports</a>
                </div>
            </header>

            <section v-if="readings.data.length" class="space-y-4">
                <article v-for="reading in readings.data" :key="reading.id" class="rounded-xl border bg-card p-4 shadow-sm md:p-5">
                    <header class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <p class="text-sm text-muted-foreground">Z-Reading #{{ String(reading.z_reading_number).padStart(3, '0') }}</p>
                            <h2 class="text-lg font-semibold">{{ reading.business_date }}</h2>
                            <p class="text-xs text-muted-foreground">Closed {{ reading.closed_at }} · {{ reading.closer?.name ?? 'Former admin' }}</p>
                            <p v-if="reading.reopened_at" class="mt-1 text-xs text-amber-700 dark:text-amber-300">
                                Reopened {{ reading.reopened_at }} by {{ reading.reopened_by?.name ?? 'a manager' }} · {{ reading.reopen_reason }}
                            </p>
                        </div>
                        <button type="button" class="min-h-11 rounded-lg border px-4 text-sm font-medium hover:bg-muted print:hidden" @click="printReport">Print</button>
                    </header>
                    <dl class="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-3 lg:grid-cols-5">
                        <div><dt class="text-muted-foreground">Gross sales</dt><dd class="font-semibold">{{ money(reading.gross_sales) }}</dd></div>
                        <div><dt class="text-muted-foreground">Discounts</dt><dd class="font-semibold">{{ money(reading.discounts_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Loyalty discounts</dt><dd class="font-semibold">{{ money(reading.loyalty_discounts_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Net sales</dt><dd class="font-semibold">{{ money(reading.net_sales) }}</dd></div>
                        <div><dt class="text-muted-foreground">Transactions / voids</dt><dd class="font-semibold">{{ reading.transactions_count }} / {{ reading.voided_count }}</dd></div>
                        <div><dt class="text-muted-foreground">Voided sales total</dt><dd class="font-semibold">{{ money(reading.voided_sales_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Cancelled cart items</dt><dd class="font-semibold">{{ reading.cart_void_count }} · {{ money(reading.cart_void_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Taxable sales / VAT</dt><dd class="font-semibold">{{ money(reading.taxable_sales_total) }} / {{ money(reading.vat_amount_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">VAT-exempt / zero-rated</dt><dd class="font-semibold">{{ money(reading.vat_exempt_sales_total) }} / {{ money(reading.zero_rated_sales_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Senior / PWD discounts</dt><dd class="font-semibold">{{ money(reading.senior_pwd_discount_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Opening float</dt><dd class="font-semibold">{{ money(reading.opening_float_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Cash / expected</dt><dd class="font-semibold">{{ money(reading.cash_total) }} / {{ money(reading.expected_cash_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Counted / variance</dt><dd class="font-semibold">{{ money(reading.actual_cash_total) }} / {{ money(reading.cash_variance_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">GCash / Maya</dt><dd class="font-semibold">{{ money(reading.gcash_total) }} / {{ money(reading.maya_total) }}</dd></div>
                        <div><dt class="text-muted-foreground">Cumulative grand total</dt><dd class="font-semibold">{{ money(reading.cumulative_grand_total) }}</dd></div>
                    </dl>
                    <p class="mt-3 text-xs text-muted-foreground">Receipts: {{ reading.first_receipt_no ?? '—' }} to {{ reading.last_receipt_no ?? '—' }}</p>
                </article>
                <nav v-if="readings.links.length > 3" class="flex flex-wrap gap-2 print:hidden" aria-label="Z-Reading pages">
                    <a v-for="link in readings.links" :key="link.label" :href="link.url ?? '#'" class="inline-flex min-h-10 items-center rounded-lg border px-3 text-sm" :class="link.active ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'" :aria-disabled="!link.url">{{ link.label.replace('&laquo;', '‹').replace('&raquo;', '›') }}</a>
                </nav>
            </section>
            <section v-else class="rounded-xl border border-dashed p-10 text-center">
                <h2 class="font-semibold">{{ !selectedStoreUuid && stores.length > 1 ? 'Select a store' : 'No Z-Readings yet' }}</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ !selectedStoreUuid && stores.length > 1 ? 'Choose a store to view its closed business-day reports.' : 'Closed business-day reports will appear here.' }}
                </p>
            </section>
        </main>
    </AppLayout>
</template>
