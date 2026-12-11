<script setup lang="ts">
import UpgradePromptBanner, { type UpgradeViolation } from '@/components/UpgradePromptBanner.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { apiFetch } from '@/lib/api';
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type Store = { id: number; store_uuid: string; name: string };
type Summary = {
    completed_sales_centavos: number;
    refunds_centavos: number;
    net_sales_centavos: number;
    voided_sales_count: number;
    voided_sales_total_cents: number;
    physical_drawer: { expected_cash_cents: number; movements: Record<string, number> };
    non_cash_tenders: Record<string, number>;
    ginansya: {
        tracked_net_revenue_centavos: number;
        tracked_cogs_centavos: number;
        estimated_profit_centavos: number;
        uncosted_revenue_centavos: number;
        uncosted_line_count: number;
    };
    tax_summary: Record<string, Record<string, number>>;
    accountant_review_required: boolean;
    low_stock: Array<{ id: number; name: string; sku: string | null; stock_qty: number | string; reorder_level: number | string }>;
};

const props = defineProps<{ stores: Store[] }>();
const storeUuid = ref('');
const dateFrom = ref('');
const dateTo = ref('');
const loading = ref(false);
const error = ref('');
const upgradeViolation = ref<UpgradeViolation | null>(null);
const summary = ref<Summary | null>(null);

const money = (centavos: number) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
}).format((centavos || 0) / 100);

const movements = computed(() => summary.value?.physical_drawer.movements ?? {});

async function loadSummary() {
    loading.value = true;
    error.value = '';
    upgradeViolation.value = null;
    try {
        const params = new URLSearchParams();
        if (storeUuid.value) params.set('store_uuid', storeUuid.value);
        if (dateFrom.value) params.set('from', dateFrom.value);
        if (dateTo.value) params.set('to', dateTo.value);
        const response = await apiFetch(`/api/reports/cloud-hq${params.size ? `?${params}` : ''}`);
        const body = await response.json();
        if (!response.ok) {
            if ((response.status === 402 || response.status === 403) && body.error?.upgrade_required) {
                upgradeViolation.value = body.error;
                summary.value = null;
                return;
            }

            throw new Error(body.message || body.error?.message || 'Unable to load Cloud HQ report.');
        }
        summary.value = body.data.summary;
    } catch (caught) {
        error.value = caught instanceof Error ? caught.message : 'Unable to load Cloud HQ report.';
        summary.value = null;
    } finally {
        loading.value = false;
    }
}

watch([storeUuid, dateFrom, dateTo], loadSummary, { immediate: true });
</script>

<template>
    <Head title="Cloud HQ Reports" />
    <AppLayout :breadcrumbs="[{ title: 'Cloud HQ Reports', href: '/reports' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold">Cloud HQ Reports</h1>
                    <p class="text-sm text-muted-foreground">Dual-ledger sales, drawer, profit, tax, and stock view.</p>
                </div>
                <div class="grid gap-2 sm:grid-cols-3">
                    <label class="grid gap-1 text-sm">Branch
                        <select v-model="storeUuid" class="min-h-11 rounded-md border bg-background px-3">
                            <option value="">All branches</option>
                            <option v-for="store in props.stores" :key="store.id" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">From
                        <input v-model="dateFrom" type="date" class="min-h-11 rounded-md border bg-background px-3">
                    </label>
                    <label class="grid gap-1 text-sm">To
                        <input v-model="dateTo" type="date" class="min-h-11 rounded-md border bg-background px-3">
                    </label>
                </div>
            </header>

            <UpgradePromptBanner :violation="upgradeViolation" />
            <p v-if="loading" class="rounded-xl border p-6 text-sm text-muted-foreground">Loading report...</p>
            <p v-if="error" class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive" role="alert">{{ error }}</p>

            <template v-if="summary">
                <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                    <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Net Sales</p><p class="mt-2 text-2xl font-bold tabular-nums">{{ money(summary.net_sales_centavos) }}</p><p class="mt-2 text-xs text-muted-foreground">Completed {{ money(summary.completed_sales_centavos) }} · Refunded {{ money(summary.refunds_centavos) }}</p></article>
                    <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Voided Sales</p><p class="mt-2 text-2xl font-bold tabular-nums">{{ summary.voided_sales_count }}</p><p class="mt-2 text-xs text-muted-foreground">Audit total {{ money(summary.voided_sales_total_cents) }}</p></article>
                    <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Physical Drawer</p><p class="mt-2 text-2xl font-bold tabular-nums">{{ money(summary.physical_drawer.expected_cash_cents) }}</p><p class="mt-2 text-xs text-muted-foreground">Expected cash only</p></article>
                    <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Estimated Ginansya</p><p class="mt-2 text-2xl font-bold tabular-nums">{{ money(summary.ginansya.estimated_profit_centavos) }}</p><p class="mt-2 text-xs text-muted-foreground">Historical cost snapshot</p></article>
                </section>

                <p v-if="summary.accountant_review_required" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950" role="alert">Accountant review required: PERCENTAGE_TAX sales exist in this result set.</p>

                <section class="grid gap-4 lg:grid-cols-2">
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Physical Drawer Movements</h2>
                        <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                            <div v-for="(amount, type) in movements" :key="type"><dt class="text-muted-foreground">{{ type.replaceAll('_', ' ') }}</dt><dd class="font-semibold tabular-nums">{{ money(amount) }}</dd></div>
                        </dl>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Non-Cash Tenders</h2>
                        <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                            <div v-for="(amount, tender) in summary.non_cash_tenders" :key="tender"><dt class="text-muted-foreground">{{ tender }}</dt><dd class="font-semibold tabular-nums">{{ money(amount) }}</dd></div>
                        </dl>
                    </article>
                </section>

                <section class="grid gap-4 lg:grid-cols-2">
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Ginansya</h2>
                        <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                            <div><dt class="text-muted-foreground">Tracked Net Revenue</dt><dd class="font-semibold">{{ money(summary.ginansya.tracked_net_revenue_centavos) }}</dd></div>
                            <div><dt class="text-muted-foreground">COGS</dt><dd class="font-semibold">{{ money(summary.ginansya.tracked_cogs_centavos) }}</dd></div>
                            <div><dt class="text-muted-foreground">Estimated Profit</dt><dd class="font-semibold">{{ money(summary.ginansya.estimated_profit_centavos) }}</dd></div>
                        </dl>
                        <p class="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">Uncosted Sales: {{ money(summary.ginansya.uncosted_revenue_centavos) }} across {{ summary.ginansya.uncosted_line_count }} line(s).</p>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Tax Regime Summary</h2>
                        <div v-for="(bucket, regime) in summary.tax_summary" :key="regime" class="mt-3 rounded-lg border p-3 text-sm">
                            <p class="font-semibold">{{ regime }}</p>
                            <p class="text-muted-foreground">Taxable {{ money(bucket.taxable_sales_centavos) }} · VAT {{ money(bucket.vat_amount_centavos) }} · VAT-exempt {{ money(bucket.vat_exempt_sales_centavos) }}</p>
                        </div>
                    </article>
                </section>

                <section class="rounded-xl border bg-card p-5">
                    <h2 class="font-semibold">Low-Stock Alerts</h2>
                    <div class="mt-3 overflow-x-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="border-b text-muted-foreground"><tr><th class="py-2">Product</th><th>SKU</th><th>Stock</th><th>Reorder Level</th></tr></thead>
                            <tbody class="divide-y"><tr v-for="product in summary.low_stock" :key="product.id"><td class="py-3">{{ product.name }}</td><td>{{ product.sku || '—' }}</td><td class="font-semibold">{{ product.stock_qty }}</td><td>{{ product.reorder_level }}</td></tr><tr v-if="!summary.low_stock.length"><td colspan="4" class="py-8 text-center text-muted-foreground">No low-stock items.</td></tr></tbody>
                        </table>
                    </div>
                </section>
            </template>
        </main>
    </AppLayout>
</template>
