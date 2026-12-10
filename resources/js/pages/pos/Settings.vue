<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import CustomerReceipt from '@/components/CustomerReceipt.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Coffee, Pill, Scale, Scissors, Store, Utensils } from 'lucide-vue-next';
import { computed, type Component } from 'vue';

type PaymentMethod = 'cash' | 'gcash' | 'maya' | 'bank_transfer';
type QrField = 'gcash_qr' | 'maya_qr' | 'bank_transfer_qr';
type PaymentConfig = {
    cash?: { enabled?: boolean };
    gcash?: { enabled?: boolean };
    maya?: { enabled?: boolean };
    bank_transfer?: { enabled?: boolean };
    gcash_qr_path?: string;
    maya_qr_path?: string;
    bank_transfer_qr_path?: string;
};
type Settings = {
    store_name: string; store_address: string | null; contact_number: string | null; store_mode: string;
    enabled_modules: string[] | null; receipt_footer: string | null;
    receipt_header_note: string | null; receipt_address: string | null; receipt_contact: string | null;
    receipt_tin: string | null; receipt_footer_note: string | null; receipt_paper_width: string | null;
    payment_config: PaymentConfig | null;
    allow_negative_stock: boolean; require_pin_for_line_void: boolean;
    vat_registered: boolean; vat_rate: string | number;
};
type Preset = { label: string; description: string; icon: string; modules: string[] };
const props = defineProps<{
    settings: Settings | null;
    presets: Record<string, Preset>;
    moduleOptions: Record<string, string>;
    availableModules: string[];
    canManageBusinessSettings: boolean;
}>();
const settings = props.settings;
const iconComponents: Record<string, Component> = { Store, Coffee, Utensils, Pill, Scissors, Scale };
const presetEntries = Object.entries(props.presets);
const paymentMethods: Array<{ key: PaymentMethod; label: string }> = [
    { key: 'cash', label: 'Cash' },
    { key: 'gcash', label: 'GCash' },
    { key: 'maya', label: 'Maya' },
    { key: 'bank_transfer', label: 'Bank transfer' },
];
const qrFields: Array<{ key: QrField; label: string; path?: string }> = [
    { key: 'gcash_qr', label: 'GCash QR', path: settings?.payment_config?.gcash_qr_path },
    { key: 'maya_qr', label: 'Maya QR', path: settings?.payment_config?.maya_qr_path },
    { key: 'bank_transfer_qr', label: 'Bank QR', path: settings?.payment_config?.bank_transfer_qr_path },
];
const form = useForm<{
    store_name: string; store_address: string; contact_number: string; store_mode: string; enabled_modules: string[]; receipt_footer: string;
    receipt_header_note: string; receipt_address: string; receipt_contact: string; receipt_tin: string;
    receipt_footer_note: string; receipt_paper_width: '58mm' | '80mm';
    manager_pin: string; payment_config: Record<PaymentMethod, { enabled: boolean }>;
    gcash_qr: File | null; maya_qr: File | null; bank_transfer_qr: File | null;
    allow_negative_stock: boolean; require_pin_for_line_void: boolean;
    vat_registered: boolean; vat_rate: number;
}>({
    store_name: settings?.store_name || 'MSME POS Demo Store',
    store_address: settings?.store_address || '',
    contact_number: settings?.contact_number || '',
    store_mode: settings?.store_mode || 'retail',
    enabled_modules: settings?.enabled_modules || [settings?.store_mode || 'retail'],
    receipt_footer: settings?.receipt_footer || '',
    receipt_header_note: settings?.receipt_header_note || '',
    receipt_address: settings?.receipt_address || '',
    receipt_contact: settings?.receipt_contact || '',
    receipt_tin: settings?.receipt_tin || '',
    receipt_footer_note: settings?.receipt_footer_note || 'Thank you for supporting local!',
    receipt_paper_width: settings?.receipt_paper_width === '80mm' ? '80mm' : '58mm',
    manager_pin: '',
    allow_negative_stock: settings?.allow_negative_stock
        ?? ['retail', 'cafe', 'restaurant', 'service'].includes(settings?.store_mode || 'retail'),
    require_pin_for_line_void: settings?.require_pin_for_line_void ?? false,
    vat_registered: settings?.vat_registered ?? false,
    vat_rate: Number(settings?.vat_rate ?? 12),
    payment_config: {
        cash: { enabled: settings?.payment_config?.cash?.enabled ?? true },
        gcash: { enabled: settings?.payment_config?.gcash?.enabled ?? false },
        maya: { enabled: settings?.payment_config?.maya?.enabled ?? false },
        bank_transfer: { enabled: settings?.payment_config?.bank_transfer?.enabled ?? false },
    },
    gcash_qr: null as File | null,
    maya_qr: null as File | null,
    bank_transfer_qr: null as File | null,
});
const receiptPreviewSettings = computed(() => ({
    store_name: form.store_name,
    store_address: form.store_address,
    contact_number: form.contact_number,
    receipt_header_note: form.receipt_header_note,
    receipt_address: form.receipt_address,
    receipt_contact: form.receipt_contact,
    receipt_tin: form.receipt_tin,
    receipt_footer_note: form.receipt_footer_note,
    receipt_paper_width: form.receipt_paper_width,
}));
const receiptPreviewSale = {
    order_number: 'POS-DEMO-001',
    daily_order_no: 1,
    order_type: 'dine_in',
    table_label: 'Table 4',
    sold_at: new Date().toISOString(),
    cashier_name: 'Sample Cashier',
    subtotal: 240,
    discount_amount: 0,
    grand_total: 240,
    sale_items: [{
        product_name: 'Iced Coffee',
        variant_name: 'Large',
        quantity: 2,
        unit_name: 'cup',
        unit_price: 120,
        line_total: 240,
        modifiers_json: [{ name: 'Extra shot' }],
        item_note: 'Less ice',
    }],
    payments: [{ method: 'cash', amount: 240, amount_tendered: 500, change_amount: 260 }],
};
function selectPreset(mode: string) {
    if (!props.availableModules.includes(mode)) return;
    form.store_mode = mode;
    form.enabled_modules = [...(props.presets[mode]?.modules ?? [mode])];
}
function toggleModule(module: string, enabled: boolean) {
    if (!props.availableModules.includes(module) || module === form.store_mode) return;
    form.enabled_modules = enabled
        ? [...new Set([...form.enabled_modules, module])]
        : form.enabled_modules.filter((item) => item !== module);
}
function fileInput(event: Event, field: QrField) {
    form[field] = (event.target as HTMLInputElement).files?.[0] ?? null;
}
</script>

<template>
    <Head title="Store Settings" />
    <AppLayout :breadcrumbs="[{ title: 'Store Settings', href: '/store-settings' }]">
        <main class="mx-auto w-full max-w-4xl space-y-6 p-4 md:p-6">
            <header><h1 class="text-2xl font-semibold">Store settings</h1><p class="text-sm text-muted-foreground">Configure POS access, inventory handling, tax, receipts, and store details.</p></header>
            <form class="space-y-6 rounded-xl border bg-card p-5 md:p-7" @submit.prevent="form.post('/store-settings', { forceFormData: true })">
                <section class="space-y-4 border-t pt-5">
                    <div><h2 class="font-semibold">POS inventory and void controls</h2><p class="text-sm text-muted-foreground">These controls apply to all registers in this tenant.</p></div>
                    <label class="flex items-start gap-3 rounded-lg border p-3 text-sm">
                        <input v-model="form.allow_negative_stock" type="checkbox" class="mt-1 size-4">
                        <span><span class="block font-medium">Allow negative stock (oversell with warning)</span><span class="text-xs text-muted-foreground">Strict Botika and Fresh/Bulk stock tracking is recommended. Untracked services are never stock-blocked.</span></span>
                    </label>
                    <label class="flex items-start gap-3 rounded-lg border p-3 text-sm">
                        <input v-model="form.require_pin_for_line_void" type="checkbox" class="mt-1 size-4">
                        <span><span class="block font-medium">Require Manager PIN to remove or reduce cart items</span><span class="text-xs text-muted-foreground">Every pre-checkout removal is audit logged; enabling this requires a Manager or Owner authorization.</span></span>
                    </label>
                    <div v-if="canManageBusinessSettings" class="grid gap-3 rounded-lg border p-3 sm:grid-cols-2">
                        <label class="flex items-start gap-3 text-sm sm:col-span-2">
                            <input v-model="form.vat_registered" type="checkbox" class="mt-1 size-4">
                            <span><span class="block font-medium">VAT-registered store</span><span class="text-xs text-muted-foreground">Existing selling prices remain VAT-inclusive. Classify each product before selling when VAT is enabled.</span></span>
                        </label>
                        <label v-if="form.vat_registered" class="grid gap-1 text-sm">VAT rate (%)<input v-model.number="form.vat_rate" type="number" min="0.01" max="100" step="0.01" required class="min-h-11 rounded-md border bg-background px-3"></label>
                    </div>
                    <p v-if="form.errors.allow_negative_stock || form.errors.require_pin_for_line_void || form.errors.vat_registered || form.errors.vat_rate" class="text-sm text-destructive">Check the POS settings and try again.</p>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-4">
                    <h2 class="font-semibold">Store profile</h2>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm sm:col-span-2">Store name<input v-model="form.store_name" required class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Contact number<input v-model="form.contact_number" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm sm:col-span-2">Address<textarea v-model="form.store_address" rows="2" class="rounded-md border bg-background px-3 py-2"></textarea></label>
                    </div>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-4 border-t pt-5">
                    <div><h2 class="font-semibold">Customer receipt</h2><p class="text-sm text-muted-foreground">Configure the customer-facing header, footer, and thermal paper width. The BIR disclaimer is always printed.</p></div>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm sm:col-span-2">Header note<textarea v-model="form.receipt_header_note" rows="2" maxlength="1000" class="rounded-md border bg-background px-3 py-2" placeholder="Optional message below your store details"></textarea></label>
                        <label class="grid gap-1 text-sm sm:col-span-2">Receipt address<textarea v-model="form.receipt_address" rows="2" maxlength="1000" class="rounded-md border bg-background px-3 py-2" placeholder="Leave blank to use the store address"></textarea></label>
                        <label class="grid gap-1 text-sm">Receipt contact<input v-model="form.receipt_contact" maxlength="50" class="rounded-md border bg-background px-3 py-2" placeholder="Leave blank to use the store contact"></label>
                        <label class="grid gap-1 text-sm">TIN (optional)<input v-model="form.receipt_tin" maxlength="50" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Footer note<input v-model="form.receipt_footer_note" maxlength="500" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Thermal paper width<select v-model="form.receipt_paper_width" class="rounded-md border bg-background px-3 py-2"><option value="58mm">58 mm</option><option value="80mm">80 mm</option></select></label>
                    </div>
                    <div class="rounded-xl bg-muted/50 p-4">
                        <h3 class="mb-3 text-sm font-semibold">Live receipt preview</h3>
                        <div class="flex justify-center overflow-x-auto rounded-lg border bg-slate-200 p-3">
                            <CustomerReceipt :sale="receiptPreviewSale" :settings="receiptPreviewSettings" :store-mode="form.store_mode" />
                        </div>
                    </div>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-4 border-t pt-5">
                    <div><h2 class="font-semibold">Business type</h2><p class="text-sm text-muted-foreground">Choose a preset to reset the enabled modules to the basics for that business.</p></div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <button v-for="[mode, preset] in presetEntries" :key="mode" type="button" class="min-h-32 rounded-xl border p-4 text-left transition hover:border-primary disabled:cursor-not-allowed disabled:opacity-50" :class="form.store_mode === mode ? 'border-primary bg-primary/5 ring-1 ring-primary' : ''" :disabled="!availableModules.includes(mode)" @click="selectPreset(mode)">
                            <component :is="iconComponents[preset.icon]" class="mb-3 size-5 text-primary" aria-hidden="true" />
                            <span class="block font-medium">{{ preset.label }}</span>
                            <span class="mt-1 block text-xs text-muted-foreground">{{ preset.description }}</span>
                            <span v-if="!availableModules.includes(mode)" class="mt-2 block text-xs font-medium text-amber-700">Upgrade your plan to enable</span>
                        </button>
                    </div>
                    <p v-if="form.errors.store_mode" class="text-sm text-destructive">{{ form.errors.store_mode }}</p>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-3 border-t pt-5">
                    <div><h2 class="font-semibold">Optional modules</h2><p class="text-sm text-muted-foreground">Turn on only what your store needs. Your plan controls which modules are available.</p></div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label v-for="(label, module) in moduleOptions" :key="module" class="flex min-h-14 items-start gap-3 rounded-lg border p-3" :class="availableModules.includes(module) ? '' : 'opacity-55'">
                            <input type="checkbox" class="mt-1 size-4" :checked="form.enabled_modules.includes(module)" :disabled="!availableModules.includes(module) || form.store_mode === module" @change="toggleModule(module, ($event.target as HTMLInputElement).checked)">
                            <span><span class="block text-sm font-medium">{{ label }}</span><span class="text-xs text-muted-foreground">{{ module === 'loyalty' ? 'Digital stamp cards for regular customers.' : presets[module]?.description }}<template v-if="form.store_mode === module"> · Required by the selected preset</template><template v-else-if="!availableModules.includes(module)"> · Upgrade your plan to enable</template></span></span>
                        </label>
                    </div>
                    <p v-if="form.errors.enabled_modules" class="text-sm text-destructive">{{ form.errors.enabled_modules }}</p>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-4 border-t pt-5">
                    <h2 class="font-semibold">Accepted payments</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label v-for="method in paymentMethods" :key="method.key" class="flex items-center gap-3 rounded-lg border p-3">
                            <input v-model="form.payment_config[method.key].enabled" type="checkbox">
                            <span>{{ method.label }}</span>
                        </label>
                    </div>
                    <div class="grid gap-4 sm:grid-cols-3">
                        <label v-for="qr in qrFields" :key="qr.key" class="grid gap-2 text-sm">
                            <span>{{ qr.label }}</span>
                            <img v-if="qr.path" :src="`/storage/${qr.path}`" :alt="`${qr.label} image`" class="h-24 w-24 rounded border object-contain">
                            <input type="file" accept="image/*" class="rounded-md border bg-background px-2 py-2 text-xs" @change="fileInput($event, qr.key)">
                        </label>
                    </div>
                </section>
                <section v-if="canManageBusinessSettings" class="space-y-3 border-t pt-5">
                    <h2 class="font-semibold">Manager PIN</h2>
                    <p class="text-sm text-muted-foreground">Set a new 4–6 digit PIN for your account. The PIN is stored as a hash and is used to authorize voids.</p>
                    <input v-model="form.manager_pin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" placeholder="Leave blank to keep current PIN" class="w-full max-w-sm rounded-md border bg-background px-3 py-2">
                </section>
                <div class="flex items-center gap-4 border-t pt-5">
                    <button class="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground" :disabled="form.processing">Save settings</button>
                    <span v-if="form.recentlySuccessful" class="text-sm text-emerald-700">Saved successfully.</span>
                    <span v-if="form.hasErrors" class="text-sm text-destructive">Check the form for errors.</span>
                </div>
            </form>
        </main>
    </AppLayout>
</template>
