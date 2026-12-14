<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Banknote, ReceiptText, TrendingUp, WalletCards } from 'lucide-vue-next';

type Metric = { gross_sales: number; net_profit?: number; cash_sales: number; ewallet_sales: number; transaction_count: number };
type Shift = { cashier: { name: string }; opened_at: string; opening_cash: number } | null;
type Product = { product_name: string; quantity_sold: number; sales_total: number };
type StockItem = { id: number; name: string; stock_qty: string; unit_name: string; low_stock_threshold: string };
type ExpiringItem = { product_name: string; batch_number: string | null; expiry_date: string; quantity: string };

const props = defineProps<{
    metrics: Metric;
    activeShift: Shift;
    topProducts: Product[];
    lowStock: StockItem[];
    recentMovements: Array<{ id: number; product: { name: string } | null; type: string; qty_change: string; created_at: string }>;
    reportsLevel: string;
    canViewProfit: boolean;
    enabledModules: string[];
    expiringSoon: ExpiringItem[];
    selectedStoreUuid: string;
}>();

const peso = (value: number | string) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
const page = usePage<{ auth: { user: { role: string } } }>();
const hasExpiry = page.props.auth.user.role === 'tenant_admin';
function branchHref(path: string): string {
    return `${path}?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`;
}
</script>

<template>
    <Head title="Dashboard" />
    <AppLayout :breadcrumbs="[{ title: 'Dashboard', href: '/dashboard' }]">
        <main class="mx-auto w-full max-w-[1600px] space-y-7 p-4 md:p-7 xl:p-8">
            <header class="flex flex-col gap-5 border-b border-border/70 pb-6 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-sm font-semibold uppercase tracking-[0.12em] text-primary">Store workspace</p>
                    <h1 class="mt-2 text-3xl font-semibold tracking-tight">Today's overview</h1>
                    <p class="mt-1 text-sm text-muted-foreground">Sales and operations for today.</p>
                </div>
                <div class="flex flex-wrap items-end gap-2">
                    <nav v-if="page.props.auth.user.role === 'tenant_admin'" class="flex flex-wrap gap-2" aria-label="Quick actions">
                        <Link :href="branchHref('/pos/terminal')" class="inline-flex min-h-11 items-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground shadow-sm transition hover:bg-primary/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">Open POS terminal</Link>
                        <Link :href="branchHref('/products')" class="inline-flex min-h-11 items-center rounded-lg border border-border bg-card px-4 text-sm font-semibold transition hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">Add product</Link>
                        <Link :href="branchHref('/sales')" class="inline-flex min-h-11 items-center rounded-lg border border-border bg-card px-4 text-sm font-semibold transition hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2">View reports</Link>
                    </nav>
                </div>
            </header>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <article
                    v-for="card in [
                        { label: 'Sales today', value: peso(metrics.gross_sales), icon: Banknote },
                        { label: 'Cash / E-wallet', value: `${peso(metrics.cash_sales)} / ${peso(metrics.ewallet_sales)}`, icon: WalletCards },
                        { label: 'Transactions', value: metrics.transaction_count, icon: ReceiptText },
                    ]"
                    :key="card.label"
                    class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm transition-shadow hover:shadow-md"
                >
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-medium text-muted-foreground">{{ card.label }}</p>
                            <p class="mt-3 text-2xl font-semibold tabular-nums tracking-tight">{{ card.value }}</p>
                        </div>
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
                            <component :is="card.icon" class="size-5" aria-hidden="true" />
                        </span>
                    </div>
                </article>
                <article v-if="canViewProfit" class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm transition-shadow hover:shadow-md">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <p class="text-sm font-medium text-muted-foreground">Net profit</p>
                            <p class="mt-3 text-2xl font-semibold tabular-nums tracking-tight">{{ peso(metrics.net_profit || 0) }}</p>
                        </div>
                        <span class="grid size-10 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary">
                            <TrendingUp class="size-5" aria-hidden="true" />
                        </span>
                    </div>
                </article>
                <article v-else-if="reportsLevel !== 'full'" class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm">
                    <p class="text-sm font-medium text-muted-foreground">Advanced reports</p>
                    <p class="mt-3 text-base font-semibold">Profit reports are locked</p>
                    <Link href="/billing" class="mt-2 inline-flex min-h-10 items-center text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">Explore Standard</Link>
                </article>
            </section>

            <section class="grid gap-6 xl:grid-cols-3">
                <article class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm xl:col-span-2">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 class="text-lg font-semibold tracking-tight">Top-selling products</h2>
                            <p class="text-sm text-muted-foreground">Completed sales today</p>
                        </div>
                        <Link :href="branchHref('/sales')" class="inline-flex min-h-10 items-center text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">View sales</Link>
                    </div>
                    <div v-if="topProducts.length" class="mt-4 divide-y">
                        <div v-for="(product, index) in topProducts" :key="product.product_name" class="flex items-center justify-between py-3">
                            <div class="flex items-center gap-3">
                                <span class="grid size-8 place-items-center rounded-lg bg-muted text-sm font-medium">{{ index + 1 }}</span>
                                <span>{{ product.product_name }}</span>
                            </div>
                            <div class="text-right">
                                <p class="font-medium">{{ peso(product.sales_total) }}</p>
                                <p class="text-xs text-muted-foreground">{{ product.quantity_sold }} sold</p>
                            </div>
                        </div>
                    </div>
                    <p v-else class="mt-6 text-sm text-muted-foreground">No completed sales today yet.</p>
                </article>

                <article class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm">
                    <h2 class="text-lg font-semibold tracking-tight">Active shift</h2>
                    <template v-if="activeShift">
                        <p class="mt-3 text-lg font-medium">{{ activeShift.cashier.name }}</p>
                        <p class="text-sm text-muted-foreground">Opened {{ new Date(activeShift.opened_at).toLocaleString() }}</p>
                        <p class="mt-3 text-sm">Opening cash: <strong>{{ peso(activeShift.opening_cash) }}</strong></p>
                    </template>
                    <p v-else class="mt-3 text-sm text-muted-foreground">There is no open shift.</p>
                    <Link :href="branchHref('/shifts')" class="mt-4 inline-flex min-h-10 items-center text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring">Shift history</Link>
                </article>
            </section>

            <section class="grid gap-6 xl:grid-cols-2">
                <article class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm">
                    <h2 class="text-lg font-semibold tracking-tight">Low-stock alerts</h2>
                    <div v-if="lowStock.length" class="mt-3 divide-y">
                        <div v-for="item in lowStock" :key="item.id" class="flex justify-between py-3 text-sm">
                            <span>{{ item.name }}</span>
                            <span class="font-semibold text-amber-700">{{ item.stock_qty }} {{ item.unit_name }} left</span>
                        </div>
                    </div>
                    <p v-else class="mt-3 text-sm text-muted-foreground">All tracked products are above their thresholds.</p>
                </article>

                <article class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm">
                    <h2 class="text-lg font-semibold tracking-tight">Recent inventory movements</h2>
                    <div v-if="recentMovements.length" class="mt-3 divide-y">
                        <div v-for="movement in recentMovements" :key="movement.id" class="flex justify-between py-3 text-sm">
                            <span>{{ movement.product?.name || 'Archived product' }} · {{ movement.type }}</span>
                            <span :class="Number(movement.qty_change) < 0 ? 'text-rose-700' : 'text-emerald-700'">
                                {{ Number(movement.qty_change) > 0 ? '+' : '' }}{{ movement.qty_change }}
                            </span>
                        </div>
                    </div>
                    <p v-else class="mt-3 text-sm text-muted-foreground">No inventory activity recorded.</p>
                </article>
            </section>
            <section v-if="hasExpiry && enabledModules.includes('specialty_expiry')" class="rounded-2xl border border-border/70 bg-card p-5 shadow-sm">
                <h2 class="text-lg font-semibold tracking-tight">Expiring soon</h2>
                <p class="mt-1 text-sm text-muted-foreground">Tracked product and stock-in batches expiring within 30 days.</p>
                <div v-if="expiringSoon.length" class="mt-3 divide-y">
                    <div v-for="(item, index) in expiringSoon" :key="`${item.product_name}:${item.batch_number}:${index}`" class="flex flex-wrap justify-between gap-2 py-3 text-sm">
                        <span class="font-medium">{{ item.product_name }}<span v-if="item.batch_number" class="text-muted-foreground"> · Batch {{ item.batch_number }}</span></span>
                        <span class="text-amber-800">Expires {{ item.expiry_date }} · {{ item.quantity }} in stock/received</span>
                    </div>
                </div>
                <p v-else class="mt-3 text-sm text-muted-foreground">No stock is due to expire in the next 30 days.</p>
            </section>
        </main>
    </AppLayout>
</template>
