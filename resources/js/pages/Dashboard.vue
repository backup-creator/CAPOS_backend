<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, usePage } from '@inertiajs/vue3';

type Metric = { gross_sales: number; net_profit?: number; cash_sales: number; ewallet_sales: number; transaction_count: number };
type Shift = { cashier: { name: string }; opened_at: string; opening_cash: number } | null;
type Product = { product_name: string; quantity_sold: number; sales_total: number };
type StockItem = { id: number; name: string; stock_qty: string; unit_name: string; low_stock_threshold: string };
type ExpiringItem = { product_name: string; batch_number: string | null; expiry_date: string; quantity: string };

defineProps<{
    metrics: Metric;
    activeShift: Shift;
    topProducts: Product[];
    lowStock: StockItem[];
    recentMovements: Array<{ id: number; product: { name: string } | null; type: string; qty_change: string; created_at: string }>;
    reportsLevel: string;
    canViewProfit: boolean;
    enabledModules: string[];
    expiringSoon: ExpiringItem[];
}>();

const peso = (value: number | string) =>
    new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(value || 0));
const page = usePage<{ auth: { user: { role: string } } }>();
const hasExpiry = page.props.auth.user.role === 'tenant_admin';
</script>

<template>
    <Head title="Dashboard" />
    <AppLayout :breadcrumbs="[{ title: 'Dashboard', href: '/dashboard' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header>
                <h1 class="text-2xl font-semibold">Today's store overview</h1>
                <p class="mt-1 text-sm text-muted-foreground">Sales and operations for today.</p>
                <nav v-if="page.props.auth.user.role === 'tenant_admin'" class="mt-4 flex flex-wrap gap-2" aria-label="Quick actions">
                    <a href="/pos/terminal" class="inline-flex min-h-11 items-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground">Open POS terminal</a>
                    <a href="/products" class="inline-flex min-h-11 items-center rounded-lg border px-4 text-sm font-semibold hover:bg-muted">Add product</a>
                    <a href="/sales" class="inline-flex min-h-11 items-center rounded-lg border px-4 text-sm font-semibold hover:bg-muted">View reports</a>
                </nav>
            </header>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <article v-for="card in [
                    { label: 'Sales today', value: peso(metrics.gross_sales) },
                    { label: 'Cash / E-wallet', value: `${peso(metrics.cash_sales)} / ${peso(metrics.ewallet_sales)}` },
                    { label: 'Transactions', value: metrics.transaction_count },
                ]" :key="card.label" class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">{{ card.label }}</p>
                    <p class="mt-2 text-2xl font-semibold">{{ card.value }}</p>
                </article>
                <article v-if="canViewProfit" class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Net profit</p>
                    <p class="mt-2 text-2xl font-semibold">{{ peso(metrics.net_profit || 0) }}</p>
                </article>
                <article v-else-if="reportsLevel !== 'full'" class="rounded-xl border bg-card p-5 shadow-sm">
                    <p class="text-sm text-muted-foreground">Advanced reports</p>
                    <p class="mt-2 text-base font-semibold">Profit reports are locked</p>
                    <a href="/billing" class="mt-1 inline-block text-sm underline">Explore Standard</a>
                </article>
            </section>

            <section class="grid gap-6 xl:grid-cols-3">
                <article class="rounded-xl border bg-card p-5 xl:col-span-2">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 class="font-semibold">Top-selling products</h2>
                            <p class="text-sm text-muted-foreground">Completed sales today</p>
                        </div>
                        <a href="/sales" class="text-sm font-medium underline">View sales</a>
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

                <article class="rounded-xl border bg-card p-5">
                    <h2 class="font-semibold">Active shift</h2>
                    <template v-if="activeShift">
                        <p class="mt-3 text-lg font-medium">{{ activeShift.cashier.name }}</p>
                        <p class="text-sm text-muted-foreground">Opened {{ new Date(activeShift.opened_at).toLocaleString() }}</p>
                        <p class="mt-3 text-sm">Opening cash: <strong>{{ peso(activeShift.opening_cash) }}</strong></p>
                    </template>
                    <p v-else class="mt-3 text-sm text-muted-foreground">There is no open shift.</p>
                    <a href="/shifts" class="mt-4 inline-block text-sm font-medium underline">Shift history</a>
                </article>
            </section>

            <section class="grid gap-6 xl:grid-cols-2">
                <article class="rounded-xl border bg-card p-5">
                    <h2 class="font-semibold">Low-stock alerts</h2>
                    <div v-if="lowStock.length" class="mt-3 divide-y">
                        <div v-for="item in lowStock" :key="item.id" class="flex justify-between py-3 text-sm">
                            <span>{{ item.name }}</span>
                            <span class="font-semibold text-amber-700">{{ item.stock_qty }} {{ item.unit_name }} left</span>
                        </div>
                    </div>
                    <p v-else class="mt-3 text-sm text-muted-foreground">All tracked products are above their thresholds.</p>
                </article>

                <article class="rounded-xl border bg-card p-5">
                    <h2 class="font-semibold">Recent inventory movements</h2>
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
            <section v-if="hasExpiry && enabledModules.includes('specialty_expiry')" class="rounded-xl border bg-card p-5">
                <h2 class="font-semibold">Expiring soon</h2>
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
