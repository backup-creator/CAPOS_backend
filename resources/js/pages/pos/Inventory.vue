<script setup lang="ts">
import UpgradePromptBanner, { type UpgradeViolation } from '@/components/UpgradePromptBanner.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { apiFetch } from '@/lib/api';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

type Product = { id: number; name: string; stock_qty: string | number; unit_name: string; purchase_unit_name: string | null; units_per_purchase: string };
type StoreOption = { store_uuid: string; name: string };
type Log = { id: number; product: Product | null; user: { name: string } | null; type: string; qty_change: string; qty_after: string; notes: string | null; batch_number: string | null; expiry_date: string | null; created_at: string };
type Page<T> = { data: T[]; links: Array<{ url: string | null; label: string; active: boolean }> };
const props = defineProps<{ products: Product[]; stores: StoreOption[]; selectedStoreUuid: string; logs: Page<Log>; filters: Record<string, string | undefined>; enabledModules: string[] }>();
const upgradeViolation = ref<UpgradeViolation | null>(null);
const hasExpiry = props.enabledModules.includes('specialty_expiry');
const negativeStockProducts = computed(() => props.products.filter((product) => Number(product.stock_qty) < 0));
const receive = useForm({ product_id: '' as number | '', quantity: 1, purchase_unit: false, batch_number: '', expiry_date: '', notes: '' });
const adjust = useForm({ product_id: '' as number | '', type: 'adjustment', quantity: 1, direction: 'out', notes: '' });
const filter = useForm({ product_id: props.filters.product_id || '', type: props.filters.type || '', from: props.filters.from || '', to: props.filters.to || '' });
function applyFilters() { router.get('/inventory', { ...filter.data(), store_uuid: props.selectedStoreUuid }, { preserveState: true, replace: true }); }
function selectStore(storeUuid: string) {
    router.get('/inventory', { store_uuid: storeUuid }, { preserveScroll: true, replace: true });
}
function storePath(path: string): string {
    return `${path}?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`;
}
const importOpen = ref(false);
const importFile = ref<File | null>(null);
const duplicateMode = ref<'FAIL_ON_DUPLICATE' | 'SKIP_EXISTING' | 'UPDATE_EXISTING'>('FAIL_ON_DUPLICATE');
const previewRows = ref<Array<Record<string, unknown>>>([]);
const previewErrors = ref<string[]>([]);
const previewLoading = ref(false);
const commitLoading = ref(false);
const commitMessage = ref('');
function captureUpgradeViolation(body: { error?: UpgradeViolation }, status: number): boolean {
    if ((status === 402 || status === 403) && body.error?.upgrade_required) {
        upgradeViolation.value = body.error;

        return true;
    }

    return false;
}

async function previewImport() {
    if (!importFile.value) return;
    previewLoading.value = true;
    previewErrors.value = [];
    upgradeViolation.value = null;
    commitMessage.value = '';
    const form = new FormData();
    form.append('file', importFile.value);
    form.append('duplicate_mode', duplicateMode.value);
    form.append('store_uuid', props.selectedStoreUuid);
    const response = await apiFetch('/api/csv/inventory/import/preview', { method: 'POST', body: form });
    const body = await response.json();
    if (!response.ok) {
        if (!captureUpgradeViolation(body, response.status)) {
            previewErrors.value = Object.values(body.errors || {}).flat().map(String);
        }
        previewRows.value = [];
    } else {
        previewRows.value = body.data.rows || [];
    }
    previewLoading.value = false;
}
async function commitImport() {
    if (!previewRows.value.length || previewErrors.value.length) return;
    commitLoading.value = true;
    commitMessage.value = '';
    const response = await apiFetch('/api/csv/inventory/import/commit', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            rows: previewRows.value,
            duplicate_mode: duplicateMode.value,
            store_uuid: props.selectedStoreUuid,
        }),
    });
    const body = await response.json();
    commitLoading.value = false;
    if (!response.ok) {
        if (!captureUpgradeViolation(body, response.status)) {
            commitMessage.value = Object.values(body.errors || {}).flat().join(' ') || 'Import rolled back.';
        }
        return;
    }
    commitMessage.value = `Created ${body.data.created}; updated ${body.data.updated}; skipped ${body.data.skipped}.`;
    router.reload({ only: ['products', 'logs'] });
}
async function downloadInventory() {
    upgradeViolation.value = null;
    const response = await apiFetch(`/api/csv/inventory/export?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`, {
        headers: { Accept: 'text/csv, application/json' },
    });
    if (!response.ok) {
        const body = await response.json();
        if (!captureUpgradeViolation(body, response.status)) {
            previewErrors.value = Object.values(body.errors || {}).flat().map(String);
        }

        return;
    }

    const downloadUrl = URL.createObjectURL(await response.blob());
    const anchor = document.createElement('a');
    anchor.href = downloadUrl;
    anchor.download = 'inventory.csv';
    anchor.click();
    URL.revokeObjectURL(downloadUrl);
}
</script>

<template>
    <Head title="Inventory" />
    <AppLayout :breadcrumbs="[{ title: 'Inventory', href: '/inventory' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div><h1 class="text-2xl font-semibold">Inventory management</h1><p class="text-sm text-muted-foreground">Receive stock, record adjustments, and review the audit trail.</p></div>
                <div class="flex flex-wrap items-end gap-2">
                    <label v-if="stores.length > 1" class="grid gap-1 text-sm">Branch
                        <select :value="selectedStoreUuid" class="min-h-11 rounded-md border bg-background px-3" @change="selectStore(($event.target as HTMLSelectElement).value)">
                            <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <button type="button" class="min-h-11 rounded-md border px-4 text-sm" @click="downloadInventory">Download Inventory CSV</button>
                    <button type="button" class="min-h-11 rounded-md bg-primary px-4 text-sm text-primary-foreground" @click="importOpen = true">Bulk Import CSV</button>
                </div>
            </header>
            <UpgradePromptBanner :violation="upgradeViolation" />

            <section v-if="importOpen" class="space-y-4 rounded-xl border bg-card p-5">
                <div class="flex items-center justify-between gap-3"><h2 class="font-semibold">Inventory Bulk Import</h2><button type="button" class="min-h-11 rounded-md border px-3 text-sm" @click="importOpen = false">Close</button></div>
                <div class="grid gap-3 md:grid-cols-3">
                    <label class="grid gap-1 text-sm md:col-span-2">CSV file<input type="file" accept=".csv,text/csv" class="min-h-11 rounded-md border bg-background px-3 py-2" @change="importFile = (($event.target as HTMLInputElement).files?.[0] ?? null)"></label>
                    <label class="grid gap-1 text-sm">Duplicate mode<select v-model="duplicateMode" class="min-h-11 rounded-md border bg-background px-3"><option value="FAIL_ON_DUPLICATE">FAIL_ON_DUPLICATE</option><option value="SKIP_EXISTING">SKIP_EXISTING</option><option value="UPDATE_EXISTING">UPDATE_EXISTING</option></select></label>
                </div>
                <button type="button" class="min-h-11 rounded-md border px-4 text-sm" :disabled="!importFile || previewLoading" @click="previewImport">{{ previewLoading ? 'Previewing...' : 'Preview Import' }}</button>
                <p v-for="message in previewErrors" :key="message" class="rounded-lg border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">{{ message }}</p>
                <div v-if="previewRows.length" class="space-y-3">
                    <p class="text-sm text-muted-foreground">{{ previewRows.length }} valid row(s) ready for review.</p>
                    <div class="max-h-64 overflow-auto rounded-lg border"><table class="w-full text-left text-sm"><thead class="border-b text-muted-foreground"><tr><th class="p-2">SKU</th><th>Name</th><th>Category</th><th>Stock</th><th>Selling</th></tr></thead><tbody class="divide-y"><tr v-for="(row, index) in previewRows" :key="index"><td class="p-2">{{ String(row.sku || '—') }}</td><td class="p-2">{{ String(row.name) }}</td><td class="p-2">{{ String(row.category) }}</td><td class="p-2">{{ String(row.stock_qty) }}</td><td class="p-2">{{ String(row.selling_price) }}</td></tr></tbody></table></div>
                </div>
                <div class="flex items-center justify-between gap-3">
                    <p v-if="commitMessage" class="text-sm" role="status">{{ commitMessage }}</p>
                    <button type="button" class="min-h-11 rounded-md bg-primary px-4 text-sm text-primary-foreground" :disabled="commitLoading || previewErrors.length > 0 || previewRows.length === 0" @click="commitImport">{{ commitLoading ? 'Committing...' : 'Commit Import' }}</button>
                </div>
            </section>
            <section v-if="negativeStockProducts.length" class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950" aria-labelledby="negative-stock-title">
                <h2 id="negative-stock-title" class="font-semibold">Negative stock to reconcile</h2>
                <p class="mt-1 text-sm">These items were sold while the store allowed overselling. Receive deliveries or adjust stock after reconciling physical inventory.</p>
                <ul class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    <li v-for="product in negativeStockProducts" :key="product.id" class="flex items-center justify-between gap-3 rounded-lg border border-amber-200 bg-white/70 p-3 text-sm">
                        <span class="font-medium">{{ product.name }}</span><strong class="tabular-nums">{{ product.stock_qty }} {{ product.unit_name }}</strong>
                    </li>
                </ul>
            </section>
            <section class="grid gap-6 lg:grid-cols-2">
                <form class="space-y-4 rounded-xl border bg-card p-5" @submit.prevent="receive.post(storePath('/inventory/stock-in'), { onSuccess: () => receive.reset() })">
                    <h2 class="font-semibold">Stock in</h2>
                    <p v-if="!products.length" class="rounded-lg bg-muted/50 p-3 text-sm text-muted-foreground">Add a product before receiving stock. <a href="/products" class="font-medium underline">Go to products</a></p>
                    <label class="grid gap-1 text-sm">Product<select v-model="receive.product_id" required :disabled="!products.length" class="min-h-11 rounded-md border bg-background px-3"><option value="">Select a product</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }} ({{ product.stock_qty }} {{ product.unit_name }})</option></select></label>
                    <label class="grid gap-1 text-sm">Quantity<input v-model.number="receive.quantity" type="number" min="0.01" step="0.01" required class="min-h-11 rounded-md border bg-background px-3"></label>
                    <label v-if="products.find(item => item.id === Number(receive.product_id))?.purchase_unit_name" class="flex items-center gap-2 text-sm"><input v-model="receive.purchase_unit" type="checkbox"> Quantity is in purchase units ({{ products.find(item => item.id === Number(receive.product_id))?.purchase_unit_name }}; {{ products.find(item => item.id === Number(receive.product_id))?.units_per_purchase }} per unit)</label>
                    <template v-if="hasExpiry">
                        <label class="grid gap-1 text-sm">Batch number<input v-model="receive.batch_number" maxlength="255" class="min-h-11 rounded-md border bg-background px-3"></label>
                        <label class="grid gap-1 text-sm">Expiry date<input v-model="receive.expiry_date" type="date" class="min-h-11 rounded-md border bg-background px-3"></label>
                    </template>
                    <label class="grid gap-1 text-sm">Notes<input v-model="receive.notes" class="min-h-11 rounded-md border bg-background px-3"></label>
                    <p v-if="Object.keys(receive.errors).length" class="text-sm text-destructive">Check the selected product and quantity, then try again.</p>
                    <button class="min-h-11 rounded-md bg-primary px-4 text-sm text-primary-foreground" :disabled="receive.processing || !products.length">Receive stock</button>
                </form>

                <form class="space-y-4 rounded-xl border bg-card p-5" @submit.prevent="adjust.post(storePath('/inventory/adjust'), { onSuccess: () => adjust.reset() })">
                    <h2 class="font-semibold">Adjustment / spoilage</h2>
                    <label class="grid gap-1 text-sm">Product<select v-model="adjust.product_id" required :disabled="!products.length" class="min-h-11 rounded-md border bg-background px-3"><option value="">Select a product</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }} ({{ product.stock_qty }} {{ product.unit_name }})</option></select></label>
                    <label class="grid gap-1 text-sm">Movement type<select v-model="adjust.type" class="min-h-11 rounded-md border bg-background px-3"><option value="adjustment">Stock adjustment</option><option value="spoilage">Spoilage</option></select></label>
                    <label v-if="adjust.type === 'adjustment'" class="grid gap-1 text-sm">Direction<select v-model="adjust.direction" class="min-h-11 rounded-md border bg-background px-3"><option value="in">Increase</option><option value="out">Decrease</option></select></label>
                    <label class="grid gap-1 text-sm">Quantity<input v-model.number="adjust.quantity" type="number" min="0.01" step="0.01" required class="min-h-11 rounded-md border bg-background px-3"></label>
                    <label class="grid gap-1 text-sm">Reason (required)<input v-model="adjust.notes" required class="min-h-11 rounded-md border bg-background px-3"></label>
                    <p v-if="Object.keys(adjust.errors).length" class="text-sm text-destructive">Check the quantity and reason. Stock cannot be reduced below zero.</p>
                    <button class="min-h-11 rounded-md bg-primary px-4 text-sm text-primary-foreground" :disabled="adjust.processing || !products.length">Save movement</button>
                </form>
            </section>

            <section class="space-y-4 rounded-xl border bg-card p-5">
                <h2 class="font-semibold">Inventory movement log</h2>
                <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5" @submit.prevent="applyFilters">
                    <select v-model="filter.product_id" class="rounded-md border bg-background px-3 py-2 text-sm"><option value="">All products</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }}</option></select>
                    <select v-model="filter.type" class="rounded-md border bg-background px-3 py-2 text-sm"><option value="">All movement types</option><option v-for="type in ['stock_in', 'sale', 'void_return', 'void_restore', 'adjustment', 'spoilage']" :key="type" :value="type">{{ type }}</option></select>
                    <input v-model="filter.from" type="date" aria-label="From date" class="rounded-md border bg-background px-3 py-2 text-sm">
                    <input v-model="filter.to" type="date" aria-label="To date" class="rounded-md border bg-background px-3 py-2 text-sm">
                    <button class="rounded-md border px-4 py-2 text-sm">Filter</button>
                </form>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[700px] text-left text-sm">
                        <thead class="border-b text-muted-foreground"><tr><th class="py-2">Date</th><th>Product</th><th>Type</th><th>Change</th><th>Balance</th><th>User / Notes</th></tr></thead>
                        <tbody class="divide-y">
                            <tr v-for="log in logs.data" :key="log.id">
                                <td class="py-3">{{ new Date(log.created_at).toLocaleString() }}</td><td>{{ log.product?.name || 'Archived product' }}</td><td>{{ log.type }}</td>
                                <td :class="Number(log.qty_change) < 0 ? 'text-rose-700' : 'text-emerald-700'">{{ Number(log.qty_change) > 0 ? '+' : '' }}{{ log.qty_change }}</td>
                                <td>{{ log.qty_after }}</td><td>{{ log.user?.name || 'System' }}<div v-if="log.batch_number || log.expiry_date" class="text-xs text-muted-foreground">Batch {{ log.batch_number || '—' }} · Expires {{ log.expiry_date || '—' }}</div><div class="text-xs text-muted-foreground">{{ log.notes || '—' }}</div></td>
                            </tr>
                            <tr v-if="!logs.data.length"><td colspan="6" class="py-8 text-center text-muted-foreground">No stock movements found. New receipts and adjustments will appear here.</td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="flex flex-wrap gap-2">
                    <button v-for="link in logs.links" :key="link.label" :disabled="!link.url" class="rounded border px-3 py-1 text-sm disabled:opacity-40" :class="{ 'bg-primary text-primary-foreground': link.active }" @click="link.url && router.get(link.url)">{{ link.label.replace('&laquo;', '‹').replace('&raquo;', '›') }}</button>
                </nav>
            </section>
        </main>
    </AppLayout>
</template>
