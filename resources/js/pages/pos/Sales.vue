<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import CustomerReceipt from '@/components/CustomerReceipt.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

type Sale = {
    id: number; uuid: string; order_number: string; daily_order_no: number | null;
    order_type: string | null; table_label: string | null; subtotal: string; discount_amount: string;
    discount_reason: string | null; loyalty_discount_php: string; grand_total: string; total_cost: string;
    status: string; sold_at: string; cashier: { name: string };
    receipt_loyalty?: {
        customer: { name: string; phone: string };
        stamps_balance: number; stamps_earned: number; stamps_redeemed: number; stamps_required: number | null;
    } | null;
    items: Array<{
        id: number; product_name: string; variant_name: string | null; unit_name: string | null;
        batch_number: string | null; expiry_date: string | null;
        modifiers_json: Array<{ name: string; additional_price?: number }> | null;
        quantity: string; unit_price: string; line_total: string; assigned_staff_id: number | null;
        assigned_staff: { name: string } | null; service_status: string | null; item_note: string | null;
        commission_amount: string;
    }>;
    payments: Array<{ method: string; amount: string; reference_number: string | null; amount_tendered: string | null; change_amount: string }>;
    voided_by: { name: string } | null; voided_at: string | null; void_reason: string | null;
    inventory_restored: boolean | null; voided_on_prior_shift: boolean;
};
type StaffSummary = { staff_id: number; name: string; jobs: number; sales_total: number; commission_total: number };
type StoreOption = { store_uuid: string; name: string };
type Page<T> = { data: T[]; links: Array<{ url: string | null; label: string; active: boolean }> };
type ReceiptSettings = {
    store_name: string; store_address: string | null; contact_number: string | null; store_mode: string;
    receipt_header_note: string | null; receipt_address: string | null; receipt_contact: string | null;
    receipt_tin: string | null; receipt_footer_note: string | null; receipt_footer: string | null;
    receipt_paper_width: string;
};
const props = defineProps<{
    sales: Page<Sale>;
    filters: { store_uuid?: string; from?: string; to?: string; status?: string };
    stores: StoreOption[];
    selectedStoreUuid: string;
    reportsLevel: string;
    enabledModules: string[];
    staffBreakdown: StaffSummary[];
    canViewStaffCommission: boolean;
    receiptSettings: ReceiptSettings | null;
}>();
const hasService = props.enabledModules.includes('service');
const page = usePage<{ auth: { user: { id: number; role: string } } }>();
const from = ref(props.filters.from || '');
const to = ref(props.filters.to || '');
const status = ref(props.filters.status || '');
const selectedStoreUuid = ref(props.selectedStoreUuid);
const selected = ref<Sale | null>(null);
const receiptSale = ref<Sale | null>(null);
const receiptOpen = ref(false);
const receiptActionError = ref('');
const receiptReprintedAt = ref<string | null>(null);
const voidForm = useForm({ manager_pin: '', void_reason: '', inventory_restored: true });
function filterSales() {
    router.get('/sales', {
        store_uuid: selectedStoreUuid.value,
        from: from.value,
        to: to.value,
        status: status.value,
    }, { preserveState: true, replace: true });
}
function downloadSalesCsv() {
    const params = new URLSearchParams();
    params.set('store_uuid', selectedStoreUuid.value);
    if (from.value) params.set('from', from.value);
    if (to.value) params.set('to', to.value);
    window.location.href = `/api/csv/sales/export${params.size ? `?${params}` : ''}`;
}
function showSale(sale: Sale) { selected.value = sale; (document.getElementById('sale-detail') as HTMLDialogElement).showModal(); }
function showReceipt(sale: Sale) {
    receiptSale.value = sale;
    receiptReprintedAt.value = new Date().toISOString();
    receiptActionError.value = '';
    receiptOpen.value = true;
}
function printReceipt() {
    if (!receiptSale.value) return;
    router.post(`/sales/${receiptSale.value.id}/receipt/reprint`, {}, {
        preserveScroll: true,
        onSuccess: () => {
            const cleanup = () => document.body.classList.remove('receipt-printing');
            document.body.classList.add('receipt-printing');
            window.addEventListener('afterprint', cleanup, { once: true });
            window.print();
            window.setTimeout(cleanup, 120000);
        },
        onError: () => { receiptActionError.value = 'The reprint could not be recorded. Please retry while online.'; },
    });
}
function canUpdateServiceItem(item: Sale['items'][number]) {
    return page.props.auth.user.role === 'tenant_admin' || item.assigned_staff_id === page.props.auth.user.id;
}
function updateServiceStatus(item: Sale['items'][number], event: Event) {
    const serviceStatus = (event.target as HTMLSelectElement).value;
    router.put(`/sale-items/${item.id}/service-status`, { service_status: serviceStatus }, {
        preserveScroll: true,
        onSuccess: () => { item.service_status = serviceStatus; },
    });
}
function voidSale() {
    if (!selected.value) return;
    voidForm.post(`/sales/${selected.value.id}/void`, {
        preserveScroll: true,
        onSuccess: () => {
            (document.getElementById('sale-detail') as HTMLDialogElement).close();
            selected.value = null;
            voidForm.reset();
        },
    });
}
</script>

<template>
    <Head title="Sales Transaction Log" />
    <AppLayout :breadcrumbs="[{ title: 'Sales Log', href: '/sales' }]">
        <main class="min-w-0 w-full space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div><h1 class="text-2xl font-semibold">Sales transaction log</h1><p class="text-sm text-muted-foreground">Completed and voided transactions with payment references and audit history.</p></div>
                <button type="button" class="min-h-11 rounded-md border px-4 text-sm" @click="downloadSalesCsv">Download Sales CSV</button>
            </header>
            <p v-if="reportsLevel !== 'full'" class="rounded-lg border bg-muted/40 p-3 text-sm text-muted-foreground">Profit and cost reports are available on Standard and Premium plans. <a href="/billing" class="underline">View plans</a>.</p>
            <section v-if="hasService && staffBreakdown.length" class="rounded-xl border bg-card p-5">
                <h2 class="font-semibold">Staff sales & commission</h2>
                <p class="mt-1 text-sm text-muted-foreground">Based on assigned service items in the selected date range.</p>
                <div class="mt-3 divide-y">
                    <div v-for="staff in staffBreakdown" :key="staff.staff_id" class="flex flex-wrap justify-between gap-2 py-3 text-sm">
                        <span class="font-medium">{{ staff.name }} · {{ staff.jobs }} item{{ staff.jobs === 1 ? '' : 's' }}</span>
                        <span>{{ new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(staff.sales_total)) }} sales · {{ new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(Number(staff.commission_total)) }} commission</span>
                    </div>
                </div>
            </section>
            <section class="space-y-4 rounded-xl border bg-card p-5">
                <form class="grid gap-3 sm:grid-cols-5" @submit.prevent="filterSales">
                    <label class="grid gap-1 text-sm">Branch
                        <select v-model="selectedStoreUuid" class="rounded-md border bg-background px-3 py-2">
                            <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">From<input v-model="from" type="date" class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">To<input v-model="to" type="date" class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Status<select v-model="status" class="rounded-md border bg-background px-3 py-2"><option value="">All statuses</option><option value="completed">Completed</option><option value="voided">Voided</option></select></label>
                    <button class="self-end rounded-md border px-4 py-2 text-sm">Apply filters</button>
                </form>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[800px] text-left text-sm">
                        <thead class="border-b text-muted-foreground"><tr><th class="py-2">Order</th><th>Sold at</th><th>Cashier</th><th>Payment</th><th>Total</th><th>Status</th><th></th></tr></thead>
                        <tbody class="divide-y">
                            <tr v-for="sale in sales.data" :key="sale.id">
                                <td class="py-3 font-medium">{{ sale.order_number }}<div v-if="sale.order_type" class="text-xs font-normal capitalize text-muted-foreground">{{ sale.order_type.replace('_', ' ') }}{{ sale.table_label ? ` · ${sale.table_label}` : '' }}</div></td><td>{{ new Date(sale.sold_at).toLocaleString() }}</td><td>{{ sale.cashier.name }}</td>
                                <td class="capitalize">{{ [...new Set(sale.payments.map(payment => payment.method))].join(', ') || '—' }}</td>
                                <td>₱{{ sale.grand_total }}</td><td><span class="rounded-full px-2 py-1 text-xs" :class="sale.status === 'voided' ? 'bg-rose-100 text-rose-800' : 'bg-emerald-100 text-emerald-800'">{{ sale.status }}</span></td>
                                <td><div class="flex items-center gap-2"><button class="min-h-11 px-2 font-medium underline" @click="showSale(sale)">Details</button><button class="min-h-11 px-2 font-medium underline" @click="showReceipt(sale)">View / Reprint Receipt</button></div></td>
                            </tr>
                            <tr v-if="!sales.data.length"><td colspan="7" class="py-8 text-center text-muted-foreground">No sales recorded for this date range. <a href="/pos/terminal" class="ml-1 font-medium underline">Open POS terminal</a></td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="flex flex-wrap gap-2"><button v-for="link in sales.links" :key="link.label" :disabled="!link.url" class="rounded border px-3 py-1 text-sm disabled:opacity-40" :class="{ 'bg-primary text-primary-foreground': link.active }" @click="link.url && router.get(link.url)">{{ link.label.replace('&laquo;', '‹').replace('&raquo;', '›') }}</button></nav>
            </section>
            <dialog id="sale-detail" class="w-[min(42rem,calc(100%-2rem))] rounded-xl border bg-card p-0 shadow-xl backdrop:bg-black/50">
                <template v-if="selected">
                    <div class="flex items-start justify-between border-b p-5"><div><h2 class="text-lg font-semibold">Order {{ selected.order_number }}</h2><p class="text-sm text-muted-foreground">{{ new Date(selected.sold_at).toLocaleString() }} · {{ selected.cashier.name }}</p></div><form method="dialog"><button class="min-h-11 rounded border px-3 text-sm">Close</button></form></div>
                    <div class="max-h-[70vh] space-y-5 overflow-y-auto p-5">
                        <section><h3 class="mb-2 font-semibold">Items</h3><div v-for="item in selected.items" :key="item.id" class="grid gap-2 border-b py-2 text-sm sm:grid-cols-[1fr_auto]"><div><p>{{ item.product_name }}{{ item.variant_name ? ` · ${item.variant_name}` : '' }} × {{ item.quantity }}</p><p v-if="item.modifiers_json?.length" class="text-xs text-muted-foreground">{{ item.modifiers_json.map(modifier => modifier.name).join(', ') }}</p><p v-if="item.assigned_staff" class="text-xs text-muted-foreground">Assigned to {{ item.assigned_staff.name }}<template v-if="canViewStaffCommission"> · commission ₱{{ item.commission_amount }}</template></p><p v-if="item.item_note" class="text-xs text-muted-foreground">Note: {{ item.item_note }}</p></div><div class="flex items-center justify-between gap-3 sm:flex-col sm:items-end"><span>₱{{ item.line_total }}</span><label v-if="hasService && canUpdateServiceItem(item)" class="grid gap-1 text-xs">Job status<select :value="item.service_status || 'pending'" class="min-h-10 rounded-md border bg-background px-2" @change="updateServiceStatus(item, $event)"><option value="pending">Pending</option><option value="ready">Ready</option><option value="claimed">Claimed</option></select></label></div></div></section>
                        <section><h3 class="mb-2 font-semibold">Payments</h3><div v-for="(payment, index) in selected.payments" :key="index" class="flex justify-between border-b py-2 text-sm"><span class="capitalize">{{ payment.method }}<span v-if="payment.reference_number" class="block text-xs text-muted-foreground">Reference: {{ payment.reference_number }}</span></span><span>₱{{ payment.amount }}<span v-if="payment.change_amount !== '0.00'" class="block text-xs text-muted-foreground">Change ₱{{ payment.change_amount }}</span></span></div></section>
                        <section v-if="selected.status === 'voided'" class="rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm"><h3 class="font-semibold text-rose-900">Void audit trail</h3><p>Voided by {{ selected.voided_by?.name || 'Unknown' }} · {{ selected.voided_at ? new Date(selected.voided_at).toLocaleString() : '—' }}</p><p class="mt-1">Reason: {{ selected.void_reason }}</p><p>Inventory restored: {{ selected.inventory_restored ? 'Yes' : 'No' }}<span v-if="selected.voided_on_prior_shift"> · Owner override from a prior shift/day</span></p></section>
                        <div class="border-t pt-3 text-right text-sm">Subtotal ₱{{ selected.subtotal }} · Discount ₱{{ selected.discount_amount }}<p class="mt-1 text-lg font-semibold">Total ₱{{ selected.grand_total }}</p></div>
                        <form v-if="selected.status === 'completed'" class="space-y-3 rounded-lg border border-rose-200 p-4" @submit.prevent="voidSale">
                            <h3 class="font-semibold text-rose-900">Void this sale</h3>
                            <label class="grid gap-1 text-sm">Manager PIN<input v-model="voidForm.manager_pin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" required class="min-h-11 rounded-md border bg-background px-3"></label>
                            <p v-if="voidForm.errors.manager_pin" class="text-sm text-destructive">The manager PIN could not be verified. Ask an active manager to enter their PIN.</p>
                            <label class="grid gap-1 text-sm">Reason<input v-model="voidForm.void_reason" required maxlength="1000" class="min-h-11 rounded-md border bg-background px-3"></label>
                            <p v-if="voidForm.errors.void_reason" class="text-sm text-destructive">Enter a reason for the void.</p>
                            <label class="flex items-start gap-3 text-sm"><input v-model="voidForm.inventory_restored" type="checkbox" class="mt-1 size-4"><span><span class="block font-medium">Restore items to inventory</span><span class="text-xs text-muted-foreground">Uncheck for spoiled, damaged, or prepared items that should not return to sellable stock.</span></span></label>
                            <button class="min-h-11 rounded-md bg-rose-700 px-4 text-sm text-white" :disabled="voidForm.processing">Confirm void</button>
                        </form>
                    </div>
                </template>
            </dialog>
            <Teleport to="body">
                <div v-if="receiptOpen && receiptSale" class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-3 sm:p-6">
                    <section class="flex max-h-[calc(100dvh-1.5rem)] w-full max-w-lg flex-col overflow-hidden rounded-2xl border bg-card shadow-2xl sm:max-h-[calc(100dvh-3rem)]" role="dialog" aria-modal="true" aria-labelledby="reprint-receipt-title">
                        <header class="receipt-actions flex shrink-0 items-center justify-between gap-3 border-b p-3 sm:p-4">
                            <div><p class="text-xs font-semibold uppercase tracking-wide text-amber-700">Sales history</p><h2 id="reprint-receipt-title" class="text-lg font-bold">View / Reprint Receipt</h2></div>
                            <button type="button" class="min-h-11 shrink-0 rounded-lg border px-3 text-sm font-medium" @click="receiptOpen = false">Close</button>
                        </header>
                        <div class="min-h-0 flex-1 overflow-y-auto bg-slate-100 p-3 sm:p-4">
                            <CustomerReceipt
                                :sale="receiptSale"
                                :settings="receiptSettings"
                                :store-mode="receiptSettings?.store_mode"
                                :is-reprint="true"
                                :reprinted-at="receiptReprintedAt"
                            />
                        </div>
                        <p v-if="receiptActionError" class="receipt-actions px-4 pt-3 text-sm text-destructive" role="alert">{{ receiptActionError }}</p>
                        <footer class="receipt-actions grid shrink-0 grid-cols-1 gap-2 border-t p-3 sm:grid-cols-2 sm:p-4">
                            <button type="button" class="min-h-12 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground" @click="printReceipt">Print Receipt</button>
                            <button type="button" class="min-h-12 rounded-lg border px-4 text-sm font-semibold" @click="receiptOpen = false">Close</button>
                        </footer>
                    </section>
                </div>
            </Teleport>
        </main>
    </AppLayout>
</template>
