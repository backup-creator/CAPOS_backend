<script setup lang="ts">
import UpgradePromptBanner, { type UpgradeViolation } from '@/components/UpgradePromptBanner.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { apiFetch } from '@/lib/api';
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

type TrendPoint = { date: string; net_sales_centavos: number; transactions: number };
type BusinessComparison = {
    tenant_id: number;
    name: string;
    completed_sales_centavos: number;
    refunds_centavos: number;
    net_sales_centavos: number;
    transactions: number;
};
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
    analytics: {
        from: string;
        to: string;
        granularity: string;
        trend: TrendPoint[];
        stores: Array<{
            store_uuid: string;
            store_name: string;
            net_sales_centavos: number;
            transactions: number;
        }>;
    };
    low_stock: Array<{ id: number; name: string; sku: string | null; stock_qty: number | string; reorder_level: number | string; store_uuid: string; store_name: string }>;
};
type Portfolio = {
    granularity: string;
    trend: TrendPoint[];
    businesses: BusinessComparison[];
};

const props = defineProps<{ canViewPortfolio: boolean }>();
const dateOnly = (date: Date) => {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
};
const today = new Date();
const dateTo = ref(dateOnly(today));
const dateFrom = ref(dateOnly(new Date(today.getFullYear(), today.getMonth(), today.getDate() - 29)));
const reportScope = ref<'business' | 'portfolio'>('business');
const loading = ref(false);
const error = ref('');
const upgradeViolation = ref<UpgradeViolation | null>(null);
const summary = ref<Summary | null>(null);
const portfolio = ref<Portfolio | null>(null);
let latestRequest = 0;

const money = (centavos: number) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
}).format((centavos || 0) / 100);

const movements = computed(() => summary.value?.physical_drawer.movements ?? {});
const activeTrend = computed(() => reportScope.value === 'portfolio'
    ? portfolio.value?.trend ?? []
    : summary.value?.analytics.trend ?? []);
const chartPoints = computed(() => {
    const points = activeTrend.value;
    if (!points.length) return [];

    const values = points.map((point) => point.net_sales_centavos);
    const minimum = Math.min(0, ...values);
    const maximum = Math.max(0, ...values);
    const range = maximum - minimum || 1;
    const width = 560;
    const left = 40;
    const top = 20;
    const height = 140;

    return points.map((point, index) => {
        const x = left + (points.length === 1 ? width / 2 : (index / (points.length - 1)) * width);
        const y = top + ((maximum - point.net_sales_centavos) / range) * height;

        return { x, y, ...point };
    });
});
const trendPoints = computed(() => chartPoints.value.map((point) => `${point.x},${point.y}`).join(' '));
const comparisonItems = computed(() => reportScope.value === 'portfolio'
    ? portfolio.value?.businesses ?? []
    : summary.value?.analytics.stores ?? []);
const comparisonMaximum = computed(() => Math.max(
    1,
    ...comparisonItems.value.map((item) => item.net_sales_centavos),
));
const portfolioTotals = computed(() => (portfolio.value?.businesses ?? []).reduce(
    (totals, business) => ({
        net_sales_centavos: totals.net_sales_centavos + business.net_sales_centavos,
        transactions: totals.transactions + business.transactions,
    }),
    { net_sales_centavos: 0, transactions: 0 },
));
const trendGranularity = computed(() => reportScope.value === 'portfolio'
    ? portfolio.value?.granularity ?? 'day'
    : summary.value?.analytics.granularity ?? 'day');

async function loadSummary() {
    const requestId = ++latestRequest;
    const requestedScope = reportScope.value;
    loading.value = true;
    error.value = '';
    upgradeViolation.value = null;
    summary.value = null;
    portfolio.value = null;
    try {
        const params = new URLSearchParams();
        if (dateFrom.value) params.set('from', dateFrom.value);
        if (dateTo.value) params.set('to', dateTo.value);
        const endpoint = requestedScope === 'portfolio'
            ? '/api/reports/cloud-hq/portfolio'
            : '/api/reports/cloud-hq';
        const response = await apiFetch(`${endpoint}${params.size ? `?${params}` : ''}`);
        const body = await response.json();
        if (requestId !== latestRequest) return;
        if (!response.ok) {
            if ((response.status === 402 || response.status === 403) && body.error?.upgrade_required) {
                upgradeViolation.value = body.error;
                return;
            }

            throw new Error(body.message || body.error?.message || 'Unable to load Cloud HQ report.');
        }
        if (requestedScope === 'portfolio') {
            portfolio.value = body.data.portfolio;
        } else {
            summary.value = body.data.summary;
        }
    } catch (caught) {
        if (requestId === latestRequest) {
            error.value = caught instanceof Error ? caught.message : 'Unable to load Cloud HQ report.';
        }
    } finally {
        if (requestId === latestRequest) loading.value = false;
    }
}

watch([dateFrom, dateTo, reportScope], loadSummary, { immediate: true });
</script>

<template>
    <Head title="Cloud HQ Reports" />
    <AppLayout :breadcrumbs="[{ title: 'Cloud HQ Reports', href: '/reports' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold">Cloud HQ Reports</h1>
                    <p class="text-sm text-muted-foreground">Sales trends and business performance for the selected period.</p>
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <div v-if="props.canViewPortfolio" class="flex rounded-lg border p-1" aria-label="Analytics scope">
                        <button
                            type="button"
                            class="rounded-md px-3 py-2 text-sm"
                            :class="reportScope === 'business' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
                            :aria-pressed="reportScope === 'business'"
                            @click="reportScope = 'business'"
                        >This business</button>
                        <button
                            type="button"
                            class="rounded-md px-3 py-2 text-sm"
                            :class="reportScope === 'portfolio' ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
                            :aria-pressed="reportScope === 'portfolio'"
                            @click="reportScope = 'portfolio'"
                        >All my businesses</button>
                    </div>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm">From
                            <input v-model="dateFrom" type="date" :max="dateTo" class="min-h-11 rounded-md border bg-background px-3">
                        </label>
                        <label class="grid gap-1 text-sm">To
                            <input v-model="dateTo" type="date" :min="dateFrom" class="min-h-11 rounded-md border bg-background px-3">
                        </label>
                    </div>
                </div>
            </header>
            <p class="text-sm text-muted-foreground">
                {{ reportScope === 'portfolio' ? 'Comparing businesses owned by your account.' : 'Showing combined results for all branches in the selected business.' }}
            </p>

            <UpgradePromptBanner :violation="upgradeViolation" />
            <p v-if="loading" class="rounded-xl border p-6 text-sm text-muted-foreground">Loading report...</p>
            <p v-if="error" class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive" role="alert">{{ error }}</p>

            <template v-if="portfolio && reportScope === 'portfolio'">
                <section class="grid gap-4 sm:grid-cols-3">
                    <article class="rounded-xl border bg-card p-5">
                        <p class="text-sm text-muted-foreground">Portfolio Net Sales</p>
                        <p class="mt-2 text-2xl font-bold tabular-nums">{{ money(portfolioTotals.net_sales_centavos) }}</p>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <p class="text-sm text-muted-foreground">Transactions</p>
                        <p class="mt-2 text-2xl font-bold tabular-nums">{{ portfolioTotals.transactions }}</p>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <p class="text-sm text-muted-foreground">Businesses</p>
                        <p class="mt-2 text-2xl font-bold tabular-nums">{{ portfolio.businesses.length }}</p>
                    </article>
                </section>
                <section class="grid gap-4 md:grid-cols-2">
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Portfolio Net Sales Trend</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Completed sales less refunds recorded in each period.</p>
                        <div v-if="portfolio.trend.length" class="mt-4">
                            <svg viewBox="0 0 640 190" class="h-56 w-full overflow-visible" role="img" aria-label="Net sales trend across all businesses">
                                <line x1="40" y1="160" x2="600" y2="160" class="stroke-border" stroke-width="1" />
                                <polyline :points="trendPoints" fill="none" class="stroke-primary" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                                <circle v-for="point in chartPoints" :key="point.date" :cx="point.x" :cy="point.y" r="3" class="fill-primary">
                                    <title>{{ point.date }}: {{ money(point.net_sales_centavos) }}</title>
                                </circle>
                                <text x="40" y="184" class="fill-muted-foreground text-[10px]">{{ portfolio.trend[0]?.date }}</text>
                                <text x="600" y="184" text-anchor="end" class="fill-muted-foreground text-[10px]">{{ portfolio.trend[portfolio.trend.length - 1]?.date }}</text>
                            </svg>
                            <p class="text-xs text-muted-foreground">Buckets: {{ trendGranularity }}</p>
                        </div>
                        <p v-else class="mt-4 text-sm text-muted-foreground">No sales data for this period.</p>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Net Sales by Business</h2>
                        <div v-if="portfolio.businesses.length" class="mt-4 grid gap-4">
                            <div v-for="business in portfolio.businesses" :key="business.tenant_id" class="grid gap-1">
                                <div class="flex flex-wrap justify-between gap-2 text-sm">
                                    <span class="font-medium">{{ business.name }}</span>
                                    <span class="font-semibold tabular-nums">{{ money(business.net_sales_centavos) }}</span>
                                </div>
                                <div class="h-2 overflow-hidden rounded-full bg-muted">
                                    <div class="h-full rounded-full bg-primary" :style="{ width: `${Math.max(0, business.net_sales_centavos) / comparisonMaximum * 100}%` }" />
                                </div>
                                <p class="text-xs text-muted-foreground">{{ business.transactions }} transactions · Refunded {{ money(business.refunds_centavos) }}</p>
                            </div>
                        </div>
                        <p v-else class="mt-4 text-sm text-muted-foreground">No businesses are available to compare.</p>
                    </article>
                </section>
            </template>

            <template v-if="summary">
                <section class="grid gap-4 lg:grid-cols-2">
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Net Sales Trend</h2>
                        <p class="mt-1 text-sm text-muted-foreground">Completed sales less refunds recorded in each period.</p>
                        <div v-if="summary.analytics.trend.length" class="mt-4">
                            <svg viewBox="0 0 640 190" class="h-56 w-full overflow-visible" role="img" aria-label="Net sales trend for this business">
                                <line x1="40" y1="160" x2="600" y2="160" class="stroke-border" stroke-width="1" />
                                <polyline :points="trendPoints" fill="none" class="stroke-primary" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" />
                                <circle v-for="point in chartPoints" :key="point.date" :cx="point.x" :cy="point.y" r="3" class="fill-primary">
                                    <title>{{ point.date }}: {{ money(point.net_sales_centavos) }}</title>
                                </circle>
                                <text x="40" y="184" class="fill-muted-foreground text-[10px]">{{ summary.analytics.trend[0]?.date }}</text>
                                <text x="600" y="184" text-anchor="end" class="fill-muted-foreground text-[10px]">{{ summary.analytics.trend[summary.analytics.trend.length - 1]?.date }}</text>
                            </svg>
                            <p class="text-xs text-muted-foreground">Buckets: {{ trendGranularity }}</p>
                        </div>
                        <p v-else class="mt-4 text-sm text-muted-foreground">No sales data for this period.</p>
                    </article>
                    <article class="rounded-xl border bg-card p-5">
                        <h2 class="font-semibold">Net Sales by Branch</h2>
                        <div v-if="summary.analytics.stores.length" class="mt-4 grid gap-4">
                            <div v-for="store in summary.analytics.stores" :key="store.store_uuid" class="grid gap-1">
                                <div class="flex flex-wrap justify-between gap-2 text-sm">
                                    <span class="font-medium">{{ store.store_name }}</span>
                                    <span class="font-semibold tabular-nums">{{ money(store.net_sales_centavos) }}</span>
                                </div>
                                <div class="h-2 overflow-hidden rounded-full bg-muted">
                                    <div class="h-full rounded-full bg-primary" :style="{ width: `${Math.max(0, store.net_sales_centavos) / comparisonMaximum * 100}%` }" />
                                </div>
                                <p class="text-xs text-muted-foreground">{{ store.transactions }} transactions</p>
                            </div>
                        </div>
                        <p v-else class="mt-4 text-sm text-muted-foreground">No branches are available to compare.</p>
                    </article>
                </section>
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
                            <thead class="border-b text-muted-foreground"><tr><th class="py-2">Product</th><th>Branch</th><th>SKU</th><th>Stock</th><th>Reorder Level</th></tr></thead>
                            <tbody class="divide-y"><tr v-for="product in summary.low_stock" :key="`${product.store_uuid}-${product.id}`"><td class="py-3">{{ product.name }}</td><td>{{ product.store_name }}</td><td>{{ product.sku || '—' }}</td><td class="font-semibold">{{ product.stock_qty }}</td><td>{{ product.reorder_level }}</td></tr><tr v-if="!summary.low_stock.length"><td colspan="5" class="py-8 text-center text-muted-foreground">No low-stock items.</td></tr></tbody>
                        </table>
                    </div>
                </section>
            </template>
        </main>
    </AppLayout>
</template>
