<script setup lang="ts">
import { computed } from 'vue';

type ReceiptItem = {
    uuid?: string;
    id?: number;
    product_name: string;
    variant_name?: string | null;
    quantity: number | string;
    unit_name?: string | null;
    unit_price: number | string;
    line_total: number | string;
    modifiers_json?: Array<{ name: string; additional_price?: number | string }> | null;
    item_note?: string | null;
    batch_number?: string | null;
    expiry_date?: string | null;
    assigned_staff?: { name: string } | null;
};

type ReceiptPayment = {
    method: string;
    amount: number | string;
    amount_tendered?: number | string | null;
    change_amount?: number | string | null;
    reference_number?: string | null;
};

type LoyaltyReceipt = {
    customer?: { name?: string; phone?: string } | null;
    program_type?: 'stamps' | 'points';
    stamps_balance?: number | null;
    stamps_earned?: number | null;
    stamps_redeemed?: number | null;
    stamps_required?: number | null;
    points_balance?: number | null;
    points_earned?: number | null;
    points_redeemed?: number | null;
};

type ReceiptSale = {
    uuid?: string;
    order_number?: string;
    daily_order_no?: number | null;
    order_type?: string | null;
    table_label?: string | null;
    sold_at?: string | null;
    cashier?: { name?: string } | null;
    cashier_name?: string | null;
    subtotal?: number | string;
    discount_amount?: number | string;
    discount_reason?: string | null;
    loyalty_discount_php?: number | string;
    grand_total?: number | string;
    status?: string;
    voided_at?: string | null;
    void_reason?: string | null;
    voided_by?: { name?: string } | null;
    voided_by_user?: { name?: string } | null;
    offline_queued?: boolean;
    synced?: boolean;
    sale_items?: ReceiptItem[];
    items?: ReceiptItem[];
    payments?: ReceiptPayment[];
    loyalty_result?: LoyaltyReceipt | null;
    receipt_loyalty?: LoyaltyReceipt | null;
    customer_snapshot?: { name?: string; phone?: string } | null;
};

type ReceiptSettings = {
    store_name?: string | null;
    store_address?: string | null;
    contact_number?: string | null;
    receipt_header_note?: string | null;
    receipt_address?: string | null;
    receipt_contact?: string | null;
    receipt_tin?: string | null;
    receipt_footer_note?: string | null;
    receipt_footer?: string | null;
    receipt_paper_width?: string | null;
};

const props = withDefaults(defineProps<{
    sale: ReceiptSale;
    settings?: ReceiptSettings | null;
    storeMode?: string;
    loyaltyCustomer?: { name: string; phone: string } | null;
    isReprint?: boolean;
    reprintedAt?: string | null;
}>(), {
    settings: null,
    storeMode: 'retail',
    loyaltyCustomer: null,
    isReprint: false,
    reprintedAt: null,
});

const paperWidth = computed(() => props.settings?.receipt_paper_width === '80mm' ? '80mm' : '58mm');
const items = computed(() => props.sale.sale_items ?? props.sale.items ?? []);
const loyalty = computed(() => props.sale.receipt_loyalty ?? props.sale.loyalty_result ?? null);
const stampRequirement = computed(() => Number(loyalty.value?.stamps_required ?? 0));
const storeAddress = computed(() => props.settings?.receipt_address || props.settings?.store_address);
const storeContact = computed(() => props.settings?.receipt_contact || props.settings?.contact_number);
const footerNote = computed(() => props.settings?.receipt_footer_note || props.settings?.receipt_footer || 'Thank you for supporting local!');
const nonLoyaltyDiscount = computed(() => Math.max(
    0,
    Number(props.sale.discount_amount ?? 0) - Number(props.sale.loyalty_discount_php ?? 0),
));
const isSeniorPwdDiscount = computed(() => /senior|pwd/i.test(props.sale.discount_reason ?? ''));
const receiptNumber = computed(() => props.sale.daily_order_no
    ? `#${String(props.sale.daily_order_no).padStart(3, '0')}`
    : props.sale.order_number ?? '—');
const orderBadge = computed(() => {
    const type = props.sale.order_type;
    if (!type) return '';
    const label = type.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
    return type === 'dine_in' && props.sale.table_label
        ? `${label} · ${props.sale.table_label}`
        : label;
});
const archetypeLabel = computed(() => ({
    retail: 'Retail',
    cafe: 'Cafe',
    restaurant: 'Eatery',
    specialty_expiry: 'Botika',
    service: 'Salon & service',
    weight_bulk: 'Fresh / bulk',
}[props.storeMode] ?? 'Store'));
const reprintTime = computed(() => props.reprintedAt ?? new Date().toISOString());
const soldAtLabel = computed(() => {
    if (!props.sale.sold_at) return '—';
    return new Intl.DateTimeFormat('en-PH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Asia/Manila',
    }).format(new Date(props.sale.sold_at));
});
const reprintTimeLabel = computed(() => new Intl.DateTimeFormat('en-PH', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Asia/Manila',
}).format(new Date(reprintTime.value)));
const money = (value: string | number | null | undefined) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
}).format(Number(value) || 0);
const paymentLabel = (method: string) => ({
    cash: 'Cash',
    gcash: 'GCash',
    maya: 'Maya',
    bank_transfer: 'Bank Transfer',
}[method] ?? method.replaceAll('_', ' '));
</script>

<template>
    <article id="customer-receipt-print" class="customer-receipt-paper" :data-paper-width="paperWidth">
        <div v-if="isReprint" class="receipt-reprint-stamp">
            <strong>*** REPRINT ***</strong>
            <span>Reprinted {{ reprintTimeLabel }}</span>
        </div>
        <p v-if="sale.offline_queued || sale.synced === false" class="receipt-queued">
            {{ sale.offline_queued ? 'OFFLINE QUEUED' : 'LOCAL COPY — NOT SYNCED' }}
        </p>
        <section v-if="sale.status === 'voided'" class="receipt-void">
            <strong>*** VOIDED ***</strong>
            <span>Voided {{ sale.voided_at ? new Intl.DateTimeFormat('en-PH', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Manila' }).format(new Date(sale.voided_at)) : '—' }}</span>
            <span>Reason: {{ sale.void_reason || '—' }}</span>
            <span>Authorized by: {{ sale.voided_by_user?.name || sale.voided_by?.name || '—' }}</span>
        </section>

        <header class="receipt-center">
            <h1>{{ settings?.store_name || 'CA-POS Store' }}</h1>
            <p v-if="storeAddress">{{ storeAddress }}</p>
            <p v-if="storeContact">Contact: {{ storeContact }}</p>
            <p v-if="settings?.receipt_tin">TIN: {{ settings.receipt_tin }}</p>
            <p v-if="settings?.receipt_header_note" class="receipt-header-note">{{ settings.receipt_header_note }}</p>
            <p class="receipt-order-badge">{{ archetypeLabel }}</p>
            <p v-if="orderBadge" class="receipt-order-badge">{{ orderBadge }}</p>
        </header>

        <div class="receipt-rule"></div>
        <dl class="receipt-meta">
            <div><dt>Receipt</dt><dd>{{ sale.order_number || sale.uuid || '—' }}</dd></div>
            <div><dt>Order</dt><dd>Order {{ receiptNumber }}</dd></div>
            <div><dt>Date / time</dt><dd>{{ soldAtLabel }}</dd></div>
            <div><dt>Cashier</dt><dd>{{ sale.cashier?.name || sale.cashier_name || '—' }}</dd></div>
        </dl>

        <div class="receipt-rule"></div>
        <section aria-label="Purchased items">
            <div v-for="(item, index) in items" :key="item.uuid || item.id || index" class="receipt-item">
                <div class="receipt-item-heading">
                    <strong>{{ item.product_name }}<template v-if="item.variant_name"> · {{ item.variant_name }}</template></strong>
                    <strong>{{ money(item.line_total) }}</strong>
                </div>
                <p class="receipt-item-detail">
                    {{ item.quantity }}<template v-if="item.unit_name">&nbsp;{{ item.unit_name }}</template>&nbsp;
                    × {{ money(item.unit_price) }}
                </p>
                <p v-if="item.modifiers_json?.length" class="receipt-item-detail">
                    Add-ons: {{ item.modifiers_json.map((modifier) => modifier.name).join(', ') }}
                </p>
                <p v-if="item.item_note" class="receipt-item-detail">Note: {{ item.item_note }}</p>
                <p v-if="item.batch_number || item.expiry_date" class="receipt-item-detail">
                    Batch {{ item.batch_number || '—' }}<template v-if="item.expiry_date"> · Expires {{ item.expiry_date }}</template>
                </p>
                <p v-if="item.assigned_staff?.name" class="receipt-item-detail">Staff: {{ item.assigned_staff.name }}</p>
            </div>
        </section>

        <div class="receipt-rule"></div>
        <dl class="receipt-totals">
            <div><dt>Subtotal</dt><dd>{{ money(sale.subtotal) }}</dd></div>
            <div v-if="nonLoyaltyDiscount > 0">
                <dt>{{ isSeniorPwdDiscount ? 'Senior/PWD discount (VAT-exempt)' : `Discount${sale.discount_reason ? ` · ${sale.discount_reason}` : ''}` }}</dt>
                <dd>−{{ money(nonLoyaltyDiscount) }}</dd>
            </div>
            <div v-if="Number(sale.loyalty_discount_php ?? 0) > 0">
                <dt>Loyalty discount</dt>
                <dd>−{{ money(sale.loyalty_discount_php) }}</dd>
            </div>
            <div class="receipt-net-total"><dt>Net total</dt><dd>{{ money(sale.grand_total) }}</dd></div>
        </dl>

        <div class="receipt-rule"></div>
        <section aria-label="Payments">
            <p class="receipt-section-title">Payment</p>
            <div v-for="(payment, index) in sale.payments ?? []" :key="index" class="receipt-payment">
                <div><strong>{{ paymentLabel(payment.method) }}</strong><span>{{ money(payment.amount) }}</span></div>
                <p v-if="payment.method === 'cash' && payment.amount_tendered !== null && payment.amount_tendered !== undefined" class="receipt-item-detail">
                    Tendered {{ money(payment.amount_tendered) }} · Change {{ money(payment.change_amount) }}
                </p>
                <p v-if="payment.reference_number" class="receipt-item-detail">Reference: {{ payment.reference_number }}</p>
            </div>
        </section>

        <section v-if="loyalty" class="receipt-loyalty">
            <strong>{{ loyaltyCustomer?.name || loyalty.customer?.name || sale.customer_snapshot?.name || 'Loyalty member' }}</strong>
            <template v-if="loyalty.program_type === 'points'">
                <span>Points balance · {{ loyalty.points_balance ?? 0 }}</span>
                <span v-if="Number(loyalty.points_redeemed ?? 0) > 0">{{ loyalty.points_redeemed }} points redeemed as discount</span>
                <span v-if="Number(loyalty.points_earned ?? 0) > 0">{{ loyalty.points_earned }} points earned</span>
            </template>
            <template v-else>
                <span>Stamp Card · {{ loyalty.stamps_balance ?? 0 }}<template v-if="stampRequirement"> / {{ stampRequirement }}</template> stamps</span>
                <span v-if="Number(loyalty.stamps_redeemed ?? 0) > 0">Reward Redeemed!</span>
                <span v-if="Number(loyalty.stamps_earned ?? 0) > 0">{{ loyalty.stamps_earned }} stamp{{ Number(loyalty.stamps_earned) === 1 ? '' : 's' }} earned</span>
            </template>
        </section>

        <footer class="receipt-center receipt-footer">
            <p>{{ footerNote }}</p>
            <p class="receipt-disclaimer">ACKNOWLEDGEMENT RECEIPT — NOT AN OFFICIAL BIR SALES INVOICE</p>
        </footer>
    </article>
</template>

<style scoped>
.customer-receipt-paper {
    box-sizing: border-box;
    width: min(100%, 80mm);
    padding: 5mm 4mm;
    background: #fff;
    color: #111;
    font-family: "Courier New", Courier, monospace;
    font-size: 11px;
    line-height: 1.4;
    overflow-wrap: anywhere;
}

.customer-receipt-paper[data-paper-width="58mm"] {
    width: min(100%, 58mm);
}

.customer-receipt-paper[data-paper-width="80mm"] {
    width: min(100%, 80mm);
}

.receipt-center {
    text-align: center;
}

.receipt-center h1 {
    margin: 0 0 2mm;
    font-size: 16px;
    font-weight: 700;
}

.receipt-center p {
    margin: 1mm 0;
}

.receipt-header-note,
.receipt-order-badge {
    font-weight: 700;
}

.receipt-order-badge {
    display: inline-block;
    margin-top: 2mm !important;
    border: 1px solid #111;
    padding: 1mm 2mm;
    text-transform: uppercase;
}

.receipt-rule {
    margin: 3mm 0;
    border-top: 1px dashed #555;
}

.receipt-meta,
.receipt-totals {
    margin: 0;
}

.receipt-meta > div,
.receipt-totals > div,
.receipt-item-heading,
.receipt-payment > div {
    display: flex;
    justify-content: space-between;
    gap: 3mm;
}

.receipt-meta dt,
.receipt-meta dd,
.receipt-totals dt,
.receipt-totals dd {
    margin: 0;
}

.receipt-meta dd,
.receipt-item-heading > :last-child,
.receipt-totals dd,
.receipt-payment > div > :last-child {
    text-align: right;
}

.receipt-item {
    margin: 2mm 0;
}

.receipt-item-heading {
    align-items: flex-start;
}

.receipt-item-detail {
    margin: 0.5mm 0 0;
    color: #333;
}

.receipt-net-total {
    margin-top: 2mm;
    border-top: 1px solid #111;
    padding-top: 2mm;
    font-size: 13px;
    font-weight: 700;
}

.receipt-section-title {
    margin: 0 0 1mm;
    font-weight: 700;
}

.receipt-payment {
    margin: 1.5mm 0;
}

.receipt-loyalty {
    display: grid;
    gap: 1mm;
    margin-top: 3mm;
    border: 1px dashed #555;
    padding: 2mm;
    text-align: center;
}

.receipt-footer {
    margin-top: 4mm;
}

.receipt-footer p {
    margin: 1mm 0;
}

.receipt-disclaimer {
    font-size: 9px;
    font-weight: 700;
}

.receipt-reprint-stamp {
    display: grid;
    gap: 1mm;
    margin-bottom: 3mm;
    border: 2px solid #111;
    padding: 2mm;
    text-align: center;
    font-size: 13px;
}

.receipt-queued {
    margin: 0 0 2mm;
    border: 1px dashed #111;
    padding: 1mm;
    text-align: center;
    font-size: 9px;
    font-weight: 700;
}

.receipt-void {
    display: grid;
    gap: 1mm;
    margin-bottom: 3mm;
    border: 2px solid #111;
    padding: 2mm;
    text-align: center;
    font-weight: 700;
}

@media print {
    @page {
        size: auto;
        margin: 0;
    }

    :global(body.receipt-printing) {
        margin: 0 !important;
        background: #fff !important;
    }

    :global(body.receipt-printing *) {
        visibility: hidden !important;
    }

    :global(body.receipt-printing .customer-receipt-paper),
    :global(body.receipt-printing .customer-receipt-paper *) {
        visibility: visible !important;
    }

    .customer-receipt-paper {
        position: fixed !important;
        top: 0 !important;
        left: 0 !important;
        width: 58mm !important;
        max-width: none !important;
        margin: 0 !important;
        border: 0 !important;
        padding: 3mm !important;
        box-shadow: none !important;
        font-size: 10px !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
    }

    .customer-receipt-paper[data-paper-width="80mm"] {
        width: 80mm !important;
    }
}
</style>
