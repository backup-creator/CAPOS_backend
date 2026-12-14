<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import CustomerReceipt from '@/components/CustomerReceipt.vue';
import PosProductCard from '@/components/PosProductCard.vue';
import PosProductCustomization from '@/components/PosProductCustomization.vue';
import { loadOfflinePosState, saveOfflinePosState } from '@/lib/offline-pos';
import { Head, Link } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

type Modifier = { id: number; name: string; additional_price: string | number };
type Variant = { id: number; name: string; cost_price: string | number; selling_price: string | number; is_active?: boolean };
type Category = { id: number; name: string; color?: string | null; is_active?: boolean; deleted_at?: string | null };
type Product = {
    id: number; category_id: number | null; name: string; sku: string | null; barcode: string | null;
    cost_price: string | number; selling_price: string | number; stock_qty: string | number;
    unit_name: string; track_inventory: boolean; is_active?: boolean; deleted_at?: string | null;
    batch_number?: string | null; expiry_date?: string | null;
    image_path?: string | null; wholesale_price?: string | number | null; notes?: string | null;
    tax_category?: 'standard' | 'exempt' | 'zero_rated' | null;
    has_variants?: boolean; allows_decimal_quantity?: boolean;
    variants: Variant[]; modifiers: Modifier[];
};
type Staff = { id: number; name: string };
type StoreOption = { store_uuid: string; name: string };
type LoyaltyProgram = {
    is_enabled: boolean; program_name: string; program_type?: 'stamps' | 'points'; stamps_required: number;
    reward_type: 'fixed_discount' | 'free_item'; reward_value: string | number;
    spend_per_point?: string | number; point_value_php?: string | number;
    qualifying_category_ids: number[] | null;
};
type Customer = {
    id: number | null; name: string; phone: string; stamps_balance: number;
    lifetime_stamps: number; points_balance?: number; lifetime_points?: number;
    total_visits: number; privacy_consent_at: string | null;
};
type CustomerSnapshot = { name: string; phone: string; privacy_consent: boolean; privacy_consent_at: string };
type LoyaltyResult = {
    customer_id: number; phone: string; stamps_balance: number; lifetime_stamps: number;
    program_type?: 'stamps' | 'points'; points_balance?: number; lifetime_points?: number;
    total_visits: number; stamps_earned: number; stamps_redeemed: number; stamps_required?: number | null;
    points_earned?: number; points_redeemed?: number;
};
type PinUser = { id: number; name: string; role: string };
type PinCandidate = { user: PinUser; offline_verifier: { salt: string; hash: string } };
type OrderType = 'dine_in' | 'take_out' | 'delivery';
type PosViewMode = 'scan-first' | 'compact-tiles';
type CartLine = {
    key: string; product_id: number; product_name: string; product_variant_id: number | null; variant_name: string | null;
    modifiers_json: Array<{ id: number; name: string; additional_price: number }>;
    quantity: number; unit_cost: number; unit_price: number; unit_name?: string;
    batch_number?: string | null; expiry_date?: string | null;
    assigned_staff_id: number | null; service_status: 'pending' | 'ready' | 'claimed'; item_note: string;
};
type PaymentConfig = {
    cash?: boolean | { enabled?: boolean };
    gcash?: boolean | { enabled?: boolean };
    maya?: boolean | { enabled?: boolean };
    bank_transfer?: boolean | { enabled?: boolean };
};
type Settings = {
    store_name?: string; store_address?: string | null; contact_number?: string | null; store_mode?: string;
    enabled_modules?: string[]; payment_config?: PaymentConfig; receipt_header_note?: string | null;
    receipt_address?: string | null; receipt_contact?: string | null; receipt_tin?: string | null;
    receipt_footer_note?: string | null; receipt_footer?: string | null; receipt_paper_width?: string | null;
    allow_negative_stock?: boolean; require_pin_for_line_void?: boolean;
    vat_registered?: boolean; vat_rate?: string | number;
} | null;
type ShiftSummary = {
    status: 'open' | 'closed'; opened_at: string; closed_at: string | null;
    opening_cash: number | string; actual_cash: number | string | null; expected_cash: number | string;
    total_cash_sales: number | string; total_ewallet_sales: number | string;
    total_cash_in: number | string; total_cash_out: number | string;
};
type ReadingTotals = {
    opening_float?: number; opening_float_total?: number; gross_sales?: number; discounts?: number;
    discounts_total?: number; loyalty_discounts?: number; loyalty_discounts_total?: number; net_sales?: number;
    cash_sales?: number; cash_total?: number; gcash_sales?: number; gcash_total?: number;
    maya_sales?: number; maya_total?: number; other_digital_sales?: number; expected_cash?: number;
    expected_cash_total?: number; actual_cash?: number | null; actual_cash_total?: number;
    variance?: number | null; cash_variance_total?: number; transactions_count?: number;
    transaction_count?: number; voided_count?: number; open_shifts_count?: number; daily_order_count?: number;
    voided_sales_total?: number; cart_void_count?: number; cart_void_total?: number;
    taxable_sales_total?: number; vat_amount_total?: number; vat_exempt_sales_total?: number;
    zero_rated_sales_total?: number; senior_pwd_discount_total?: number;
    first_receipt_no?: string | null; last_receipt_no?: string | null;
};
type BusinessDay = {
    id: number; business_date: string; z_reading_number: number | null; status: 'open' | 'closed';
    opened_at?: string; closed_at?: string | null; opening_float_total: number | string;
    gross_sales?: number | string; discounts_total?: number | string; loyalty_discounts_total?: number | string;
    net_sales?: number | string; cash_total?: number | string; gcash_total?: number | string; maya_total?: number | string;
    expected_cash_total?: number | string; actual_cash_total?: number | string; cash_variance_total?: number | string;
    transactions_count?: number; voided_count?: number; first_receipt_no?: string | null; last_receipt_no?: string | null;
    voided_sales_total?: number | string; cart_void_count?: number; cart_void_total?: number | string;
    taxable_sales_total?: number | string; vat_amount_total?: number | string; vat_exempt_sales_total?: number | string;
    zero_rated_sales_total?: number | string; senior_pwd_discount_total?: number | string;
    cumulative_grand_total?: number | string; live_totals?: ReadingTotals;
};
type XReading = { reading: string; shift: { uuid: string; opened_at: string }; totals: ReadingTotals; generated_at?: string };
type LocalShift = {
    uuid: string; store_uuid?: string; cashier_id?: number; business_day_id?: number | null; opened_at: string; closed_at: string | null; opening_cash: number | string; actual_cash: number | string | null;
    expected_cash: number | string; total_cash_sales: number | string; total_ewallet_sales: number | string;
    total_cash_in: number | string; total_cash_out: number | string; status: 'open' | 'closed'; notes: string | null; synced: boolean;
};
type SaleItemPayload = Omit<CartLine, 'key' | 'service_status' | 'item_note'> & {
    uuid: string; line_total: number; service_status: CartLine['service_status'] | null; item_note: string | null;
};
type LocalSale = {
    uuid: string; store_uuid?: string; shift_uuid: string; order_number: string; subtotal: number; discount_amount: number;
    server_sale_id?: number;
    cashier_name?: string;
    daily_order_no?: number | null; business_day_id?: number | null;
    discount_reason: string | null; grand_total: number; total_cost: number; sold_at: string; status: 'completed' | 'voided';
    voided_at?: string | null; void_reason?: string | null; voided_by_user?: { id: number; name: string } | null;
    inventory_restored?: boolean | null;
    offline_queued?: boolean;
    order_type?: OrderType | null; table_label?: string | null;
    customer_id?: number | null; customer_snapshot?: CustomerSnapshot | null;
    loyalty_redeem?: boolean; loyalty_discount_php?: number; loyalty_reward_item_uuid?: string | null;
    loyalty_points_redeemed?: number;
    loyalty_result?: LoyaltyResult | null;
    sale_items: SaleItemPayload[];
    payments: Array<{
        uuid: string; method: string; amount: number; amount_tendered: number | null;
        change_amount: number; reference_number: string | null; paid_at: string;
    }>;
    synced: boolean;
};
type HeldOrder = {
    uuid: string; saved_at: string; cart: CartLine[]; discount_amount: number; discount_reason: string;
    payment_method: string; cash_tendered: number; reference_number: string;
    order_type?: OrderType; table_label?: string;
    customer_phone?: string | null; loyalty_redeem?: boolean; reward_item_key?: string | null;
};
type CartVoidRecord = {
    uuid: string; store_uuid?: string; shift_uuid: string | null; product_id: number; product_name: string;
    qty_removed: number; unit_price: number; amount_voided: number;
    action_type: 'decrease_qty' | 'remove_item' | 'clear_cart'; reason: string | null;
    authorized_by_user_id: number | null; occurred_at: string; offline_authorized?: boolean; synced: boolean;
};
type PendingCartVoidAction = {
    lines: Array<{ line: CartLine; quantity: number }>;
    action: CartVoidRecord['action_type'];
};
type OfflineState = {
    catalog: Product[]; categories: Category[]; settings: Settings; cart: CartLine[]; sales: LocalSale[];
    cartVoids: CartVoidRecord[];
    heldOrders: HeldOrder[]; shifts: LocalShift[]; staff: Staff[]; lastSyncedAt: string | null;
    activeOrderType?: OrderType; activeTableLabel?: string;
    customers: Customer[]; loyaltyProgram: LoyaltyProgram | null; activeCustomerPhone: string | null;
    loyaltyRedeem: boolean; rewardItemKey: string | null;
    businessDay: BusinessDay | null; latestZReading: BusinessDay | null;
};

const props = defineProps<{
    userId: number;
    userRole: string;
    stores: StoreOption[];
    selectedStoreUuid: string;
    defaultStoreUuid: string;
    products: Product[];
    categories: Category[];
    settings: Settings;
    loyaltyProgram: LoyaltyProgram | null;
    customers: Customer[];
    staff: Staff[];
    activeShift: (Omit<LocalShift, 'synced'> & { uuid: string }) | null;
}>();

const storeScopedApiPath = (path: string) => `${path}?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`;

function defaultPosViewMode(storeMode?: string | null): PosViewMode {
    return ['cafe', 'restaurant', 'service'].includes(storeMode ?? '')
        ? 'compact-tiles'
        : 'scan-first';
}

const emptyState = (): OfflineState => ({
    catalog: [], categories: [], settings: null, cart: [], sales: [], cartVoids: [], heldOrders: [], shifts: [], staff: [],
    lastSyncedAt: null, activeOrderType: 'take_out', activeTableLabel: '',
    customers: props.customers ?? [], loyaltyProgram: props.loyaltyProgram ?? null,
    activeCustomerPhone: null, loyaltyRedeem: false, rewardItemKey: null,
    businessDay: null, latestZReading: null,
});
const state = ref<OfflineState>(emptyState());
const storageReady = ref(false);
const switchingStore = ref(false);
const storageError = ref('');
const businessDateToday = ref('');
const reopenReason = ref('');
const search = ref('');
const selectedCategory = ref<number | null>(null);
const selectedVariants = ref<Record<number, number>>({});
const selectedModifiers = ref<Record<number, number[]>>({});
const openingCash = ref(0);
const closingCash = ref(0);
const discountInput = ref(0);
const discountReason = ref('');
const paymentMethod = ref('cash');
const cashTendered = ref(0);
const referenceNumber = ref('');
const online = ref(typeof navigator === 'undefined' || navigator.onLine);
const syncing = ref(false);
const foregroundSyncThrottleMs = 30_000;
let lastSyncStartedAt = 0;
const syncProblem = ref(false);
const focusView = ref(['tenant_user', 'cashier'].includes(props.userRole));
const posLocked = ref(true);
const pinPurpose = ref<'unlock' | 'start' | 'end' | 'start_day' | 'end_day'>('start');
const pinEntry = ref('');
const pinError = ref('');
const pinBusy = ref(false);
const pinCandidates = ref<PinCandidate[]>([]);
const pinVerifiedUser = ref<PinUser | null>(null);
const verifiedPinValue = ref('');
const activeOperator = ref<PinUser | null>(null);
const endShiftModalOpen = ref(false);
const endShiftAndRunZReading = ref(false);
const isFullscreen = ref(false);
const focusPreferenceError = ref('');
const fullscreenError = ref('');
const syncMessage = ref('');
const syncWarningDismissed = ref(false);
const offlineNoticeDismissed = ref(false);
const successMessage = ref('');
const checkoutError = ref('');
const loyaltySearch = ref('');
const showNewCustomerForm = ref(false);
const newCustomerName = ref('');
const newCustomerPhone = ref('');
const newCustomerConsent = ref(false);
const customerFormError = ref('');
const receiptSale = ref<LocalSale | null>(null);
const receiptActionError = ref('');
const showHeldOrders = ref(false);
const recentSalesOpen = ref(false);
const voidingSale = ref<LocalSale | null>(null);
const saleVoidPin = ref('');
const saleVoidReason = ref('');
const restoreInventoryOnVoid = ref(true);
const saleVoidError = ref('');
const saleVoidBusy = ref(false);
const cartVoidAction = ref<PendingCartVoidAction | null>(null);
const cartVoidPin = ref('');
const cartVoidReason = ref('');
const cartVoidError = ref('');
const cartVoidBusy = ref(false);
const quickRestockProduct = ref<Product | null>(null);
const quickRestockRequestedQuantity = ref(1);
const quickRestockStaffId = ref<number | null>(null);
const quickRestockPin = ref('');
const quickRestockQuantity = ref(1);
const quickRestockBatch = ref('');
const quickRestockExpiry = ref('');
const quickRestockError = ref('');
const quickRestockBusy = ref(false);
const itemLookupOpen = ref(false);
const lookupSearch = ref('');
const lookupCategory = ref<number | null>(null);
const mobileCartOpen = ref(false);
const mobileCheckoutOpen = ref(false);
const posActionsMenu = ref<HTMLDetailsElement | null>(null);
const checkoutBusy = ref(false);
const receiptIsReprint = ref(false);
const customizingProduct = ref<Product | null>(null);
const customizationError = ref('');
const customizationQuantity = ref(1);
const customizationVariantId = ref<number | null>(null);
const customizationModifierIds = ref<number[]>([]);
const customizationStaffId = ref<number | null>(null);
const xReading = ref<XReading | null>(null);
const xReadingModalOpen = ref(false);
const zReadingPreview = ref<{ business_day: BusinessDay; can_close: boolean; open_shifts_count: number; message: string } | null>(null);
const zReadingReport = ref<BusinessDay | null>(null);
const zReadingModalOpen = ref(false);
const zReadingReportOpen = ref(false);
const businessDayError = ref('');
const viewMode = ref<PosViewMode>(defaultPosViewMode(props.settings?.store_mode));
const showPhotos = ref(false);
const viewModePersistenceError = ref('');
const selectedStore = computed(() => props.stores.find((store) => store.store_uuid === props.selectedStoreUuid));
const manilaTime = ref(new Intl.DateTimeFormat('en-PH', {
    timeZone: 'Asia/Manila', hour: 'numeric', minute: '2-digit', hour12: true,
}).format(new Date()));
const searchInput = ref<HTMLInputElement | null>(null);
const lookupSearchInput = ref<HTMLInputElement | null>(null);
const cartElement = ref<HTMLElement | null>(null);
let writeQueue: Promise<void> = Promise.resolve();
let successTimer: ReturnType<typeof setTimeout> | undefined;
let syncSuccessTimer: ReturnType<typeof setTimeout> | undefined;
let clockInterval: ReturnType<typeof setInterval> | undefined;
const focusPreferenceKey = `capos:pos-focus:${props.userId}`;
const posLockPreferenceKey = `capos:pos-locked:${props.userId}`;
const pinVerifierCacheKey = `capos:pos-pin-verifiers:${props.userId}`;
const viewModePreferenceKey = () => `capos:pos-view-mode:${props.userId}:${state.value.settings?.store_mode ?? 'retail'}`;
const photoPreferenceKey = () => `capos:pos-photos:${props.userId}:${state.value.settings?.store_mode ?? 'retail'}`;
const seniorPwdDiscountReason = 'Senior/PWD (20%)';

const money = (value: number | string) => new Intl.NumberFormat('en-PH', {
    style: 'currency', currency: 'PHP', maximumFractionDigits: 2,
}).format(Number(value) || 0);
const newUuid = () => {
    const cryptoApi = globalThis.crypto;
    if (typeof cryptoApi.randomUUID === 'function') return cryptoApi.randomUUID();
    const bytes = new Uint8Array(16);
    cryptoApi.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
};
const pendingSalesCount = computed(() => state.value.sales.filter((sale) => !sale.synced).length);
const pendingCartVoidsCount = computed(() => state.value.cartVoids.filter((entry) => !entry.synced).length);
const pendingSyncCount = computed(() => pendingSalesCount.value + pendingCartVoidsCount.value);
const heldOrdersCount = computed(() => state.value.heldOrders.length);
const enabledModules = computed(() => state.value.settings?.enabled_modules ?? [state.value.settings?.store_mode ?? 'retail']);
const hasModule = (module: string) => enabledModules.value.includes(module);
const isCashier = computed(() => ['tenant_user', 'cashier'].includes(props.userRole));
const canExitFocusView = computed(() => ['tenant_admin', 'manager'].includes(props.userRole));
const cashierName = computed(() => state.value.staff.find((member) => member.id === props.userId)?.name
    ?? (props.userRole === 'tenant_admin' ? 'Tenant admin' : 'Cashier'));
const activeCashierName = computed(() => activeOperator.value?.name ?? cashierName.value);
const archetypeName = computed(() => ({
    retail: 'Retail',
    cafe: 'Cafe',
    restaurant: 'Eatery',
    specialty_expiry: 'Botika',
    service: 'Salon & service',
    weight_bulk: 'Fresh / bulk',
}[state.value.settings?.store_mode ?? 'retail'] ?? 'Store'));
const syncStatusLabel = computed(() => {
    if (!online.value) return `Offline Mode · ${pendingSyncCount.value} pending`;
    if (syncing.value) return `Syncing… · ${pendingSyncCount.value} pending`;
    if (syncProblem.value) return `Sync needs attention · ${pendingSyncCount.value} records safe here`;
    if (pendingSyncCount.value) return `${pendingSyncCount.value} records saved locally`;
    return 'Online · Synced';
});
const syncStatusDotClass = computed(() => !online.value
    ? 'bg-amber-500'
    : syncProblem.value
        ? 'bg-rose-500'
        : syncing.value || pendingSyncCount.value
            ? 'animate-pulse bg-blue-500'
            : 'bg-emerald-500');
const hasCafe = computed(() => hasModule('cafe'));
const hasLoyalty = computed(() => hasModule('loyalty') && state.value.loyaltyProgram?.is_enabled === true);
const hasRestaurant = computed(() => hasModule('restaurant'));
const hasService = computed(() => hasModule('service'));
const hasRetail = computed(() => hasModule('retail'));
const hasSpecialtyExpiry = computed(() => hasModule('specialty_expiry'));
const hasWeightBulk = computed(() => hasModule('weight_bulk'));
const seniorPwdDiscountActive = computed(() => discountReason.value === seniorPwdDiscountReason);
const quantityStep = computed(() => hasWeightBulk.value ? 0.25 : 1);
const currentShift = computed(() => state.value.shifts.find((shift) => shift.status === 'open') ?? null);
const isManager = computed(() => ['tenant_admin', 'manager'].includes(props.userRole));
const currentBusinessDay = computed(() => state.value.businessDay?.status === 'open' ? state.value.businessDay : null);
const canReopenBusinessDay = computed(() => !currentBusinessDay.value
    && Boolean(businessDateToday.value)
    && state.value.latestZReading?.business_date === businessDateToday.value);
const businessDaySales = computed(() => Number(currentBusinessDay.value?.live_totals?.net_sales
    ?? currentBusinessDay.value?.net_sales ?? 0));
const businessDayTransactions = computed(() => Number(currentBusinessDay.value?.live_totals?.transactions_count
    ?? currentBusinessDay.value?.transactions_count ?? 0));
const storeInitials = computed(() => (state.value.settings?.store_name || 'CA-POS')
    .split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase());
const subtotal = computed(() => state.value.cart.reduce((sum, item) => sum + item.unit_price * item.quantity, 0));
const discountAmount = computed(() => Math.min(Math.max(0, Number(discountInput.value) || 0), subtotal.value));
const seniorPwdDiscountEstimate = computed(() => {
    if (!state.value.settings?.vat_registered) return Number((subtotal.value * 0.2).toFixed(2));
    const vatRate = Number(state.value.settings.vat_rate ?? 12) / 100;
    const estimated = state.value.cart.reduce((sum, line) => {
        const product = state.value.catalog.find((item) => item.id === line.product_id);
        const amount = line.unit_price * line.quantity;
        const netAmount = product?.tax_category === 'standard' ? amount / (1 + vatRate) : amount;
        return sum + amount - (netAmount * 0.8);
    }, 0);

    return Number(estimated.toFixed(2));
});
const selectedCustomer = computed(() => state.value.customers.find((customer) => customer.phone === state.value.activeCustomerPhone) ?? null);
const activeLoyaltyProgram = computed(() => state.value.loyaltyProgram);
const pointsMode = computed(() => activeLoyaltyProgram.value?.program_type === 'points');
const customerSearchResults = computed(() => {
    const term = loyaltySearch.value.trim().toLocaleLowerCase();
    if (!term) return [];
    return state.value.customers.filter((customer) => customer.name.toLocaleLowerCase().includes(term) || customer.phone.includes(term)).slice(0, 6);
});
const qualifiesForLoyalty = (productId: number) => {
    const product = state.value.catalog.find((item) => item.id === productId);
    const categories = activeLoyaltyProgram.value?.qualifying_category_ids;
    return Boolean(product && (categories === null || (categories ?? []).includes(product.category_id ?? -1)));
};
const loyaltyStampsEstimate = computed(() => state.value.cart.reduce((sum, line) => (
    qualifiesForLoyalty(line.product_id) ? sum + Math.floor(line.quantity) : sum
), 0));
const loyaltyPointsRedeemable = computed(() => {
    if (!pointsMode.value || !selectedCustomer.value) return 0;
    const pointValue = Number(activeLoyaltyProgram.value?.point_value_php ?? 1);
    if (pointValue <= 0) return 0;

    return Math.min(
        Number(selectedCustomer.value.points_balance ?? 0),
        Math.floor((Math.max(0, subtotal.value - discountAmount.value) + 0.000001) / pointValue),
    );
});
const loyaltyPointsDiscountAvailable = computed(() => Number((
    loyaltyPointsRedeemable.value * Number(activeLoyaltyProgram.value?.point_value_php ?? 1)
).toFixed(2)));
const freeItemOptions = computed(() => state.value.cart.filter((line) => (
    qualifiesForLoyalty(line.product_id)
    && line.quantity >= 1
    && line.unit_price <= Number(activeLoyaltyProgram.value?.reward_value ?? 0)
)));
const selectedFreeItem = computed(() => freeItemOptions.value.find((line) => line.key === state.value.rewardItemKey) ?? null);
const customizationUnitPrice = computed(() => {
    const product = customizingProduct.value;
    if (!product) return 0;
    const variant = product.variants.find((item) => item.id === customizationVariantId.value);
    const basePrice = Number(variant?.selling_price ?? product.selling_price);
    const addOnPrice = product.modifiers
        .filter((modifier) => customizationModifierIds.value.includes(modifier.id))
        .reduce((sum, modifier) => sum + Number(modifier.additional_price), 0);
    return basePrice + addOnPrice;
});
const customizationAllowsDecimal = computed(() => {
    const unit = String(customizingProduct.value?.unit_name ?? '').toLowerCase();
    return hasWeightBulk.value
        || ['kg', 'g', 'gram', 'grams', 'l', 'ml', 'liter', 'litre', 'm', 'meter', 'metre'].includes(unit);
});
const loyaltyDiscountAmount = computed(() => {
    if (!hasLoyalty.value || !state.value.loyaltyRedeem || !selectedCustomer.value) return 0;
    if (pointsMode.value) {
        return loyaltyPointsDiscountAvailable.value;
    }
    if (activeLoyaltyProgram.value?.reward_type === 'free_item') return selectedFreeItem.value?.unit_price ?? 0;
    return Math.min(Number(activeLoyaltyProgram.value?.reward_value ?? 0), Math.max(0, subtotal.value - discountAmount.value));
});
const totalDiscountAmount = computed(() => discountAmount.value + loyaltyDiscountAmount.value);
const grandTotal = computed(() => Math.max(0, subtotal.value - totalDiscountAmount.value));
const loyaltyPointsEstimate = computed(() => {
    const spendPerPoint = Number(activeLoyaltyProgram.value?.spend_per_point ?? 100);
    if (spendPerPoint <= 0 || subtotal.value <= 0) return 0;

    const qualifyingSubtotal = state.value.cart.reduce((sum, line) => (
        qualifiesForLoyalty(line.product_id) ? sum + line.unit_price * line.quantity : sum
    ), 0);
    const discountShare = totalDiscountAmount.value * (qualifyingSubtotal / subtotal.value);
    return Math.floor((Math.max(0, qualifyingSubtotal - discountShare) + 0.000001) / spendPerPoint);
});
const loyaltyPointsToRedeem = computed(() => pointsMode.value && state.value.loyaltyRedeem ? loyaltyPointsRedeemable.value : 0);
const estimatedCustomerBalance = computed(() => {
    if (!selectedCustomer.value || !activeLoyaltyProgram.value) return 0;
    if (pointsMode.value) {
        return Math.max(0, Number(selectedCustomer.value.points_balance ?? 0)
            - loyaltyPointsToRedeem.value + loyaltyPointsEstimate.value);
    }
    return Math.max(0, selectedCustomer.value.stamps_balance
        - (state.value.loyaltyRedeem ? activeLoyaltyProgram.value.stamps_required : 0)
        + loyaltyStampsEstimate.value);
});
const stampProgress = computed(() => {
    const required = Number(activeLoyaltyProgram.value?.stamps_required ?? 0);
    return required > 0 ? Math.min(100, (Number(selectedCustomer.value?.stamps_balance ?? 0) / required) * 100) : 0;
});
const receiptCustomer = computed(() => {
    const phone = receiptSale.value?.loyalty_result?.phone ?? receiptSale.value?.customer_snapshot?.phone;
    return phone ? state.value.customers.find((customer) => customer.phone === phone) ?? null : null;
});
const changeDue = computed(() => Math.max(0, Number(cashTendered.value || 0) - grandTotal.value));
const cashShort = computed(() => Math.max(0, grandTotal.value - Number(cashTendered.value || 0)));
const configuredPayments = computed(() => {
    const config = state.value.settings?.payment_config ?? { cash: true };
    const enabled = (['cash', 'gcash', 'maya', 'bank_transfer'] as const).filter((method) => {
        const setting = config[method];
        return setting === true || (typeof setting === 'object' && setting?.enabled === true);
    });
    return enabled.length ? enabled : [];
});
const categoryColorFallback = '#64748b';
function categoryTextColor(color?: string | null): string {
    if (!color || !/^#[0-9a-f]{6}$/i.test(color)) return 'var(--pos-text)';
    const channel = (offset: number) => {
        const value = Number.parseInt(color.slice(offset, offset + 2), 16) / 255;
        return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
    };
    const luminance = 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
    return luminance > 0.179 ? '#0f172a' : '#ffffff';
}
function categoryFilterStyle(category: { id: number | null; color?: string | null }) {
    if (category.id === null) return undefined;
    const color = category.color || categoryColorFallback;
    return { backgroundColor: color, borderColor: color, color: categoryTextColor(color) };
}
const categoriesForFilter = computed(() => [{ id: null, name: 'All items' }, ...state.value.categories.map((category) => ({
    id: category.id, name: category.name, color: category.color,
}))]);
const isScanFirst = computed(() => focusView.value && viewMode.value === 'scan-first');
const isCompactTiles = computed(() => focusView.value && viewMode.value === 'compact-tiles');
const filterCatalogProducts = (searchTerm: string, categoryId: number | null) => {
    const term = searchTerm.trim().toLocaleLowerCase();
    return state.value.catalog.filter((product) => {
        const matchesCategory = categoryId === null || product.category_id === categoryId;
        const matchesSearch = !term || [product.name, product.sku, product.barcode]
            .some((value) => value?.toLocaleLowerCase().includes(term));
        return product.is_active !== false && !product.deleted_at && matchesCategory && matchesSearch;
    });
};
const filteredProducts = computed(() => filterCatalogProducts(search.value, selectedCategory.value));
const lookupFilteredProducts = computed(() => filterCatalogProducts(lookupSearch.value, lookupCategory.value));
const localShiftExpected = computed(() => {
    if (!currentShift.value) return 0;
    const shift = currentShift.value;
    const unsyncedCashSales = state.value.sales
        .filter((sale) => !sale.synced && sale.status === 'completed' && sale.shift_uuid === shift.uuid)
        .flatMap((sale) => sale.payments)
        .filter((payment) => payment.method === 'cash')
        .reduce((sum, payment) => sum + payment.amount, 0);
    return Number(shift.opening_cash) + Number(shift.total_cash_sales) + Number(shift.total_cash_in) - Number(shift.total_cash_out) + unsyncedCashSales;
});
const canCheckout = computed(() => storageReady.value && !!currentShift.value && state.value.cart.length > 0
    && configuredPayments.value.includes(paymentMethod.value as 'cash' | 'gcash' | 'maya' | 'bank_transfer')
    && (paymentMethod.value !== 'cash' || cashShort.value === 0)
    && (!state.value.loyaltyRedeem || (
        Boolean(selectedCustomer.value)
        && (pointsMode.value
            ? loyaltyPointsRedeemable.value > 0
            : Number(selectedCustomer.value?.stamps_balance ?? 0) >= Number(activeLoyaltyProgram.value?.stamps_required ?? 0))
        && loyaltyDiscountAmount.value > 0
    )));

function persist(nextState: OfflineState = state.value): Promise<void> {
    if (!storageReady.value) return Promise.reject(new Error('Local POS storage is not ready.'));
    const snapshot = cloneData(nextState);
    const write = writeQueue.catch(() => undefined)
        .then(() => saveOfflinePosState(props.userId, props.selectedStoreUuid, snapshot))
        .then(() => { storageError.value = ''; });
    writeQueue = write;
    return write;
}

async function switchStore(storeUuid: string) {
    if (storeUuid === props.selectedStoreUuid || !props.stores.some((store) => store.store_uuid === storeUuid)) return;
    if (!online.value || switchingStore.value) return;

    switchingStore.value = true;
    try {
        await persist();
        const url = new URL(window.location.href);
        url.searchParams.set('store_uuid', storeUuid);
        window.location.assign(url.toString());
    } catch {
        storageError.value = "This branch's POS data could not be saved. Stay on this branch and retry before switching.";
        switchingStore.value = false;
    }
}

function cloneData<T>(value: T): T {
    return JSON.parse(JSON.stringify(value)) as T;
}

function withoutLocalSyncFlag<T extends { synced: boolean }>(record: T): Omit<T, 'synced'> {
    const { synced, ...payload } = record;
    void synced;
    return payload;
}

function updateDraft() {
    if (!storageReady.value) return;
    void persist().catch(() => {
        storageError.value = 'This device could not save your latest changes. Check that browser storage is enabled.';
    });
}

function selectedVariant(product: Product): Variant | null {
    if (!hasCafe.value) return null;
    if (!product.variants?.length) return null;
    const selectedId = selectedVariants.value[product.id] ?? product.variants[0].id;
    return product.variants.find((variant) => variant.id === selectedId) ?? product.variants[0];
}

function productPrice(product: Product): number {
    return Number(selectedVariant(product)?.selling_price ?? product.selling_price);
}

function productCost(product: Product): number {
    return Number(selectedVariant(product)?.cost_price ?? product.cost_price);
}

function productNeedsCustomization(product: Product): boolean {
    const unit = product.unit_name.toLowerCase();
    return Boolean(
        (hasCafe.value && (product.variants?.length || product.modifiers?.length))
        || hasService.value
        || hasWeightBulk.value
        || ['kg', 'g', 'gram', 'grams', 'l', 'ml', 'liter', 'litre', 'm', 'meter', 'metre'].includes(unit),
    );
}

function openItemLookup(searchTerm = '') {
    lookupSearch.value = searchTerm;
    lookupCategory.value = null;
    itemLookupOpen.value = true;
    void nextTick(() => lookupSearchInput.value?.focus());
}

function closeItemLookup() {
    itemLookupOpen.value = false;
    void nextTick(() => searchInput.value?.focus());
}

function addLookupProduct(product: Product) {
    const needsCustomization = productNeedsCustomization(product);
    selectProduct(product);
    if (!needsCustomization) {
        void nextTick(() => lookupSearchInput.value?.focus());
    }
}

function handleLookupEnter() {
    const query = lookupSearch.value.trim().toLocaleLowerCase();
    if (!query) return;
    const product = lookupFilteredProducts.value.find((item) =>
        item.barcode?.trim().toLocaleLowerCase() === query
        || item.sku?.trim().toLocaleLowerCase() === query,
    ) ?? lookupFilteredProducts.value.find((item) => item.name.trim().toLocaleLowerCase() === query)
        ?? lookupFilteredProducts.value[0];
    if (product) addLookupProduct(product);
}

function handleSearchEnter() {
    const query = search.value.trim().toLocaleLowerCase();
    if (!query) return;

    const activeProducts = state.value.catalog.filter((product) => product.is_active !== false && !product.deleted_at);
    const exactScanMatch = activeProducts.find((product) =>
        product.barcode?.trim().toLocaleLowerCase() === query
        || product.sku?.trim().toLocaleLowerCase() === query,
    );
    if (exactScanMatch) {
        selectProduct(exactScanMatch);
        search.value = '';
        return;
    }

    const exactNameMatch = filteredProducts.value.find((product) => product.name.trim().toLocaleLowerCase() === query);
    const uniqueMatch = exactNameMatch ?? (filteredProducts.value.length === 1 ? filteredProducts.value[0] : null);
    if (uniqueMatch) {
        selectProduct(uniqueMatch);
        search.value = '';
        return;
    }

    if (isScanFirst.value) {
        openItemLookup(search.value);
        return;
    }
    if (filteredProducts.value[0]) selectProduct(filteredProducts.value[0]);
}

function beginProductCustomization(product: Product) {
    customizingProduct.value = product;
    customizationError.value = '';
    customizationQuantity.value = 1;
    customizationVariantId.value = hasCafe.value
        ? selectedVariants.value[product.id] ?? product.variants[0]?.id ?? null
        : null;
    customizationModifierIds.value = hasCafe.value ? [...(selectedModifiers.value[product.id] ?? [])] : [];
    customizationStaffId.value = null;
}

function closeProductCustomization() {
    customizingProduct.value = null;
    customizationError.value = '';
    if (itemLookupOpen.value) void nextTick(() => lookupSearchInput.value?.focus());
}

function selectProduct(product: Product) {
    if (!state.value.settings?.allow_negative_stock
        && product.track_inventory
        && availableStock(product.id) < 1) {
        openQuickRestock(product);
        return;
    }

    if (productNeedsCustomization(product)) {
        beginProductCustomization(product);
        return;
    }

    addProduct(product);
}

function confirmProductCustomization() {
    const product = customizingProduct.value;
    if (!product) return;
    if (!Number.isFinite(customizationQuantity.value) || customizationQuantity.value <= 0) {
        customizationError.value = 'Enter a quantity greater than zero.';
        return;
    }
    if (customizationVariantId.value !== null) {
        selectedVariants.value = { ...selectedVariants.value, [product.id]: customizationVariantId.value };
    }
    selectedModifiers.value = { ...selectedModifiers.value, [product.id]: [...customizationModifierIds.value] };
    const stockAvailable = availableStock(product.id);
    if (!state.value.settings?.allow_negative_stock && product.track_inventory && stockAvailable < customizationQuantity.value) {
        openQuickRestock(product, customizationQuantity.value, customizationStaffId.value);
        return;
    }

    addProduct(product, customizationQuantity.value, customizationStaffId.value);
    customizingProduct.value = null;
    if (itemLookupOpen.value) void nextTick(() => lookupSearchInput.value?.focus());
}

function selectedModifierList(product: Product): Modifier[] {
    const selectedIds = selectedModifiers.value[product.id] ?? [];
    return (product.modifiers ?? []).filter((modifier) => selectedIds.includes(modifier.id));
}

function availableStock(productId: number): number {
    const product = state.value.catalog.find((item) => item.id === productId);
    if (!product || !product.track_inventory) return Number.POSITIVE_INFINITY;
    const reserved = state.value.cart.filter((item) => item.product_id === productId)
        .reduce((sum, item) => sum + item.quantity, 0);
    const available = Number(product.stock_qty) - reserved;
    return state.value.settings?.allow_negative_stock ? available : Math.max(0, available);
}

function openQuickRestock(product: Product, requestedQuantity = 1, assignedStaffId: number | null = null) {
    quickRestockProduct.value = product;
    quickRestockRequestedQuantity.value = requestedQuantity;
    quickRestockStaffId.value = assignedStaffId;
    quickRestockPin.value = '';
    quickRestockQuantity.value = Math.max(1, requestedQuantity);
    quickRestockBatch.value = '';
    quickRestockExpiry.value = '';
    quickRestockError.value = '';
}

async function submitQuickRestock() {
    const product = quickRestockProduct.value;
    if (!product || quickRestockBusy.value) return;
    if (!online.value) {
        quickRestockError.value = 'Manager stock-in requires a connection to record the inventory movement.';
        return;
    }
    if (!/^\d{4,6}$/.test(quickRestockPin.value)) {
        quickRestockError.value = 'Enter a 4–6 digit Manager or Owner PIN.';
        return;
    }
    if (!Number.isFinite(quickRestockQuantity.value) || quickRestockQuantity.value <= 0) {
        quickRestockError.value = 'Enter a stock-in quantity greater than zero.';
        return;
    }

    quickRestockBusy.value = true;
    try {
        const result = await apiRequest<{ product: Product }>('/pos/terminal/inventory/quick-stock-in', {
            method: 'POST',
            body: JSON.stringify({
                product_id: product.id,
                store_uuid: props.selectedStoreUuid,
                quantity: quickRestockQuantity.value,
                manager_pin: quickRestockPin.value,
                batch_number: quickRestockBatch.value.trim() || null,
                expiry_date: quickRestockExpiry.value || null,
            }),
        });
        state.value.catalog = state.value.catalog.map((item) => item.id === result.product.id
            ? { ...item, stock_qty: result.product.stock_qty }
            : item);
        const quantity = quickRestockRequestedQuantity.value;
        const assignedStaffId = quickRestockStaffId.value;
        quickRestockProduct.value = null;
        await persist();
        addProduct({ ...product, stock_qty: result.product.stock_qty }, quantity, assignedStaffId);
        showSuccess(`${product.name} stock was received and recorded.`);
    } catch (error) {
        quickRestockError.value = error instanceof Error ? error.message : 'The stock-in could not be recorded.';
    } finally {
        quickRestockBusy.value = false;
    }
}

function addProduct(product: Product, quantity = 1, assignedStaffId: number | null = null) {
    const available = availableStock(product.id);
    if (!state.value.settings?.allow_negative_stock && product.track_inventory && available < quantity) {
        openQuickRestock(product);
        return;
    }

    const variant = selectedVariant(product);
    const modifiers = selectedModifierList(product).map((modifier) => ({
        id: modifier.id, name: modifier.name, additional_price: Number(modifier.additional_price),
    }));
    const modifierTotal = modifiers.reduce((sum, modifier) => sum + modifier.additional_price, 0);
    const unitPrice = productPrice(product) + modifierTotal;
    const key = `${product.id}:${variant?.id ?? 'base'}:${modifiers.map((item) => item.id).sort((a, b) => a - b).join(',')}:${hasService.value ? assignedStaffId ?? 'unassigned' : ''}`;
    const existing = state.value.cart.find((item) => item.key === key);
    if (existing) {
        existing.quantity += quantity;
    } else {
        state.value.cart.push({
            key,
            product_id: product.id,
            product_name: product.name,
            product_variant_id: variant?.id ?? null,
            variant_name: variant?.name ?? null,
            modifiers_json: modifiers,
            quantity,
            unit_cost: productCost(product),
            unit_price: unitPrice,
            unit_name: product.unit_name,
            batch_number: product.batch_number ?? null,
            expiry_date: product.expiry_date ?? null,
            assigned_staff_id: assignedStaffId,
            service_status: 'pending',
            item_note: '',
        });
    }
    checkoutError.value = '';
    mobileCartOpen.value = false;
    if (!itemLookupOpen.value) void nextTick(() => searchInput.value?.focus());
    updateDraft();
}

function setQuantity(line: CartLine, quantity: number) {
    if (quantity < line.quantity) {
        requestCartVoid(line, Math.max(0, quantity), quantity <= 0 ? 'remove_item' : 'decrease_qty');
        return;
    }

    applyQuantity(line, quantity);
}

function applyQuantity(line: CartLine, quantity: number) {
    if (!Number.isFinite(quantity) || quantity <= 0) {
        state.value.cart = state.value.cart.filter((item) => item.key !== line.key);
        updateDraft();
        return;
    }
    const product = state.value.catalog.find((item) => item.id === line.product_id);
    if (product?.track_inventory && !state.value.settings?.allow_negative_stock) {
        const otherQuantity = state.value.cart.filter((item) => item.product_id === line.product_id && item.key !== line.key)
            .reduce((sum, item) => sum + item.quantity, 0);
        const maximum = Math.max(0, Number(product.stock_qty) - otherQuantity);
        if (quantity > maximum) {
            line.quantity = maximum;
            checkoutError.value = `Only ${maximum} ${product.unit_name} left in stock.`;
            updateDraft();
            return;
        }
    }
    line.quantity = quantity;
    checkoutError.value = '';
    updateDraft();
}

function changeQuantity(line: CartLine, delta: number) {
    setQuantity(line, line.quantity + delta);
}

function cartVoidRequiresPrompt(): boolean {
    return Boolean(
        state.value.settings?.require_pin_for_line_void
        || ['tenant_admin', 'manager'].includes(props.userRole)
        || ['tenant_admin', 'manager'].includes(activeOperator.value?.role ?? ''),
    );
}

function requestCartVoid(line: CartLine, quantity: number, action: CartVoidRecord['action_type']) {
    if (!cartVoidRequiresPrompt()) {
        void confirmCartVoidAction([{ line, quantity }], action, '', null, false).catch((error: unknown) => {
            checkoutError.value = error instanceof Error ? error.message : 'The cart change could not be saved.';
        });
        return;
    }

    cartVoidAction.value = { lines: [{ line, quantity }], action };
    cartVoidPin.value = '';
    cartVoidReason.value = '';
    cartVoidError.value = '';
}

function clearCartWithAudit() {
    if (!state.value.cart.length) return;
    const lines = state.value.cart.map((line) => ({ line, quantity: 0 }));
    if (!cartVoidRequiresPrompt()) {
        void confirmCartVoidAction(lines, 'clear_cart', '', null, false).catch((error: unknown) => {
            checkoutError.value = error instanceof Error ? error.message : 'The cart could not be cleared.';
        });
        return;
    }

    cartVoidAction.value = { lines, action: 'clear_cart' };
    cartVoidPin.value = '';
    cartVoidReason.value = '';
    cartVoidError.value = '';
}

async function submitCartVoid() {
    const pending = cartVoidAction.value;
    if (!pending || cartVoidBusy.value) return;

    const requiresPin = cartVoidRequiresPrompt()
        && !['tenant_admin', 'manager'].includes(props.userRole);
    if (requiresPin && !/^\d{4,6}$/.test(cartVoidPin.value)) {
        cartVoidError.value = 'Enter a 4–6 digit Manager or Owner PIN.';
        return;
    }
    if (!cartVoidReason.value.trim()) {
        cartVoidError.value = 'Enter a reason for this cart change.';
        return;
    }

    cartVoidBusy.value = true;
    try {
        let authorizedById = ['tenant_admin', 'manager'].includes(props.userRole) ? props.userId : null;
        let offlineAuthorized = authorizedById !== null;
        if (requiresPin && online.value) {
            const result = await apiRequest<{ matches: PinCandidate[] }>('/pos/terminal/pin/verify', {
                method: 'POST',
                body: JSON.stringify({ pin: cartVoidPin.value }),
            });
            const manager = (result.matches ?? []).find((candidate) => (
                ['tenant_admin', 'manager'].includes(candidate.user.role)
            ));
            if (!manager) {
                cartVoidError.value = 'That PIN is not an active Manager or Owner PIN.';
                return;
            }
            authorizedById = manager.user.id;
            cachePinCandidates([manager]);
            offlineAuthorized = true;
        } else if (requiresPin) {
            const matches = await offlinePinMatches(cartVoidPin.value);
            const manager = matches.find((candidate) => ['tenant_admin', 'manager'].includes(candidate.user.role));
            if (!manager) {
                cartVoidError.value = 'This Manager PIN has not been verified on this device.';
                return;
            }
            authorizedById = manager.user.id;
            offlineAuthorized = true;
        }

        await confirmCartVoidAction(
            pending.lines,
            pending.action,
            cartVoidReason.value.trim(),
            authorizedById,
            offlineAuthorized,
            requiresPin ? cartVoidPin.value : '',
        );
        cartVoidAction.value = null;
    } catch (error) {
        cartVoidError.value = error instanceof Error ? error.message : 'The cart change could not be authorized.';
    } finally {
        cartVoidBusy.value = false;
    }
}

async function confirmCartVoidAction(
    lines: Array<{ line: CartLine; quantity: number }>,
    action: CartVoidRecord['action_type'],
    reason: string,
    authorizedByUserId: number | null,
    offlineAuthorized: boolean,
    managerPin = '',
) {
    const records = lines.map(({ line, quantity }): CartVoidRecord => ({
        uuid: newUuid(),
        store_uuid: props.selectedStoreUuid,
        shift_uuid: currentShift.value?.uuid ?? null,
        product_id: line.product_id,
        product_name: line.product_name,
        qty_removed: Number((line.quantity - Math.max(0, quantity)).toFixed(2)),
        unit_price: line.unit_price,
        amount_voided: Number((line.unit_price * (line.quantity - Math.max(0, quantity))).toFixed(2)),
        action_type: action,
        reason: reason || null,
        authorized_by_user_id: authorizedByUserId,
        occurred_at: new Date().toISOString(),
        offline_authorized: offlineAuthorized,
        synced: false,
    })).filter((record) => record.qty_removed > 0);

    if (!records.length) {
        return;
    }

    if (online.value) {
        for (const record of records) {
            try {
                await apiRequest<{ cart_void: unknown }>('/pos/terminal/cart-void', {
                    method: 'POST',
                    body: JSON.stringify({
                        ...record,
                        manager_pin: managerPin || undefined,
                    }),
                });
                record.synced = true;
            } catch (error) {
                const status = (error as Error & { status?: number }).status;
                if ((managerPin || offlineAuthorized) && status && status < 500) {
                    throw new Error('The server rejected this cart change. Check the PIN and reason, then retry.');
                }
                if ((managerPin || offlineAuthorized) && !offlineAuthorized) {
                    throw new Error('The Manager PIN could not be verified. Connect and try again.');
                }
                break;
            }
        }
    }

    state.value.cartVoids.unshift(...records);
    if (action === 'clear_cart') {
        resetCart();
    } else {
        const [{ line, quantity }] = lines;
        applyQuantity(line, quantity);
    }
    await persist();
    if (online.value && records.some((record) => !record.synced)) {
        void syncNow();
    }
}

function resetCart() {
    state.value.cart = [];
    discountInput.value = 0;
    discountReason.value = '';
    state.value.activeCustomerPhone = null;
    state.value.loyaltyRedeem = false;
    state.value.rewardItemKey = null;
    cashTendered.value = 0;
    referenceNumber.value = '';
    state.value.activeOrderType = 'take_out';
    state.value.activeTableLabel = '';
    checkoutError.value = '';
    updateDraft();
}

function readCachedPinCandidates(): PinCandidate[] {
    try {
        const saved: unknown = JSON.parse(localStorage.getItem(pinVerifierCacheKey) ?? '[]');
        if (!Array.isArray(saved)) return [];

        return saved.filter((candidate): candidate is PinCandidate => Boolean(
            candidate
            && typeof candidate.user?.id === 'number'
            && typeof candidate.user?.name === 'string'
            && typeof candidate.user?.role === 'string'
            && typeof candidate.offline_verifier?.salt === 'string'
            && typeof candidate.offline_verifier?.hash === 'string',
        ));
    } catch {
        pinError.value = 'Saved offline PINs could not be read. Connect to verify your PIN again.';
        return [];
    }
}

function cachePinCandidates(matches: PinCandidate[]) {
    try {
        const saved = new Map(readCachedPinCandidates().map((candidate) => [candidate.user.id, candidate]));
        matches.forEach((candidate) => saved.set(candidate.user.id, candidate));
        localStorage.setItem(pinVerifierCacheKey, JSON.stringify([...saved.values()]));
    } catch {
        pinError.value = 'PIN verified, but offline unlock could not be saved in this browser.';
    }
}

async function offlinePinMatches(pin: string): Promise<PinCandidate[]> {
    if (!globalThis.crypto?.subtle) {
        throw new Error('Offline PIN verification is unavailable in this browser.');
    }
    const saved = readCachedPinCandidates();
    const results = await Promise.all(saved.map(async (candidate) => {
        const bytes = new TextEncoder().encode(`${candidate.offline_verifier.salt}:${pin}`);
        const digest = await crypto.subtle.digest('SHA-256', bytes);
        const hash = [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
        return hash === candidate.offline_verifier.hash ? candidate : null;
    }));

    return results.filter((candidate): candidate is PinCandidate => candidate !== null);
}

function resetPinEntry(purpose: 'unlock' | 'start' | 'end' | 'start_day' | 'end_day') {
    pinPurpose.value = purpose;
    pinEntry.value = '';
    pinError.value = '';
    pinCandidates.value = [];
    pinVerifiedUser.value = null;
    verifiedPinValue.value = '';
}

function setPosLock(locked: boolean) {
    posLocked.value = locked;
    try {
        if (locked) localStorage.setItem(posLockPreferenceKey, 'true');
        else localStorage.removeItem(posLockPreferenceKey);
    } catch {
        storageError.value = 'POS lock status could not be saved in this browser. Keep this terminal open and contact a manager.';
    }
}

function receiptDisplayNumber(sale: LocalSale): string {
    return sale.daily_order_no
        ? `#${String(sale.daily_order_no).padStart(3, '0')}`
        : sale.order_number;
}

function printCustomerReceipt() {
    const cleanup = () => document.body.classList.remove('receipt-printing');
    document.body.classList.add('receipt-printing');
    window.addEventListener('afterprint', cleanup, { once: true });
    window.print();
    window.setTimeout(cleanup, 120000);
}

async function shareReceiptSummary() {
    const sale = receiptSale.value;
    if (!sale) return;
    const lines = [
        state.value.settings?.store_name ?? 'CA-POS',
        `Receipt ${sale.order_number}`,
        sale.daily_order_no ? `Order #${String(sale.daily_order_no).padStart(3, '0')}` : '',
        ...sale.sale_items.map((item) => `${item.quantity} ${item.unit_name ?? ''} ${item.product_name} — ${money(item.line_total)}`),
        `Net total: ${money(sale.grand_total)}`,
        `Payment: ${sale.payments.map((payment) => payment.method.toUpperCase()).join(', ')}`,
        sale.offline_queued || !sale.synced ? 'Local copy; awaiting sync.' : '',
    ].filter(Boolean);
    const summary = lines.join('\n');

    try {
        if (typeof navigator.share === 'function') {
            await navigator.share({ title: 'CA-POS receipt', text: summary });
        } else if (navigator.clipboard?.writeText) {
            await navigator.clipboard.writeText(summary);
        } else {
            throw new Error('Sharing is not available in this browser.');
        }
        receiptActionError.value = '';
        showSuccess('Receipt summary shared or copied.');
    } catch (error) {
        if (error instanceof DOMException && error.name === 'AbortError') return;
        receiptActionError.value = error instanceof Error ? error.message : 'Receipt summary could not be copied.';
    }
}

function printReading() {
    window.print();
}

async function refreshBusinessDay() {
    if (!online.value) return;
    try {
        const result = await apiRequest<{
            business_day: BusinessDay | null;
            latest_z_reading: BusinessDay | null;
            business_date_today: string;
        }>(
            storeScopedApiPath('/pos/terminal/business-day/current'),
        );
        state.value.businessDay = result.business_day;
        state.value.latestZReading = result.latest_z_reading;
        businessDateToday.value = result.business_date_today;
        businessDayError.value = '';
        if (!result.business_day) {
            setPosLock(true);
            resetPinEntry('start_day');
        } else if (pinPurpose.value === 'start_day') {
            resetPinEntry(currentShift.value ? 'unlock' : 'start');
        }
        await persist();
    } catch {
        businessDayError.value = 'Business-day status could not be refreshed. Keep sales on this device and try again when connected.';
    }
}

async function startBusinessDay() {
    const operator = pinVerifiedUser.value;
    const pin = verifiedPinValue.value;
    if (!isManager.value || !operator || !['tenant_admin', 'manager'].includes(operator.role) || !pin) {
        pinError.value = 'A Tenant Admin or Manager PIN is required to start the business day.';
        return;
    }
    if (!online.value) {
        pinError.value = 'Connect to the store server to start the business day.';
        return;
    }

    pinBusy.value = true;
    try {
        const result = await apiRequest<{ business_day: BusinessDay }>(storeScopedApiPath('/pos/terminal/business-day/start'), {
            method: 'POST',
            body: JSON.stringify({ pin, store_uuid: props.selectedStoreUuid }),
        });
        state.value.businessDay = { ...result.business_day, live_totals: { daily_order_count: 0 } };
        await persist();
        setPosLock(true);
        activeOperator.value = null;
        resetPinEntry('start');
        verifiedPinValue.value = '';
        showSuccess('Start of Day complete. Sales are at ₱0.00 and the next receipt is #001.');
    } catch (error) {
        pinError.value = (error as Error & { status?: number }).status === 422
            ? 'The business day could not be started. Confirm your Admin PIN and check whether a day is already open.'
            : 'Could not start the business day. Check the connection and try again.';
    } finally {
        pinBusy.value = false;
    }
}

async function reopenBusinessDay() {
    const operator = pinVerifiedUser.value;
    const pin = verifiedPinValue.value;
    const reason = reopenReason.value.trim();
    if (!isManager.value || !operator || !['tenant_admin', 'manager'].includes(operator.role) || !pin) {
        pinError.value = 'A Tenant Admin or Manager PIN is required to reopen the business day.';
        return;
    }
    if (reason.length < 5) {
        pinError.value = 'Enter a reason of at least five characters before reopening the business day.';
        return;
    }
    if (!online.value) {
        pinError.value = 'Connect to the store server to reopen the business day.';
        return;
    }

    pinBusy.value = true;
    try {
        const result = await apiRequest<{
            business_day: BusinessDay;
            latest_z_reading: BusinessDay | null;
            business_date_today: string;
        }>(storeScopedApiPath('/pos/terminal/business-day/reopen'), {
            method: 'POST',
            body: JSON.stringify({ pin, reason, store_uuid: props.selectedStoreUuid }),
        });
        state.value.businessDay = result.business_day;
        state.value.latestZReading = result.latest_z_reading;
        businessDateToday.value = result.business_date_today;
        reopenReason.value = '';
        await persist();
        setPosLock(true);
        activeOperator.value = null;
        resetPinEntry('start');
        verifiedPinValue.value = '';
        showSuccess('Business day reopened. Previous Z-Reading and receipt numbers are preserved.');
    } catch (error) {
        pinError.value = (error as Error & { status?: number }).status === 422
            ? 'Could not reopen the business day. Confirm the PIN, add a reason, and ensure all shifts are closed.'
            : 'Could not reopen the business day. Check the connection and try again.';
    } finally {
        pinBusy.value = false;
    }
}

async function openZReadingPreview() {
    if (!isManager.value || !online.value) {
        businessDayError.value = 'Only a connected Tenant Admin or Manager can prepare the Z-Reading.';
        return;
    }
    try {
        zReadingPreview.value = await apiRequest<NonNullable<typeof zReadingPreview.value>>(
            storeScopedApiPath('/pos/terminal/business-day/z-reading-preview'),
        );
        resetPinEntry('end_day');
        zReadingModalOpen.value = true;
    } catch {
        businessDayError.value = 'The Z-Reading preview could not be loaded. Check the connection and try again.';
    }
}

async function finalizeBusinessDay() {
    const operator = pinVerifiedUser.value;
    const pin = verifiedPinValue.value;
    if (!operator || !['tenant_admin', 'manager'].includes(operator.role) || !pin) {
        pinError.value = 'A Tenant Admin or Manager PIN is required to close the business day.';
        return;
    }
    if (!zReadingPreview.value?.can_close) {
        pinError.value = 'Close all cashier shifts before finalizing the Z-Reading.';
        return;
    }
    pinBusy.value = true;
    try {
        const result = await apiRequest<{
            business_day: BusinessDay;
            latest_z_reading: BusinessDay | null;
            business_date_today: string;
        }>(storeScopedApiPath('/pos/terminal/business-day/end'), {
            method: 'POST',
            body: JSON.stringify({ pin, store_uuid: props.selectedStoreUuid }),
        });
        state.value.businessDay = result.business_day;
        state.value.latestZReading = result.latest_z_reading;
        businessDateToday.value = result.business_date_today;
        zReadingReport.value = result.business_day;
        zReadingModalOpen.value = false;
        zReadingReportOpen.value = true;
        resetPinEntry('start_day');
        setPosLock(true);
        activeOperator.value = null;
        await persist();
    } catch (error) {
        pinError.value = (error as Error & { status?: number }).status === 422
            ? 'The day could not be closed. Recheck the Admin PIN and confirm every cashier shift is closed.'
            : 'Could not finalize the Z-Reading. Check the connection and try again.';
    } finally {
        pinBusy.value = false;
    }
}

function localShiftReading(shift: LocalShift): XReading {
    const sales = state.value.sales.filter((sale) => sale.shift_uuid === shift.uuid && sale.status === 'completed');
    const payments = sales.flatMap((sale) => sale.payments);
    const cash = payments.filter((payment) => payment.method === 'cash').reduce((sum, payment) => sum + payment.amount, 0);
    const gcash = payments.filter((payment) => payment.method === 'gcash').reduce((sum, payment) => sum + payment.amount, 0);
    const maya = payments.filter((payment) => payment.method === 'maya').reduce((sum, payment) => sum + payment.amount, 0);
    const expected = Number(shift.opening_cash) + cash + Number(shift.total_cash_in) - Number(shift.total_cash_out);
    return {
        reading: 'X-Reading',
        shift: { uuid: shift.uuid, opened_at: shift.opened_at },
        totals: {
            opening_float: Number(shift.opening_cash),
            cash_sales: cash,
            gcash_sales: gcash,
            maya_sales: maya,
            discounts: sales.reduce((sum, sale) => sum + Math.max(0, sale.discount_amount - (sale.loyalty_discount_php ?? 0)), 0),
            loyalty_discounts: sales.reduce((sum, sale) => sum + (sale.loyalty_discount_php ?? 0), 0),
            net_sales: sales.reduce((sum, sale) => sum + sale.grand_total, 0),
            transactions_count: sales.length,
            expected_cash: expected,
            actual_cash: shift.actual_cash === null ? null : Number(shift.actual_cash),
            variance: shift.actual_cash === null ? null : Number(shift.actual_cash) - expected,
        },
        generated_at: new Date().toISOString(),
    };
}

async function showXReading() {
    const shift = currentShift.value;
    if (!shift) return;
    if (online.value) {
        try {
            xReading.value = await apiRequest<XReading>(storeScopedApiPath('/pos/terminal/shifts/current/x-reading'));
        } catch {
            businessDayError.value = 'The X-Reading could not be loaded. Try again or check the connection.';
            return;
        }
    } else {
        xReading.value = localShiftReading(shift);
    }
    xReadingModalOpen.value = true;
}

function appendPinDigit(digit: string) {
    if (!/^\d$/.test(digit) || pinEntry.value.length >= 6) return;
    pinEntry.value += digit;
    pinError.value = '';
}

function clearPinEntry() {
    pinEntry.value = '';
    pinError.value = '';
}

function backspacePinEntry() {
    pinEntry.value = pinEntry.value.slice(0, -1);
    pinError.value = '';
}

async function submitPin() {
    if (pinBusy.value) return;
    if (!/^\d{4,6}$/.test(pinEntry.value)) {
        pinError.value = 'Enter your 4–6 digit POS PIN.';
        return;
    }

    pinBusy.value = true;
    const pin = pinEntry.value;
    try {
        let matches: PinCandidate[];
        if (online.value) {
            try {
                const result = await apiRequest<{ matches: PinCandidate[] }>('/pos/terminal/pin/verify', {
                    method: 'POST',
                    body: JSON.stringify({ pin }),
                });
                matches = result.matches ?? [];
                if (pinPurpose.value === 'start_day' || pinPurpose.value === 'end_day') {
                    matches = matches.filter((candidate) => ['tenant_admin', 'manager'].includes(candidate.user.role));
                }
                if (matches.length) cachePinCandidates(matches);
            } catch (error) {
                const status = (error as Error & { status?: number }).status;
                if (status === 422) {
                    pinError.value = 'That PIN was not recognized. Check it and try again.';
                    return;
                }
                if (status && status < 500) {
                    pinError.value = 'PIN verification is temporarily unavailable. Try again or contact a manager.';
                    return;
                }
                matches = await offlinePinMatches(pin);
                if (pinPurpose.value === 'start_day' || pinPurpose.value === 'end_day') {
                    matches = matches.filter((candidate) => ['tenant_admin', 'manager'].includes(candidate.user.role));
                }
                if (!matches.length) {
                    pinError.value = 'Could not verify this PIN. Connect once to save an offline PIN on this device.';
                    return;
                }
                pinError.value = 'Connection unavailable. Using a PIN verified earlier on this device.';
            }
        } else {
            matches = await offlinePinMatches(pin);
        }

        if (!matches.length) {
            pinError.value = online.value
                ? 'That PIN is not set for an active team member.'
                : 'This PIN has not been verified on this device yet. Connect once, then try again.';
            return;
        }

        pinCandidates.value = matches;
        verifiedPinValue.value = pin;
        if (matches.length === 1) selectPinCandidate(matches[0]);
        else pinError.value = 'Select your name to continue.';
    } catch (error) {
        pinError.value = error instanceof Error ? error.message : 'PIN verification could not be completed.';
    } finally {
        pinBusy.value = false;
    }
}

function selectPinCandidate(candidate: PinCandidate) {
    pinVerifiedUser.value = candidate.user;
    activeOperator.value = candidate.user;
    pinCandidates.value = [];
    pinEntry.value = '';
    pinError.value = '';

    if (pinPurpose.value === 'unlock') {
        setPosLock(false);
        verifiedPinValue.value = '';
        void nextTick(() => searchInput.value?.focus());
    }
}

function lockPos() {
    if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
    resetPinEntry(!currentBusinessDay.value ? 'start_day' : currentShift.value ? 'unlock' : 'start');
    setPosLock(true);
}

async function beginShiftEnd() {
    const shift = currentShift.value;
    if (!shift) return;
    if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
    endShiftAndRunZReading.value = false;
    resetPinEntry('end');
    closingCash.value = localShiftExpected.value;
    if (online.value) {
        try {
            xReading.value = await apiRequest<XReading>(storeScopedApiPath('/pos/terminal/shifts/current/x-reading'));
        } catch {
            businessDayError.value = 'The X-Reading could not be loaded. Check the connection and try again.';
            return;
        }
    } else {
        xReading.value = localShiftReading(shift);
    }
    endShiftModalOpen.value = true;
}

function cancelShiftEnd() {
    endShiftModalOpen.value = false;
    endShiftAndRunZReading.value = false;
    resetPinEntry(currentShift.value ? 'unlock' : 'start');
}

async function openShift() {
    const operator = pinVerifiedUser.value;
    const pin = verifiedPinValue.value;
    if (!storageReady.value || !operator || !pin || !currentBusinessDay.value) {
        pinError.value = currentBusinessDay.value
            ? 'Verify a POS PIN before opening a shift.'
            : 'Start of Day is required before opening a cashier shift.';
        return;
    }

    const uuid = newUuid();
    const openingAmount = Math.max(0, Number(openingCash.value) || 0);
    let shift: LocalShift = {
        uuid,
        store_uuid: props.selectedStoreUuid,
        cashier_id: operator.id,
        business_day_id: currentBusinessDay.value.id,
        opened_at: new Date().toISOString(),
        closed_at: null,
        opening_cash: openingAmount,
        actual_cash: null,
        expected_cash: openingAmount,
        total_cash_sales: 0,
        total_ewallet_sales: 0,
        total_cash_in: 0,
        total_cash_out: 0,
        status: 'open',
        notes: null,
        synced: false,
    };

    try {
        if (online.value) {
            const result = await apiRequest<{ shift: Omit<LocalShift, 'synced'> }>('/pos/terminal/shifts/start', {
                method: 'POST',
                body: JSON.stringify({
                    uuid,
                    store_uuid: props.selectedStoreUuid,
                    pin,
                    cashier_id: operator.id,
                    business_day_id: currentBusinessDay.value.id,
                    opening_cash: openingAmount,
                    device_name: navigator.userAgent.slice(0, 255),
                }),
            });
            shift = { ...result.shift, store_uuid: props.selectedStoreUuid, synced: true };
        }
        const nextState = cloneData(state.value);
        const nextShifts = [shift, ...nextState.shifts.filter((item) => item.status !== 'open')];
        const pendingShifts = nextShifts.filter((item) => !item.synced);
        nextState.shifts = [
            ...pendingShifts,
            ...nextShifts.filter((item) => item.synced).slice(0, Math.max(0, 30 - pendingShifts.length)),
        ];
        await persist(nextState);
        state.value = nextState;
        if (state.value.businessDay) {
            state.value.businessDay.opening_float_total =
                Number(state.value.businessDay.opening_float_total ?? 0) + openingAmount;
        }
        activeOperator.value = operator;
        setPosLock(false);
        closingCash.value = openingAmount;
        openingCash.value = 0;
        verifiedPinValue.value = '';
        pinVerifiedUser.value = null;
        pinPurpose.value = 'unlock';
        pinError.value = '';
        checkoutError.value = '';
    } catch (error) {
        pinError.value = error instanceof Error && (error as Error & { status?: number }).status === 422
            ? 'A shift could not be opened. Check your PIN and make sure you do not already have an open shift.'
            : 'The shift could not be opened. Check your connection and try again.';
    }
}

async function closeShift() {
    const activeShift = currentShift.value;
    const operator = pinVerifiedUser.value;
    const pin = verifiedPinValue.value;
    if (!activeShift || !operator || !pin) {
        pinError.value = 'Verify a POS PIN before ending this shift.';
        return;
    }
    const actualCash = Number(closingCash.value);
    if (!Number.isFinite(actualCash) || actualCash < 0) {
        pinError.value = 'Enter a valid cash count of zero or more.';
        return;
    }

    const runZReadingAfterClose = endShiftAndRunZReading.value
        && isManager.value
        && currentBusinessDay.value?.status === 'open';
    const shiftUuid = activeShift.uuid;
    let closedShift: Partial<LocalShift> = {
        closed_at: new Date().toISOString(),
        actual_cash: actualCash,
        expected_cash: localShiftExpected.value,
        status: 'closed',
        synced: false,
    };
    try {
        if (online.value) {
            await syncNow();
            if (state.value.sales.some((sale) => sale.shift_uuid === shiftUuid && !sale.synced)) {
                pinError.value = 'Some sales are still waiting to sync. Keep the shift open and try again.';
                return;
            }
            const result = await apiRequest<{ shift: Partial<LocalShift> }>(`/pos/terminal/shifts/${shiftUuid}/end`, {
                method: 'POST',
                body: JSON.stringify({ pin, user_id: operator.id, actual_cash: actualCash }),
            });
            closedShift = { ...result.shift, synced: true };
        }

        const nextState = cloneData(state.value);
        const shift = nextState.shifts.find((item) => item.uuid === shiftUuid);
        if (!shift) return;
        Object.assign(shift, closedShift);
        await persist(nextState);
        state.value = nextState;
        endShiftModalOpen.value = false;
        endShiftAndRunZReading.value = false;
        if (xReading.value && !runZReadingAfterClose) {
            xReading.value.totals.actual_cash = actualCash;
            xReading.value.totals.variance = actualCash - Number(xReading.value.totals.expected_cash ?? localShiftExpected.value);
            xReadingModalOpen.value = true;
        }
        setPosLock(true);
        activeOperator.value = null;
        pinPurpose.value = 'start';
        pinVerifiedUser.value = null;
        verifiedPinValue.value = '';
        pinEntry.value = '';
        pinCandidates.value = [];
        pinError.value = '';
        showSuccess(`Shift closed. Expected ${money(shift.expected_cash)} · counted ${money(actualCash)}.`);
        if (runZReadingAfterClose) await openZReadingPreview();
    } catch (error) {
        const status = (error as Error & { status?: number }).status;
        pinError.value = status === 422
            ? 'The PIN or cash count was not accepted. Check the details and try again.'
            : 'The shift could not be closed. Check your connection and try again.';
    }
}

async function parkOrder() {
    if (!state.value.cart.length) return;
    const nextState = cloneData(state.value);
    nextState.heldOrders.unshift({
        uuid: newUuid(),
        saved_at: new Date().toISOString(),
        cart: cloneData(nextState.cart),
        discount_amount: discountInput.value,
        discount_reason: discountReason.value,
        payment_method: paymentMethod.value,
        cash_tendered: cashTendered.value,
        reference_number: referenceNumber.value,
        order_type: state.value.activeOrderType ?? 'take_out',
        table_label: state.value.activeTableLabel ?? '',
        customer_phone: state.value.activeCustomerPhone,
        loyalty_redeem: state.value.loyaltyRedeem,
        reward_item_key: state.value.rewardItemKey,
    });
    nextState.cart = [];
    try {
        await persist(nextState);
        state.value = nextState;
    } catch {
        storageError.value = 'This order could not be parked. Check browser storage and try again.';
        return;
    }
    resetCart();
    showHeldOrders.value = true;
}

async function resumeHeldOrder(order: HeldOrder) {
    const nextState = cloneData(state.value);
    nextState.cart = cloneData(order.cart);
    nextState.heldOrders = nextState.heldOrders.filter((item) => item.uuid !== order.uuid);
    try {
        await persist(nextState);
        state.value = nextState;
    } catch {
        storageError.value = 'This parked order could not be opened. Check browser storage and try again.';
        return;
    }
    discountInput.value = order.discount_amount;
    discountReason.value = order.discount_reason;
    paymentMethod.value = order.payment_method;
    cashTendered.value = order.cash_tendered;
    referenceNumber.value = order.reference_number;
    state.value.activeOrderType = order.order_type ?? 'take_out';
    state.value.activeTableLabel = order.table_label ?? '';
    state.value.activeCustomerPhone = order.customer_phone ?? null;
    state.value.loyaltyRedeem = order.loyalty_redeem ?? false;
    state.value.rewardItemKey = order.reward_item_key ?? null;
    showHeldOrders.value = false;
    checkoutError.value = '';
    void nextTick(() => cartElement.value?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
}

async function discardHeldOrder(order: HeldOrder) {
    if (!window.confirm('Remove this parked order from this device?')) return;
    const nextState = cloneData(state.value);
    nextState.heldOrders = nextState.heldOrders.filter((item) => item.uuid !== order.uuid);
    try {
        await persist(nextState);
        state.value = nextState;
    } catch {
        storageError.value = 'This parked order could not be removed from local storage. Try again.';
    }
}

function showSuccess(message: string) {
    successMessage.value = message;
    if (successTimer) clearTimeout(successTimer);
    successTimer = setTimeout(() => { successMessage.value = ''; }, 7000);
}

function refreshManilaTime() {
    manilaTime.value = new Intl.DateTimeFormat('en-PH', {
        timeZone: 'Asia/Manila',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    }).format(new Date());
}

function openRecentSale(sale: LocalSale) {
    receiptSale.value = cloneData(sale);
    receiptIsReprint.value = true;
    recentSalesOpen.value = false;
}

function beginSaleVoid(sale: LocalSale) {
    if (!sale.synced) {
        saleVoidError.value = 'Sync this sale before voiding it.';
        return;
    }
    if (!online.value) {
        saleVoidError.value = 'Post-sale voids require a connection to update the sale and its audit trail.';
        return;
    }

    voidingSale.value = sale;
    saleVoidPin.value = '';
    saleVoidReason.value = '';
    restoreInventoryOnVoid.value = true;
    saleVoidError.value = '';
}

async function submitSaleVoid() {
    const sale = voidingSale.value;
    if (!sale || saleVoidBusy.value) return;
    if (!online.value) {
        saleVoidError.value = 'Reconnect before voiding a completed sale.';
        return;
    }
    if (!/^\d{4,6}$/.test(saleVoidPin.value)) {
        saleVoidError.value = 'Enter a 4–6 digit Manager or Owner PIN.';
        return;
    }
    if (!saleVoidReason.value.trim()) {
        saleVoidError.value = 'Enter a reason for voiding this sale.';
        return;
    }

    saleVoidBusy.value = true;
    try {
        const result = await apiRequest<{
            sale: {
                uuid: string; status: 'voided'; voided_at: string; void_reason: string;
                inventory_restored: boolean; voided_by_user: LocalSale['voided_by_user'];
            };
            shift: {
                uuid: string; status: 'open' | 'closed'; opening_cash: number | string;
                total_cash_sales: number | string; total_ewallet_sales: number | string;
                total_cash_in: number | string; total_cash_out: number | string;
                expected_cash: number | string; actual_cash: number | string | null;
            } | null;
        }>(`/pos/terminal/sales/${sale.uuid}/void`, {
            method: 'POST',
            body: JSON.stringify({
                manager_pin: saleVoidPin.value,
                void_reason: saleVoidReason.value.trim(),
                inventory_restored: restoreInventoryOnVoid.value,
            }),
        });
        state.value.sales = state.value.sales.map((item) => item.uuid === sale.uuid
            ? {
                ...item,
                status: 'voided',
                voided_at: result.sale.voided_at,
                void_reason: result.sale.void_reason,
                inventory_restored: result.sale.inventory_restored,
                voided_by_user: result.sale.voided_by_user,
            }
            : item);
        state.value.shifts = state.value.shifts.map((shift) => result.shift && shift.uuid === result.shift.uuid
            ? {
                ...shift,
                status: result.shift.status,
                opening_cash: Number(result.shift.opening_cash),
                total_cash_sales: Number(result.shift.total_cash_sales),
                total_ewallet_sales: Number(result.shift.total_ewallet_sales),
                total_cash_in: Number(result.shift.total_cash_in),
                total_cash_out: Number(result.shift.total_cash_out),
                expected_cash: Number(result.shift.expected_cash),
                actual_cash: result.shift.actual_cash === null ? null : Number(result.shift.actual_cash),
            }
            : shift);
        await persist();
        voidingSale.value = null;
        recentSalesOpen.value = true;
        await refreshBusinessDay();
        showSuccess(`Sale ${receiptDisplayNumber(sale)} was voided.`);
    } catch (error) {
        const status = (error as Error & { status?: number }).status;
        saleVoidError.value = status === 422
            ? 'The sale could not be voided. Check the PIN, reason, and sale status.'
            : error instanceof Error ? error.message : 'The sale could not be voided.';
    } finally {
        saleVoidBusy.value = false;
    }
}

function openMobileCheckout() {
    if (!state.value.cart.length) return;
    mobileCheckoutOpen.value = true;
}

function closeMobileCheckout() {
    mobileCheckoutOpen.value = false;
    cashTendered.value = 0;
    referenceNumber.value = '';
    checkoutError.value = '';
}

function addCashDenomination(amount: number) {
    cashTendered.value = Math.max(0, Number(cashTendered.value) || 0) + amount;
}

function selectLoyaltyCustomer(customer: Customer | null) {
    state.value.activeCustomerPhone = customer?.phone ?? null;
    state.value.loyaltyRedeem = false;
    state.value.rewardItemKey = null;
    loyaltySearch.value = '';
    showNewCustomerForm.value = false;
    customerFormError.value = '';
    updateDraft();
}

function toggleLoyaltyRedemption() {
    if (state.value.loyaltyRedeem) {
        state.value.loyaltyRedeem = false;
        state.value.rewardItemKey = null;
    } else {
        state.value.loyaltyRedeem = true;
        state.value.rewardItemKey = freeItemOptions.value[0]?.key ?? null;
    }
    updateDraft();
}

function upsertCustomer(customer: Customer) {
    const customers = new Map(state.value.customers.map((member) => [member.phone, member]));
    customers.set(customer.phone, customer);
    state.value.customers = [...customers.values()].sort((first, second) => first.name.localeCompare(second.name));
}

async function saveNewLoyaltyCustomer() {
    const name = newCustomerName.value.trim();
    const phone = newCustomerPhone.value.trim();
    if (!name || !/^09[0-9]{9}$/.test(phone) || !newCustomerConsent.value) {
        customerFormError.value = 'Enter a name, a valid 11-digit mobile number, and confirm consent.';
        return;
    }

    const payload = { name, phone, privacy_consent: true };
    if (online.value) {
        try {
            const result = await apiRequest<{ customer: Customer }>('/pos/terminal/customers', {
                method: 'POST',
                body: JSON.stringify(payload),
            });
            upsertCustomer(result.customer);
            selectLoyaltyCustomer(result.customer);
            newCustomerName.value = '';
            newCustomerPhone.value = '';
            newCustomerConsent.value = false;
            await persist();
            return;
        } catch (error) {
            const status = (error as Error & { status?: number }).status;
            if (status) {
                customerFormError.value = status === 422
                    ? 'Check the name, mobile number, and consent, then try again.'
                    : status === 403
                        ? 'Loyalty is not available for this store right now.'
                        : status === 419
                            ? 'Your session expired. Reload the POS and sign in again before retrying.'
                        : 'This member could not be saved. Try again or ask a manager.';
                return;
            }
        }
    }

    const customer: Customer = {
        id: null,
        name,
        phone,
        stamps_balance: 0,
        lifetime_stamps: 0,
        points_balance: 0,
        lifetime_points: 0,
        total_visits: 0,
        privacy_consent_at: new Date().toISOString(),
    };
    upsertCustomer(customer);
    selectLoyaltyCustomer(customer);
    newCustomerName.value = '';
    newCustomerPhone.value = '';
    newCustomerConsent.value = false;
    try {
        await persist();
    } catch {
        customerFormError.value = 'This member could not be saved on this device. Check browser storage and try again.';
    }
}

async function checkout() {
    if (checkoutBusy.value) return;
    if (!currentBusinessDay.value || !currentShift.value) {
        checkoutError.value = currentBusinessDay.value
            ? 'Open a shift before completing a sale.'
            : 'Start of Day is required before completing a sale.';
        return;
    }
    if (!state.value.cart.length) {
        checkoutError.value = 'Add at least one item to the cart.';
        return;
    }
    if (paymentMethod.value === 'cash' && cashShort.value > 0) {
        checkoutError.value = `Cash is short by ${money(cashShort.value)}. Enter the amount received.`;
        return;
    }
    if (!storageReady.value) {
        checkoutError.value = 'This device is not ready to save sales. Please wait and try again.';
        return;
    }
    if (hasRestaurant.value && state.value.activeOrderType === 'dine_in' && !state.value.activeTableLabel?.trim()) {
        checkoutError.value = 'Enter a table or tab identifier before completing a dine-in order.';
        return;
    }
    if (state.value.loyaltyRedeem && !canCheckout.value) {
        checkoutError.value = !pointsMode.value && activeLoyaltyProgram.value?.reward_type === 'free_item' && !selectedFreeItem.value
            ? 'Choose an eligible item in the cart for this free-item reward.'
            : pointsMode.value
                ? 'Select a member with enough points and a qualifying sale before redeeming points.'
                : 'Select a member with enough stamps before redeeming a reward.';
        return;
    }

    const soldAt = new Date().toISOString();
    const saleUuid = newUuid();
    const saleSubtotal = Number(subtotal.value.toFixed(2));
    const saleLoyaltyDiscount = Number(loyaltyDiscountAmount.value.toFixed(2));
    const saleDiscount = Number((discountAmount.value + saleLoyaltyDiscount).toFixed(2));
    const total = Number(grandTotal.value.toFixed(2));
    const dailyOrderNo = Math.max(
        Number(currentBusinessDay.value?.live_totals?.daily_order_count ?? 0),
        ...state.value.sales
            .filter((existingSale) => existingSale.business_day_id === currentBusinessDay.value?.id)
            .map((existingSale) => Number(existingSale.daily_order_no ?? 0)),
    ) + 1;
    const saleItems: SaleItemPayload[] = state.value.cart.map((line) => ({
        uuid: newUuid(),
        product_id: line.product_id,
        product_name: line.product_name,
        product_variant_id: line.product_variant_id,
        variant_name: line.variant_name,
        modifiers_json: cloneData(line.modifiers_json),
        quantity: line.quantity,
        unit_name: line.unit_name ?? state.value.catalog.find((product) => product.id === line.product_id)?.unit_name,
        batch_number: line.batch_number ?? state.value.catalog.find((product) => product.id === line.product_id)?.batch_number ?? null,
        expiry_date: line.expiry_date ?? state.value.catalog.find((product) => product.id === line.product_id)?.expiry_date ?? null,
        unit_cost: line.unit_cost,
        unit_price: line.unit_price,
        line_total: Number((line.unit_price * line.quantity).toFixed(2)),
        assigned_staff_id: hasService.value ? line.assigned_staff_id : null,
        service_status: hasService.value ? line.service_status : null,
        item_note: line.item_note.trim() || null,
    }));
    const customer = selectedCustomer.value;
    const redeemedStamps = !pointsMode.value && state.value.loyaltyRedeem ? Number(activeLoyaltyProgram.value?.stamps_required ?? 0) : 0;
    const customerSnapshot: CustomerSnapshot | null = customer?.id === null
        ? {
            name: customer.name,
            phone: customer.phone,
            privacy_consent: true,
            privacy_consent_at: customer.privacy_consent_at ?? soldAt,
        }
        : null;
    const rewardLineIndex = state.value.cart.findIndex((line) => line.key === state.value.rewardItemKey);
    const sale: LocalSale = {
        uuid: saleUuid,
        store_uuid: props.selectedStoreUuid,
        shift_uuid: currentShift.value.uuid,
        business_day_id: currentBusinessDay.value?.id ?? null,
        daily_order_no: dailyOrderNo,
        order_number: `POS-${soldAt.replace(/\D/g, '').slice(0, 14)}-${saleUuid.slice(0, 6).toUpperCase()}`,
        cashier_name: activeCashierName.value,
        subtotal: saleSubtotal,
        discount_amount: saleDiscount,
        discount_reason: [
            discountReason.value.trim(),
            state.value.loyaltyRedeem ? activeLoyaltyProgram.value?.program_name ?? 'Loyalty reward' : '',
        ].filter(Boolean).join(' · ') || null,
        grand_total: total,
        total_cost: Number(state.value.cart.reduce((sum, line) => sum + line.unit_cost * line.quantity, 0).toFixed(2)),
        sold_at: soldAt,
        status: 'completed',
        offline_queued: !online.value,
        order_type: hasRestaurant.value ? state.value.activeOrderType ?? 'take_out' : null,
        table_label: hasRestaurant.value ? state.value.activeTableLabel?.trim() || null : null,
        customer_id: customer?.id ?? null,
        ...(customerSnapshot ? { customer_snapshot: customerSnapshot } : {}),
        loyalty_redeem: state.value.loyaltyRedeem,
        loyalty_discount_php: saleLoyaltyDiscount,
        loyalty_reward_item_uuid: !pointsMode.value && state.value.loyaltyRedeem && activeLoyaltyProgram.value?.reward_type === 'free_item'
            ? saleItems[rewardLineIndex]?.uuid ?? null
            : null,
        loyalty_points_redeemed: loyaltyPointsToRedeem.value,
        loyalty_result: customer ? {
            customer_id: customer.id ?? 0,
            phone: customer.phone,
            program_type: pointsMode.value ? 'points' : 'stamps',
            stamps_balance: pointsMode.value ? customer.stamps_balance : estimatedCustomerBalance.value,
            lifetime_stamps: customer.lifetime_stamps + (pointsMode.value ? 0 : loyaltyStampsEstimate.value),
            points_balance: pointsMode.value ? estimatedCustomerBalance.value : Number(customer.points_balance ?? 0),
            lifetime_points: Number(customer.lifetime_points ?? 0) + (pointsMode.value ? loyaltyPointsEstimate.value : 0),
            total_visits: customer.total_visits + 1,
            stamps_earned: pointsMode.value ? 0 : loyaltyStampsEstimate.value,
            stamps_redeemed: redeemedStamps,
            stamps_required: Number(activeLoyaltyProgram.value?.stamps_required ?? 0),
            points_earned: pointsMode.value ? loyaltyPointsEstimate.value : 0,
            points_redeemed: loyaltyPointsToRedeem.value,
        } : null,
        sale_items: saleItems,
        payments: [{
            uuid: newUuid(),
            method: paymentMethod.value,
            amount: total,
            amount_tendered: paymentMethod.value === 'cash' ? Number(cashTendered.value || 0) : null,
            change_amount: paymentMethod.value === 'cash' ? Number(changeDue.value.toFixed(2)) : 0,
            reference_number: paymentMethod.value === 'cash' ? null : referenceNumber.value.trim() || null,
            paid_at: soldAt,
        }],
        synced: false,
    };

    const nextState = cloneData(state.value);
    nextState.sales.unshift(sale);
    const pendingSales = nextState.sales.filter((item) => !item.synced);
    nextState.sales = [
        ...pendingSales,
        ...nextState.sales.filter((item) => item.synced).slice(0, Math.max(0, 100 - pendingSales.length)),
    ];
    nextState.catalog = nextState.catalog.map((product) => {
        const soldQuantity = sale.sale_items.filter((item) => item.product_id === product.id)
            .reduce((sum, item) => sum + item.quantity, 0);
        return product.track_inventory
        ? {
            ...product,
            stock_qty: state.value.settings?.allow_negative_stock
                ? Number(product.stock_qty) - soldQuantity
                : Math.max(0, Number(product.stock_qty) - soldQuantity),
        }
            : product;
    });
    checkoutBusy.value = true;
    try {
        await persist(nextState);
        state.value = nextState;
        receiptActionError.value = '';
        mobileCheckoutOpen.value = false;
        mobileCartOpen.value = false;
        receiptSale.value = cloneData(sale);
        receiptIsReprint.value = false;
        resetCart();
        if (online.value) {
            await syncNow();
            showSuccess(pendingSyncCount.value === 0
                ? `Sale ${receiptDisplayNumber(sale)} saved and synced. Ready for the next customer.`
                : `Sale ${receiptDisplayNumber(sale)} is saved on this device and will sync automatically.`);
        } else {
            showSuccess(`Sale ${receiptDisplayNumber(sale)} saved on this device. It will sync automatically when you are online.`);
        }
    } catch {
        checkoutError.value = 'The sale was not completed because this device could not save it. Check browser storage and try again.';
    } finally {
        checkoutBusy.value = false;
    }
}

async function apiRequest<T>(path: string, init: RequestInit = {}): Promise<T> {
    const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    const response = await fetch(path, {
        ...init,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
            ...init.headers,
        },
    });
    if (!response.ok) {
        const error = new Error('The store could not sync right now.') as Error & { status: number };
        error.status = response.status;
        throw error;
    }
    return response.json() as Promise<T>;
}

function mergeCatalog(incomingProducts: Product[]): Product[] {
    const products = new Map(state.value.catalog.map((product) => [product.id, product]));
    for (const product of incomingProducts) {
        if (product.deleted_at || product.is_active === false) products.delete(product.id);
        else products.set(product.id, { ...product, variants: product.variants ?? [], modifiers: product.modifiers ?? [] });
    }
    return [...products.values()].sort((a, b) => a.name.localeCompare(b.name));
}

function mergeCategories(incomingCategories: Category[]): Category[] {
    const categories = new Map(state.value.categories.map((category) => [category.id, category]));
    for (const category of incomingCategories) {
        if (category.deleted_at || category.is_active === false) categories.delete(category.id);
        else categories.set(category.id, category);
    }
    return [...categories.values()].sort((a, b) => a.name.localeCompare(b.name));
}

function mergeCustomers(incomingCustomers: Customer[]): Customer[] {
    const customers = new Map(state.value.customers.map((customer) => [customer.phone, customer]));
    for (const customer of incomingCustomers) {
        customers.set(customer.phone, customer);
    }
    return [...customers.values()].sort((a, b) => a.name.localeCompare(b.name));
}

async function syncNow(includePendingRecords = true) {
    if (!online.value || syncing.value || !storageReady.value) return;
    syncing.value = true;
    lastSyncStartedAt = Date.now();
    syncProblem.value = false;
    syncWarningDismissed.value = false;
    try {
        const pendingShifts = state.value.shifts.filter((shift) => !shift.synced);
        const pendingSales = state.value.sales.filter((sale) => !sale.synced);
        const pendingCartVoids = state.value.cartVoids.filter((entry) => !entry.synced);
        if (includePendingRecords && (pendingShifts.length || pendingSales.length || pendingCartVoids.length)) {
            const result = await apiRequest<{
                synced_uuids?: { shifts?: string[]; sales?: string[]; cart_voids?: string[] };
                errors?: { shifts?: unknown[]; sales?: unknown[]; cart_voids?: unknown[] };
                shift_summaries?: Record<string, ShiftSummary>;
                loyalty_results?: Record<string, LoyaltyResult>;
                daily_order_numbers?: Record<string, number | null>;
                sale_ids?: Record<string, number>;
            }>('/pos/terminal/sync/push', {
                method: 'POST',
                body: JSON.stringify({
                    shifts: pendingShifts.map(withoutLocalSyncFlag),
                    sales: pendingSales.map(withoutLocalSyncFlag),
                    cart_voids: pendingCartVoids.map(withoutLocalSyncFlag),
                }),
            });
            const syncedShifts = new Set(result.synced_uuids?.shifts ?? []);
            const syncedSales = new Set(result.synced_uuids?.sales ?? []);
            const syncedCartVoids = new Set(result.synced_uuids?.cart_voids ?? []);
            state.value.shifts = state.value.shifts.map((shift) => syncedShifts.has(shift.uuid) ? { ...shift, synced: true } : shift);
            state.value.sales = state.value.sales.map((sale) => {
                if (!syncedSales.has(sale.uuid)) return sale;
                const loyaltyResult = result.loyalty_results?.[sale.uuid] ?? sale.loyalty_result ?? null;
                if (loyaltyResult) {
                    const existing = state.value.customers.find((customer) => customer.phone === loyaltyResult.phone);
                    upsertCustomer({
                        id: loyaltyResult.customer_id,
                        name: existing?.name ?? sale.customer_snapshot?.name ?? 'Loyalty member',
                        phone: loyaltyResult.phone,
                        stamps_balance: loyaltyResult.stamps_balance,
                        lifetime_stamps: loyaltyResult.lifetime_stamps,
                        points_balance: loyaltyResult.points_balance ?? existing?.points_balance ?? 0,
                        lifetime_points: loyaltyResult.lifetime_points ?? existing?.lifetime_points ?? 0,
                        total_visits: loyaltyResult.total_visits,
                        privacy_consent_at: existing?.privacy_consent_at ?? sale.customer_snapshot?.privacy_consent_at ?? null,
                    });
                }
                const syncedSale = {
                    ...sale,
                    synced: true,
                    server_sale_id: result.sale_ids?.[sale.uuid] ?? sale.server_sale_id,
                    daily_order_no: result.daily_order_numbers?.[sale.uuid] ?? sale.daily_order_no ?? null,
                    customer_id: loyaltyResult?.customer_id ?? sale.customer_id,
                    loyalty_result: loyaltyResult,
                };
                if (receiptSale.value?.uuid === sale.uuid) receiptSale.value = syncedSale;
                return syncedSale;
            });
            state.value.shifts = state.value.shifts.map((shift) => {
                const summary = result.shift_summaries?.[shift.uuid];
                return summary ? {
                    ...shift,
                    status: summary.status,
                    opened_at: summary.opened_at,
                    closed_at: summary.closed_at,
                    opening_cash: Number(summary.opening_cash),
                    actual_cash: summary.actual_cash === null ? null : Number(summary.actual_cash),
                    expected_cash: Number(summary.expected_cash),
                    total_cash_sales: Number(summary.total_cash_sales),
                    total_ewallet_sales: Number(summary.total_ewallet_sales),
                    total_cash_in: Number(summary.total_cash_in),
                    total_cash_out: Number(summary.total_cash_out),
                } : shift;
            });
            state.value.cartVoids = state.value.cartVoids.map((entry) => (
                syncedCartVoids.has(entry.uuid) ? { ...entry, synced: true } : entry
            ));
            const hasItemErrors = Boolean(
                result.errors?.shifts?.length || result.errors?.sales?.length || result.errors?.cart_voids?.length,
            );
            syncProblem.value = hasItemErrors;
            syncMessage.value = hasItemErrors
                ? 'Some saved sales need attention. They remain safely on this device; ask a manager to review them.'
                : '';
            await persist();
            await refreshBusinessDay();
        }

        const cursor = state.value.lastSyncedAt ? `&last_synced_at=${encodeURIComponent(state.value.lastSyncedAt)}` : '';
        const pulled = await apiRequest<{
            products?: Product[]; categories?: Category[]; store_settings?: Settings; staff?: Staff[];
            loyalty_program?: LoyaltyProgram | null; customers?: Customer[]; synced_at?: string;
        }>(`${storeScopedApiPath('/pos/terminal/sync/pull')}${cursor}`);
        state.value.catalog = mergeCatalog(pulled.products ?? []);
        state.value.categories = mergeCategories(pulled.categories ?? []);
        if (pulled.store_settings) state.value.settings = pulled.store_settings;
        if (pulled.staff) state.value.staff = pulled.staff.map(({ id, name }) => ({ id, name }));
        state.value.loyaltyProgram = pulled.loyalty_program ?? null;
        state.value.customers = pulled.loyalty_program
            ? mergeCustomers(pulled.customers ?? [])
            : [];
        if (!pulled.loyalty_program) {
            state.value.activeCustomerPhone = null;
            state.value.loyaltyRedeem = false;
            state.value.rewardItemKey = null;
        }
        state.value.lastSyncedAt = pulled.synced_at ?? state.value.lastSyncedAt;
        if (!configuredPayments.value.includes(paymentMethod.value as 'cash' | 'gcash' | 'maya' | 'bank_transfer')) {
            paymentMethod.value = configuredPayments.value[0] ?? '';
        }
        await persist();
        if (!syncProblem.value) {
            syncMessage.value = pendingSyncCount.value
                ? `${pendingSyncCount.value} record${pendingSyncCount.value === 1 ? '' : 's'} still saved on this device.`
                : 'Everything is synced.';
            if (syncSuccessTimer) clearTimeout(syncSuccessTimer);
            if (!pendingSyncCount.value) {
                syncSuccessTimer = setTimeout(() => {
                    if (!syncProblem.value && !pendingSyncCount.value) syncMessage.value = '';
                }, 5000);
            }
        }
    } catch {
        syncProblem.value = true;
        syncMessage.value = pendingSyncCount.value
            ? `Sync paused. ${pendingSyncCount.value} record${pendingSyncCount.value === 1 ? '' : 's'} are safe on this device and will retry automatically.`
            : 'Could not refresh store data. Your saved POS records remain safe on this device.';
    } finally {
        syncing.value = false;
    }
}

function onOnline() {
    online.value = true;
    offlineNoticeDismissed.value = false;
    void syncNow();
}

function onOffline() {
    online.value = false;
    offlineNoticeDismissed.value = false;
    state.value.sales = state.value.sales.map((sale) => sale.synced ? sale : { ...sale, offline_queued: true });
    void persist().catch(() => {
        storageError.value = 'Offline sales could not be marked for sync. Keep this browser open and contact a manager.';
    });
}

function onTerminalResume() {
    if (document.visibilityState !== 'visible' || !online.value || !storageReady.value || syncing.value) return;
    if (Date.now() - lastSyncStartedAt < foregroundSyncThrottleMs) return;
    void syncNow(false);
}

function onHashChange() {
    if (window.location.hash === '#held-orders') {
        showHeldOrders.value = true;
        void nextTick(() => document.getElementById('held-orders')?.scrollIntoView({ behavior: 'smooth' }));
    }
}

function restorePosViewPreferences() {
    try {
        const savedMode = localStorage.getItem(viewModePreferenceKey());
        viewMode.value = savedMode === 'scan-first' || savedMode === 'compact-tiles'
            ? savedMode
            : defaultPosViewMode(state.value.settings?.store_mode);
        showPhotos.value = localStorage.getItem(photoPreferenceKey()) === 'true';
    } catch {
        viewModePersistenceError.value = 'POS view preferences could not be read in this browser.';
    }
}

function setViewMode(mode: string) {
    if (mode !== 'scan-first' && mode !== 'compact-tiles') return;
    viewMode.value = mode;
    viewModePersistenceError.value = '';
    try {
        localStorage.setItem(viewModePreferenceKey(), mode);
    } catch {
        viewModePersistenceError.value = 'POS view mode could not be saved in this browser.';
    }
}

function setViewModeAndCloseMenu(mode: string) {
    setViewMode(mode);
    closePosActionsMenu();
}

function setShowPhotos(value: boolean) {
    showPhotos.value = value;
    viewModePersistenceError.value = '';
    try {
        localStorage.setItem(photoPreferenceKey(), String(value));
    } catch {
        viewModePersistenceError.value = 'Photo preference could not be saved in this browser.';
    }
}

function restoreFocusPreference() {
    try {
        const savedPreference = localStorage.getItem(focusPreferenceKey);
        focusView.value = isCashier.value
            ? true
            : savedPreference === 'true';
        if (isCashier.value && savedPreference !== 'true') {
            localStorage.setItem(focusPreferenceKey, 'true');
        }
    } catch {
        focusView.value = isCashier.value;
        focusPreferenceError.value = 'Focus View preference could not be saved in this browser.';
    }
}

function setFocusView(value: boolean) {
    focusView.value = value;
    try {
        localStorage.setItem(focusPreferenceKey, String(value));
        focusPreferenceError.value = '';
    } catch {
        focusPreferenceError.value = 'Focus View preference could not be saved in this browser.';
    }
    if (value && !posLocked.value) void nextTick(() => searchInput.value?.focus());
}

function toggleFocusView() {
    if (!canExitFocusView.value) return;
    setFocusView(!focusView.value);
}

async function toggleBrowserFullscreen() {
    fullscreenError.value = '';
    try {
        if (document.fullscreenElement) {
            await document.exitFullscreen();
        } else {
            await document.documentElement.requestFullscreen();
        }
    } catch {
        fullscreenError.value = 'Fullscreen is unavailable. Use F11 in your browser instead.';
    }
}

function onFullscreenChange() {
    isFullscreen.value = Boolean(document.fullscreenElement);
}

function toggleHeldOrders() {
    showHeldOrders.value = !showHeldOrders.value;
    void nextTick(() => document.getElementById('held-orders')?.scrollIntoView({ behavior: 'smooth' }));
}

function closePosActionsMenu() {
    if (posActionsMenu.value) {
        posActionsMenu.value.open = false;
    }
}

function onKeyboard(event: KeyboardEvent) {
    if (event.key === 'Escape' && customizingProduct.value) {
        event.preventDefault();
        closeProductCustomization();
        return;
    }
    if (event.key === 'Escape' && itemLookupOpen.value) {
        event.preventDefault();
        closeItemLookup();
        return;
    }
    if (customizingProduct.value || itemLookupOpen.value) return;

    const keyboardTarget = event.target as HTMLElement | null;
    if (posLocked.value || endShiftModalOpen.value || (zReadingModalOpen.value && pinPurpose.value === 'end_day')) {
        const isCashEntry = keyboardTarget instanceof HTMLInputElement
            && ['Opening cash in Philippine pesos', 'Actual cash counted at end of shift'].includes(keyboardTarget.getAttribute('aria-label') ?? '');
        if (isCashEntry) return;
        if (/^\d$/.test(event.key)) {
            event.preventDefault();
            appendPinDigit(event.key);
        } else if (event.key === 'Backspace') {
            event.preventDefault();
            backspacePinEntry();
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (pinVerifiedUser.value && pinPurpose.value === 'start') void openShift();
            else if (pinVerifiedUser.value && pinPurpose.value === 'end') void closeShift();
            else if (pinVerifiedUser.value && pinPurpose.value === 'start_day') {
                if (canReopenBusinessDay.value) void reopenBusinessDay();
                else void startBusinessDay();
            }
            else if (pinVerifiedUser.value && pinPurpose.value === 'end_day') void finalizeBusinessDay();
            else void submitPin();
        }
        return;
    }

    const target = event.target as HTMLElement | null;
    const isTyping = target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement;
    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
        event.preventDefault();
        void checkout();
        return;
    }
    if (event.key === 'F2') {
        event.preventDefault();
        if (focusView.value) {
            if (!itemLookupOpen.value) openItemLookup();
        } else {
            searchInput.value?.focus();
        }
        return;
    }
    if (event.key === '/' && !isTyping) {
        event.preventDefault();
        searchInput.value?.focus();
    }
}

function toggleSeniorPwdDiscount() {
    if (seniorPwdDiscountActive.value) {
        discountInput.value = 0;
        discountReason.value = '';
        return;
    }
    discountInput.value = seniorPwdDiscountEstimate.value;
    discountReason.value = seniorPwdDiscountReason;
}

watch([discountInput, discountReason, paymentMethod, cashTendered, referenceNumber], updateDraft);
watch([() => state.value.activeOrderType, () => state.value.activeTableLabel], updateDraft);
watch([() => state.value.activeCustomerPhone, () => state.value.loyaltyRedeem, () => state.value.rewardItemKey], updateDraft);
watch(subtotal, () => {
    if (seniorPwdDiscountActive.value) {
        discountInput.value = seniorPwdDiscountEstimate.value;
    }
});
onMounted(async () => {
    restoreFocusPreference();
    onFullscreenChange();
    refreshManilaTime();
    clockInterval = setInterval(refreshManilaTime, 30000);
    document.addEventListener('fullscreenchange', onFullscreenChange);
    try {
        const saved = await loadOfflinePosState<OfflineState>(
            props.userId,
            props.selectedStoreUuid,
            props.selectedStoreUuid === props.defaultStoreUuid,
        );
        state.value = saved
            ? {
                ...emptyState(),
                ...saved,
                staff: saved.staff ?? props.staff,
                activeOrderType: saved.activeOrderType ?? 'take_out',
                activeTableLabel: saved.activeTableLabel ?? '',
                customers: saved.customers ?? props.customers ?? [],
                loyaltyProgram: saved.loyaltyProgram ?? props.loyaltyProgram ?? null,
                activeCustomerPhone: saved.activeCustomerPhone ?? null,
                loyaltyRedeem: saved.loyaltyRedeem ?? false,
                rewardItemKey: saved.rewardItemKey ?? null,
            }
            : emptyState();
        if (props.products.length || !state.value.catalog.length) state.value.catalog = props.products;
        if (props.categories.length || !state.value.categories.length) state.value.categories = props.categories;
        if (props.settings) state.value.settings = props.settings;
        if (props.loyaltyProgram) state.value.loyaltyProgram = props.loyaltyProgram;
        else if (!props.loyaltyProgram) state.value.loyaltyProgram = null;
        if (props.customers.length) state.value.customers = mergeCustomers(props.customers);
        if (props.staff.length || !state.value.staff.length) state.value.staff = props.staff;
        if (props.activeShift) {
            const existing = state.value.shifts.find((shift) => shift.uuid === props.activeShift?.uuid);
            if (existing) {
                const preserveLocalClose = !existing.synced && existing.status === 'closed';
                Object.assign(existing, {
                    ...props.activeShift,
                    status: preserveLocalClose ? existing.status : props.activeShift.status,
                    closed_at: preserveLocalClose ? existing.closed_at : props.activeShift.closed_at,
                    actual_cash: preserveLocalClose ? existing.actual_cash : props.activeShift.actual_cash,
                    synced: existing.synced,
                });
            } else if (!state.value.shifts.some((shift) => shift.status === 'open')) {
                state.value.shifts.unshift({ ...props.activeShift, synced: true });
            }
        }
        if (!state.value.settings) state.value.settings = props.settings;
        restorePosViewPreferences();
        const openShift = state.value.shifts.find((shift) => shift.status === 'open');
        let savedLock = false;
        try {
            savedLock = localStorage.getItem(posLockPreferenceKey) === 'true';
        } catch {
            storageError.value = 'POS lock status could not be read in this browser.';
        }
        closingCash.value = Number(state.value.shifts.find((shift) => shift.status === 'open')?.expected_cash ?? 0);
        discountInput.value = 0;
        paymentMethod.value = configuredPayments.value[0] ?? 'cash';
        storageReady.value = true;
        if (navigator.onLine) await refreshBusinessDay();
        setPosLock(!openShift || savedLock || !currentBusinessDay.value);
        pinPurpose.value = !currentBusinessDay.value ? 'start_day' : openShift ? 'unlock' : 'start';
        activeOperator.value = openShift
            ? {
                id: openShift.cashier_id ?? props.userId,
                name: state.value.staff.find((member) => member.id === (openShift.cashier_id ?? props.userId))?.name ?? cashierName.value,
                role: 'tenant_user',
            }
            : null;
        await persist();
        if (navigator.onLine) {
            void syncNow();
            if (window.matchMedia('(pointer: fine)').matches && !posLocked.value) searchInput.value?.focus();
        }
        onHashChange();
    } catch {
        storageError.value = 'Local POS storage is unavailable. Enable browser storage before taking sales offline.';
    }
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    window.addEventListener('focus', onTerminalResume);
    document.addEventListener('visibilitychange', onTerminalResume);
    window.addEventListener('hashchange', onHashChange);
    window.addEventListener('keydown', onKeyboard);
});

onBeforeUnmount(() => {
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    window.removeEventListener('online', onOnline);
    window.removeEventListener('offline', onOffline);
    window.removeEventListener('focus', onTerminalResume);
    document.removeEventListener('visibilitychange', onTerminalResume);
    window.removeEventListener('hashchange', onHashChange);
    window.removeEventListener('keydown', onKeyboard);
    if (clockInterval) clearInterval(clockInterval);
    if (successTimer) clearTimeout(successTimer);
    if (syncSuccessTimer) clearTimeout(syncSuccessTimer);
});
</script>

<template>
    <Head :title="focusView ? 'POS Terminal · Focus View' : 'POS Terminal'" />
    <component
        :is="focusView ? 'div' : AppLayout"
        v-bind="focusView ? {} : { breadcrumbs: [{ title: 'POS Terminal', href: '/pos/terminal' }] }"
        :class="focusView ? 'min-h-dvh bg-background md:h-[100dvh] md:overflow-hidden' : undefined"
    >
        <main
            :class="[
                'pos-theme',
                focusView
                    ? 'flex min-h-dvh flex-col gap-4 overflow-x-hidden p-3 pb-[calc(5.5rem+env(safe-area-inset-bottom))] md:h-full md:min-h-0 md:gap-4 md:overflow-hidden md:p-4 md:pb-4'
                    : 'space-y-5 overflow-x-hidden p-3 pb-[calc(5.5rem+env(safe-area-inset-bottom))] md:p-6',
            ]"
        >
            <header v-if="focusView" class="z-30 flex shrink-0 items-center justify-between gap-2 rounded-2xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 py-2 shadow-sm sm:px-4">
                <div class="flex min-w-0 items-center gap-2.5 sm:gap-3">
                    <span class="relative flex size-10 shrink-0 items-center justify-center rounded-xl bg-[var(--pos-primary)] text-sm font-extrabold text-white sm:size-11">
                        {{ storeInitials }}
                        <span class="absolute -bottom-1 -right-1 size-3 rounded-full border-2 border-[var(--pos-surface)] sm:hidden" :class="currentShift ? 'bg-[var(--pos-success)]' : 'bg-[var(--pos-warning)]'" :aria-label="currentShift ? 'Shift open' : currentBusinessDay ? 'No shift open' : 'Store closed'"></span>
                    </span>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-bold leading-tight sm:text-base">{{ selectedStore?.name || state.settings?.store_name || 'Store checkout' }}</p>
                        <div class="mt-1 flex min-w-0 items-center gap-1.5 text-xs">
                            <span class="shrink-0 rounded-full bg-[var(--pos-secondary)] px-2 py-0.5 font-semibold text-[var(--pos-text)]">{{ archetypeName }}</span>
                            <span class="hidden truncate text-[var(--pos-muted)] sm:inline">{{ activeCashierName }}</span>
                        </div>
                    </div>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                    <label v-if="stores.length > 1" class="grid gap-0.5 text-xs font-medium">
                        <span class="sr-only">Branch</span>
                        <select
                            :value="selectedStoreUuid"
                            class="min-h-11 max-w-36 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-2 text-sm sm:max-w-52"
                            :disabled="!online || switchingStore"
                            aria-label="Select branch"
                            @change="switchStore(($event.target as HTMLSelectElement).value)"
                        >
                            <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <details class="relative hidden sm:block">
                        <summary class="flex min-h-12 cursor-pointer list-none items-center gap-2 rounded-xl border border-[var(--pos-border)] px-3 text-sm font-semibold hover:bg-[var(--pos-secondary)]">
                            <span class="size-2.5 rounded-full" :class="currentShift ? 'bg-[var(--pos-success)]' : 'bg-[var(--pos-warning)]'"></span>
                            <span>{{ currentShift ? 'Shift open' : currentBusinessDay ? 'Day open' : 'Store closed' }}</span>
                            <svg class="size-4 shrink-0 text-[var(--pos-muted)] transition-transform" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path d="m5 7.5 5 5 5-5" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </summary>
                        <div class="absolute right-0 top-full z-50 mt-2 grid w-64 gap-3 rounded-2xl border border-[var(--pos-border)] bg-[var(--pos-surface)] p-4 text-sm shadow-xl">
                            <div>
                                <p class="text-xs font-medium text-[var(--pos-muted)]">Business day</p>
                                <p class="font-semibold">{{ currentBusinessDay?.business_date ?? 'Not started' }}</p>
                            </div>
                            <div class="grid grid-cols-2 gap-3">
                                <div><p class="text-xs text-[var(--pos-muted)]">Day sales</p><p class="tabular-nums font-bold">{{ money(businessDaySales) }}</p></div>
                                <div><p class="text-xs text-[var(--pos-muted)]">Transactions</p><p class="tabular-nums font-bold">{{ businessDayTransactions }}</p></div>
                            </div>
                            <div><p class="text-xs text-[var(--pos-muted)]">Expected cash</p><p class="tabular-nums font-bold">{{ money(currentShift ? localShiftExpected : 0) }}</p></div>
                            <p class="border-t border-[var(--pos-border)] pt-2 text-xs text-[var(--pos-muted)]">Cashier: {{ activeCashierName }}</p>
                        </div>
                    </details>

                    <div
                        class="flex min-h-12 max-w-[48vw] items-center gap-2 rounded-xl border border-[var(--pos-border)] px-2.5 text-xs sm:max-w-none sm:px-3 sm:text-sm"
                        role="status"
                        aria-live="polite"
                        :aria-label="`${!online ? 'Offline' : syncing ? 'Syncing' : syncProblem ? 'Online with sync issue' : pendingSyncCount ? `Online, ${pendingSyncCount} records pending sync` : 'Online and synced'}; ${currentShift ? 'shift open' : currentBusinessDay ? 'no shift open' : 'store closed'}`"
                    >
                        <span class="size-2.5 shrink-0 rounded-full" :class="syncStatusDotClass"></span>
                        <span class="truncate">{{ currentShift ? 'Shift open' : currentBusinessDay ? 'No shift' : 'Closed' }} · {{ !online ? `Offline · ${pendingSyncCount} pending` : syncing ? 'Syncing' : syncProblem ? 'Sync issue' : pendingSyncCount ? `Online · ${pendingSyncCount} pending` : 'Online · Synced' }}</span>
                    </div>

                    <details ref="posActionsMenu" class="relative">
                        <summary class="flex min-h-12 min-w-12 cursor-pointer list-none items-center justify-center rounded-xl border border-[var(--pos-border)] text-xl font-bold hover:bg-[var(--pos-secondary)]" aria-label="Open POS actions menu">
                            <span aria-hidden="true">⋯</span>
                        </summary>
                        <div class="absolute right-0 top-full z-50 mt-2 grid max-h-[min(80dvh,38rem)] w-[min(20rem,calc(100vw-1.5rem))] gap-0.5 overflow-y-auto rounded-2xl border border-[var(--pos-border)] bg-[var(--pos-surface)] p-2 text-[var(--pos-text)] shadow-xl">
                            <p class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-[var(--pos-muted)]">{{ activeCashierName }} · {{ manilaTime }} PHT</p>
                            <button v-if="online" type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)] disabled:opacity-50" :disabled="syncing" @click="closePosActionsMenu(); syncNow()">{{ syncing ? 'Syncing…' : `Sync now · ${pendingSyncCount} pending` }}</button>
                            <button type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); toggleHeldOrders()">{{ hasRestaurant ? 'Open tabs' : 'Held orders' }} · {{ heldOrdersCount }}</button>
                            <button v-if="currentShift" type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); showXReading()">X-Reading</button>
                            <button v-if="isManager && currentBusinessDay" type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); openZReadingPreview()">End of Day · Z-Reading</button>
                            <button v-if="currentShift" type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); beginShiftEnd()">End shift</button>
                            <button v-if="currentShift" type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); lockPos()">Lock POS</button>
                            <button type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); recentSalesOpen = true">Recent sales · Reprint</button>
                            <label class="grid gap-1 border-t border-[var(--pos-border)] px-3 py-2 text-sm font-medium">
                                POS view mode
                                <select :value="viewMode" class="min-h-11 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-2" @change="setViewModeAndCloseMenu(($event.target as HTMLSelectElement).value)">
                                    <option value="scan-first">Classic Scan-First</option>
                                    <option value="compact-tiles">Compact Touch-Tile</option>
                                </select>
                            </label>
                            <button type="button" class="min-h-11 rounded-xl px-3 text-left text-sm font-medium hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu(); toggleBrowserFullscreen()">{{ isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen' }}</button>
                            <Link v-if="canExitFocusView" href="/dashboard" class="flex min-h-11 items-center rounded-xl px-3 text-sm font-semibold text-[var(--pos-primary)] hover:bg-[var(--pos-secondary)]" @click="closePosActionsMenu">Return to Admin</Link>
                        </div>
                    </details>
                </div>
            </header>
            <header v-else class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-semibold">POS Terminal</h1>
                    <p class="text-sm text-muted-foreground">{{ selectedStore?.name || state.settings?.store_name || 'Store checkout' }} · Search by product name, SKU, or barcode</p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <label v-if="stores.length > 1" class="grid gap-1 text-sm">
                        Branch
                        <select
                            :value="selectedStoreUuid"
                            class="min-h-11 max-w-60 rounded-md border bg-background px-3"
                            :disabled="!online || switchingStore"
                            @change="switchStore(($event.target as HTMLSelectElement).value)"
                        >
                            <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                        </select>
                    </label>
                    <div class="flex min-h-11 items-center gap-2 rounded-full border px-3 text-sm" role="status" aria-live="polite">
                        <span class="size-2.5 rounded-full" :class="syncStatusDotClass"></span>
                        <span>{{ syncStatusLabel }}</span>
                    </div>
                    <button v-if="online" type="button" class="min-h-11 rounded-lg border px-4 text-sm font-medium hover:bg-muted disabled:opacity-50" :disabled="syncing" @click="syncNow()">
                        {{ syncing ? 'Syncing…' : 'Sync now' }}
                    </button>
                    <button type="button" class="min-h-11 rounded-lg border px-4 text-sm font-medium hover:bg-muted" @click="toggleHeldOrders">
                        {{ hasRestaurant ? 'Open tabs' : 'Held orders' }} · {{ heldOrdersCount }}
                    </button>
                    <button v-if="currentShift" type="button" class="min-h-11 rounded-lg border px-4 text-sm font-semibold hover:bg-muted" @click="showXReading">X-Reading</button>
                    <button v-if="isManager && currentBusinessDay" type="button" class="min-h-11 rounded-lg border border-rose-300 px-4 text-sm font-semibold text-rose-800 hover:bg-rose-50" @click="openZReadingPreview">End of Day · Z-Reading</button>
                    <button v-if="canExitFocusView" type="button" class="min-h-11 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground hover:opacity-90" @click="toggleFocusView">
                        Enter Focus View
                    </button>
                </div>
            </header>

            <div
                v-if="businessDayError || (syncMessage && !syncWarningDismissed) || successMessage || storageError || (!online && !offlineNoticeDismissed) || focusPreferenceError || fullscreenError || viewModePersistenceError"
                class="pointer-events-none fixed inset-x-0 top-[max(0.75rem,env(safe-area-inset-top))] z-[80] flex max-h-[min(70dvh,32rem)] flex-col items-center gap-2 overflow-y-auto px-3 sm:inset-x-auto sm:right-4 sm:w-full sm:max-w-[36rem] sm:items-end"
                aria-live="polite"
                aria-relevant="additions text"
            >
                <div v-if="businessDayError" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 shadow-xl sm:p-4" role="alert">
                    <p class="min-w-0 flex-1">{{ businessDayError }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-amber-300 font-semibold hover:bg-amber-100" aria-label="Dismiss warning" @click="businessDayError = ''">×</button>
                </div>
                <div v-if="syncMessage && !syncWarningDismissed" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border p-3 text-sm shadow-xl sm:p-4" :class="syncProblem ? 'border-amber-300 bg-amber-50 text-amber-950' : 'border-emerald-200 bg-emerald-50 text-emerald-900'" :role="syncProblem ? 'alert' : 'status'">
                    <p class="min-w-0 flex-1">{{ syncMessage }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-current/20 font-semibold hover:bg-black/5" aria-label="Dismiss sync notice" @click="syncWarningDismissed = true">×</button>
                </div>
                <div v-if="successMessage" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-emerald-300 bg-emerald-50 p-3 text-sm font-medium text-emerald-950 shadow-xl sm:p-4" role="status">
                    <p class="min-w-0 flex-1">{{ successMessage }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-emerald-300 font-semibold hover:bg-emerald-100" aria-label="Dismiss success notice" @click="successMessage = ''">×</button>
                </div>
                <div v-if="storageError" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-rose-300 bg-rose-50 p-3 text-sm text-rose-900 shadow-xl sm:p-4" role="alert">
                    <p class="min-w-0 flex-1">{{ storageError }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-rose-300 font-semibold hover:bg-rose-100" aria-label="Dismiss storage error" @click="storageError = ''">×</button>
                </div>
                <div v-if="!online && !offlineNoticeDismissed" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 shadow-xl sm:p-4" role="status">
                    <p class="min-w-0 flex-1">You are offline. New sales and parked orders are saved on this device and will sync automatically when the internet returns.</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-amber-300 font-semibold hover:bg-amber-100" aria-label="Dismiss offline notice" @click="offlineNoticeDismissed = true">×</button>
                </div>
                <div v-if="focusPreferenceError" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 shadow-xl sm:p-4" role="status">
                    <p class="min-w-0 flex-1">{{ focusPreferenceError }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-amber-300 font-semibold hover:bg-amber-100" aria-label="Dismiss focus preference notice" @click="focusPreferenceError = ''">×</button>
                </div>
                <div v-if="fullscreenError" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 shadow-xl sm:p-4" role="alert">
                    <p class="min-w-0 flex-1">{{ fullscreenError }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-amber-300 font-semibold hover:bg-amber-100" aria-label="Dismiss fullscreen notice" @click="fullscreenError = ''">×</button>
                </div>
                <div v-if="viewModePersistenceError" class="pointer-events-auto flex w-full items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950 shadow-xl sm:p-4" role="alert">
                    <p class="min-w-0 flex-1">{{ viewModePersistenceError }}</p>
                    <button type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg border border-amber-300 font-semibold hover:bg-amber-100" aria-label="Dismiss view preference notice" @click="viewModePersistenceError = ''">×</button>
                </div>
            </div>

            <section v-if="currentBusinessDay && !focusView" class="flex shrink-0 flex-wrap items-center justify-between gap-2 rounded-xl border bg-card px-3 py-2 text-sm">
                <p><span class="font-semibold">Business day {{ currentBusinessDay.business_date }}</span> · {{ money(currentBusinessDay.live_totals?.net_sales ?? currentBusinessDay.net_sales ?? 0) }} net sales · {{ currentBusinessDay.live_totals?.transactions_count ?? currentBusinessDay.transactions_count ?? 0 }} transactions</p>
                <p class="font-semibold">Next receipt #{{ String(Number(currentBusinessDay.live_totals?.daily_order_count ?? 0) + 1).padStart(3, '0') }}</p>
            </section>

            <section v-if="showHeldOrders" id="held-orders" :class="focusView ? 'shrink-0 space-y-3 overflow-y-auto rounded-xl border bg-card p-4 md:max-h-[30vh] md:p-5' : 'space-y-3 rounded-xl border bg-card p-4 md:p-5'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div><h2 class="text-lg font-semibold">{{ hasRestaurant ? 'Open tabs' : 'Parked orders' }}</h2><p class="text-sm text-muted-foreground">{{ hasRestaurant ? 'Resume a tab to add items before final checkout.' : 'Saved on this device so you can serve another customer.' }}</p></div>
                    <button type="button" class="min-h-11 rounded-lg border px-4 text-sm" @click="showHeldOrders = false">Close</button>
                </div>
                <div v-if="state.heldOrders.length" class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
                    <article v-for="order in state.heldOrders" :key="order.uuid" class="rounded-lg border p-3">
                        <p class="font-medium">{{ order.table_label ? `${order.table_label} · ` : '' }}{{ order.cart.length }} line items · {{ money(order.cart.reduce((sum, line) => sum + line.quantity * line.unit_price, 0) - order.discount_amount) }}</p>
                        <p v-if="order.order_type" class="text-xs capitalize text-muted-foreground">{{ order.order_type.replace('_', ' ') }}</p>
                        <p class="mt-1 text-xs text-muted-foreground">Parked {{ new Date(order.saved_at).toLocaleTimeString() }}</p>
                        <div class="mt-3 flex gap-2">
                            <button type="button" class="min-h-11 flex-1 rounded-lg bg-primary px-3 text-sm font-medium text-primary-foreground" @click="resumeHeldOrder(order)">Resume</button>
                            <button type="button" class="min-h-11 rounded-lg border px-3 text-sm text-destructive" @click="discardHeldOrder(order)">Remove</button>
                        </div>
                    </article>
                </div>
                <p v-else class="rounded-lg bg-muted/40 p-5 text-center text-sm text-muted-foreground">{{ hasRestaurant ? 'No open tabs yet. Save an order as a tab to add items later.' : 'No parked orders yet. Use “Park order” to save a cart for later.' }}</p>
            </section>

            <section v-if="!currentBusinessDay" :class="focusView ? 'shrink-0 rounded-xl border border-rose-300 bg-card p-3 md:p-4' : 'rounded-xl border border-rose-300 bg-card p-4 md:p-5'">
                <h2 class="text-lg font-semibold">Store Closed — Start of Day Required</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ isManager ? 'Verify an Admin or Manager PIN on the lock screen to open today’s business day.' : 'Ask a Tenant Admin or Manager to start the business day before opening a cashier shift.' }}</p>
                <button v-if="isManager" type="button" class="mt-3 min-h-12 rounded-lg bg-primary px-5 font-semibold text-primary-foreground" @click="lockPos">Start of Day</button>
            </section>
            <section v-else-if="!currentShift" :class="focusView ? 'shrink-0 rounded-xl border border-primary/30 bg-card p-3 md:p-4' : 'rounded-xl border border-primary/30 bg-card p-4 md:p-5'">
                <h2 class="text-lg font-semibold">No active shift</h2>
                <p class="mt-1 text-sm text-muted-foreground">The terminal stays locked until a team member verifies their POS PIN and records opening cash.</p>
                <button type="button" class="mt-3 min-h-12 rounded-lg bg-primary px-5 font-semibold text-primary-foreground" @click="lockPos">Start a shift</button>
            </section>
            <section v-else-if="!focusView" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-3 md:px-5">
                <p class="text-sm"><span class="font-semibold">Shift open</span> · Started {{ new Date(currentShift.opened_at).toLocaleTimeString() }} · Expected cash {{ money(localShiftExpected) }}</p>
                <div class="flex flex-wrap gap-2">
                    <button v-if="!focusView" type="button" class="min-h-11 rounded-lg border px-4 text-sm font-semibold hover:bg-muted" @click="lockPos">Lock POS</button>
                    <button type="button" class="min-h-11 rounded-lg border border-rose-300 px-4 text-sm font-semibold text-rose-800 hover:bg-rose-50" @click="beginShiftEnd">End shift</button>
                </div>
            </section>

            <div :class="focusView ? 'grid min-h-0 min-w-0 flex-1 grid-cols-[minmax(0,1fr)] gap-4 md:grid-cols-[minmax(0,1fr)_minmax(22rem,34%)]' : 'grid min-w-0 items-start grid-cols-[minmax(0,1fr)] gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(22rem,34%)]'">
                <section :class="focusView ? 'flex min-h-0 min-w-0 flex-col gap-3 md:overflow-hidden md:rounded-2xl md:border md:border-[var(--pos-border)] md:bg-[var(--pos-surface)] md:p-3 md:shadow-sm lg:p-4' : 'min-w-0 space-y-4'">
                    <div :class="focusView ? 'sticky top-0 z-20 -mx-3 flex flex-col gap-2 bg-[var(--pos-bg)] px-3 py-2 sm:flex-row md:static md:mx-0 md:bg-transparent md:p-0' : 'flex flex-col gap-3 sm:flex-row'">
                        <label class="relative flex-1">
                            <span class="sr-only">Search products by name, SKU, or barcode</span>
                            <input ref="searchInput" v-model="search" type="search" autocomplete="off" :placeholder="isScanFirst ? 'Scan barcode or enter SKU / product name…' : 'Search products, SKU, or barcode…'" class="min-h-12 w-full rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-4 text-base text-[var(--pos-text)] shadow-sm outline-none transition focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)]/30" @keydown.enter.prevent="handleSearchEnter">
                        </label>
                        <div class="flex shrink-0 items-center gap-2">
                            <button v-if="isScanFirst" type="button" class="min-h-12 rounded-xl bg-[var(--pos-primary)] px-3 text-sm font-bold text-white hover:opacity-90 sm:px-4" @click="openItemLookup()">Browse Items (F2)</button>
                            <label v-if="isCompactTiles" class="flex min-h-12 items-center gap-2 rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-sm font-semibold text-[var(--pos-text)]">
                                <input type="checkbox" class="size-5 rounded border-[var(--pos-border)]" :checked="showPhotos" @change="setShowPhotos(($event.target as HTMLInputElement).checked)">
                                Show Photos
                            </label>
                            <button v-if="focusView" type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-4 text-sm font-semibold text-[var(--pos-text)] shadow-sm transition hover:bg-[var(--pos-secondary)] focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)] md:hidden" @click="mobileCartOpen = true">
                                Cart · {{ state.cart.length }} · {{ money(grandTotal) }}
                            </button>
                        </div>
                    </div>

                    <nav v-if="!isScanFirst" :class="focusView ? 'sticky top-[4.25rem] z-10 -mx-3 flex gap-2 overflow-x-auto bg-[var(--pos-bg)] px-3 pb-2 md:static md:mx-0 md:shrink-0 md:bg-transparent md:px-0' : 'flex gap-2 overflow-x-auto pb-1'" aria-label="Product categories">
                        <button v-for="category in categoriesForFilter" :key="category.id ?? 'all'" type="button" class="min-h-12 shrink-0 rounded-full border border-[var(--pos-border)] px-4 text-sm font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)]" :class="category.id === null
                            ? selectedCategory === null ? 'border-[var(--pos-primary)] bg-[var(--pos-primary)] text-white shadow-sm' : 'bg-[var(--pos-surface)] text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]'
                            : selectedCategory === category.id ? 'shadow-sm ring-2 ring-inset ring-[var(--pos-primary)]' : 'hover:brightness-95'" :style="categoryFilterStyle(category)" :aria-pressed="selectedCategory === category.id" @click="selectedCategory = category.id">
                            {{ category.name }}
                        </button>
                    </nav>

                    <section v-if="isScanFirst" class="flex min-h-0 flex-1 flex-col overflow-hidden rounded-2xl border border-[var(--pos-border)] bg-[var(--pos-surface)] text-[var(--pos-text)] shadow-sm">
                        <header class="flex shrink-0 items-center justify-between gap-3 border-b border-[var(--pos-border)] px-4 py-3">
                            <div>
                                <h2 class="font-bold">Live order</h2>
                                <p class="text-xs text-[var(--pos-muted)]">Receipt line items · {{ state.cart.length }} item{{ state.cart.length === 1 ? '' : 's' }}</p>
                            </div>
                            <button v-if="state.cart.length" type="button" class="min-h-11 rounded-lg px-3 text-sm font-medium underline" @click="clearCartWithAudit">Clear order</button>
                        </header>
                        <div class="min-h-0 flex-1 overflow-auto">
                            <table class="w-full min-w-[650px] border-collapse text-left text-sm">
                                <thead class="sticky top-0 z-10 bg-[var(--pos-secondary)] text-xs uppercase tracking-wide text-[var(--pos-muted)]">
                                    <tr>
                                        <th scope="col" class="px-3 py-3">Item / metadata</th>
                                        <th scope="col" class="px-3 py-3">Quantity</th>
                                        <th scope="col" class="px-3 py-3 text-right">Unit price</th>
                                        <th scope="col" class="px-3 py-3 text-right">Line total</th>
                                        <th scope="col" class="px-3 py-3"><span class="sr-only">Remove</span></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-[var(--pos-border)]">
                                    <tr v-for="line in state.cart" :key="line.key">
                                        <td class="max-w-[22rem] px-3 py-3">
                                            <p class="font-semibold">{{ line.product_name }}{{ line.variant_name ? ` · ${line.variant_name}` : '' }}</p>
                                            <p class="mt-1 text-xs text-[var(--pos-muted)]">
                                                <span>{{ line.unit_name }}</span>
                                                <span v-if="line.modifiers_json.length"> · {{ line.modifiers_json.map((modifier) => modifier.name).join(', ') }}</span>
                                                <span v-if="line.batch_number"> · Batch {{ line.batch_number }}</span>
                                                <span v-if="line.expiry_date"> · Expires {{ line.expiry_date }}</span>
                                                <span v-if="line.assigned_staff_id"> · {{ state.staff.find((member) => member.id === line.assigned_staff_id)?.name ?? 'Staff assigned' }}</span>
                                                <span v-if="line.item_note"> · {{ line.item_note }}</span>
                                            </p>
                                            <div v-if="hasWeightBulk" class="mt-2 flex flex-wrap gap-1">
                                                <button v-for="quantity in [0.25, 0.5, 1, 1.25]" :key="quantity" type="button" class="min-h-10 rounded-md border border-[var(--pos-border)] px-2 text-xs" @click="setQuantity(line, quantity)">{{ quantity }} {{ line.unit_name }}</button>
                                            </div>
                                            <label v-if="hasService" class="mt-2 grid max-w-56 gap-1 text-xs">Assigned staff
                                                <select v-model="line.assigned_staff_id" class="min-h-10 rounded-md border border-[var(--pos-border)] bg-[var(--pos-surface)] px-2 text-sm">
                                                    <option :value="null">Unassigned</option>
                                                    <option v-for="member in state.staff" :key="member.id" :value="member.id">{{ member.name }}</option>
                                                </select>
                                            </label>
                                            <label v-if="hasService" class="mt-2 grid max-w-56 gap-1 text-xs">Job ticket status
                                                <select v-model="line.service_status" class="min-h-10 rounded-md border border-[var(--pos-border)] bg-[var(--pos-surface)] px-2 text-sm">
                                                    <option value="pending">Pending</option>
                                                    <option value="ready">Ready for pickup</option>
                                                    <option value="claimed">Claimed</option>
                                                </select>
                                            </label>
                                            <label v-if="hasService || hasRetail || hasCafe" class="mt-2 grid max-w-72 gap-1 text-xs">
                                                {{ hasService ? 'Job / claim note' : hasRetail ? 'Serial / warranty note' : 'Drink / modifier note' }}
                                                <input v-model="line.item_note" maxlength="1000" class="min-h-10 rounded-md border border-[var(--pos-border)] bg-[var(--pos-surface)] px-2 text-sm" placeholder="Optional">
                                            </label>
                                        </td>
                                        <td class="px-3 py-3">
                                            <div class="flex items-center gap-1">
                                                <button type="button" class="size-11 rounded-lg border border-[var(--pos-border)]" :aria-label="`Remove ${quantityStep} ${line.product_name}`" @click="changeQuantity(line, -quantityStep)">−</button>
                                                <input :value="line.quantity" type="number" min="0.01" :step="hasWeightBulk ? '0.01' : '1'" :aria-label="`${line.product_name} quantity`" class="h-11 w-16 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] text-center tabular-nums" @change="setQuantity(line, Number(($event.target as HTMLInputElement).value))">
                                                <button type="button" class="size-11 rounded-lg border border-[var(--pos-border)] disabled:opacity-40" :aria-label="`Add ${quantityStep} ${line.product_name}`" :disabled="!state.settings?.allow_negative_stock && availableStock(line.product_id) < quantityStep" @click="changeQuantity(line, quantityStep)">+</button>
                                            </div>
                                        </td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right tabular-nums">{{ money(line.unit_price) }}</td>
                                        <td class="whitespace-nowrap px-3 py-3 text-right font-bold tabular-nums">{{ money(line.unit_price * line.quantity) }}</td>
                                        <td class="px-3 py-3">
                                            <button type="button" class="size-11 rounded-lg border border-[var(--pos-border)] text-lg text-rose-700" :aria-label="`Remove ${line.product_name} from order`" @click="setQuantity(line, 0)">×</button>
                                        </td>
                                    </tr>
                                    <tr v-if="!state.cart.length">
                                        <td colspan="5" class="p-10 text-center">
                                            <p class="font-semibold">Order is empty</p>
                                            <p class="mt-1 text-sm text-[var(--pos-muted)]">{{ state.catalog.length ? 'Scan a barcode / SKU or open Browse Items (F2).' : 'There are no products in this catalog yet.' }}</p>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <div v-if="filteredProducts.length && !isScanFirst" :class="focusView ? 'grid grid-cols-2 content-start gap-3 max-[359px]:grid-cols-1 md:grid-cols-3 md:min-h-0 md:flex-1 md:auto-rows-max md:overflow-y-auto md:pr-1 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6' : 'grid gap-3 sm:grid-cols-2 lg:grid-cols-3'">
                        <PosProductCard
                            v-for="product in filteredProducts"
                            :key="product.id"
                            :product="product"
                            :display-price="productPrice(product) + selectedModifierList(product).reduce((sum, modifier) => sum + Number(modifier.additional_price), 0)"
                            :available-stock="availableStock(product.id)"
                            :allow-negative-stock="Boolean(state.settings?.allow_negative_stock)"
                            :category-name="state.categories.find((category) => category.id === product.category_id)?.name"
                            :category-color="state.categories.find((category) => category.id === product.category_id)?.color"
                            :has-specialty-expiry="hasSpecialtyExpiry"
                            :has-options="productNeedsCustomization(product)"
                            :compact="isCompactTiles"
                            :show-photo="!focusView || showPhotos"
                            @add="selectProduct(product)"
                        />
                    </div>
                    <div v-else-if="!isScanFirst" class="rounded-2xl border border-dashed border-[var(--pos-border)] bg-[var(--pos-surface)] p-8 text-center shadow-sm">
                        <h2 class="font-semibold">{{ state.catalog.length ? 'No products found' : 'No products in this catalog yet' }}</h2>
                        <p class="mt-1 text-sm text-muted-foreground">{{ search || selectedCategory !== null ? 'Try another search or choose a different category.' : 'Ask a store manager to add products before checkout.' }}</p>
                        <Link v-if="userRole === 'tenant_admin' && !state.catalog.length" href="/products" class="mt-4 inline-flex min-h-11 items-center rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground">Add your first product</Link>
                    </div>
                </section>

                <div v-if="focusView && mobileCartOpen" class="fixed inset-0 z-30 bg-slate-950/55 md:hidden" aria-hidden="true" @click="mobileCartOpen = false"></div>
                <aside
                    ref="cartElement"
                    :role="focusView && mobileCartOpen ? 'dialog' : undefined"
                    :aria-modal="focusView && mobileCartOpen ? 'true' : undefined"
                    aria-label="Current order"
                    :class="[
                        'min-w-0',
                        focusView ? 'pos-checkout-panel' : '',
                        focusView
                            ? mobileCartOpen
                                ? 'fixed inset-x-0 bottom-0 z-40 flex max-h-[calc(100dvh-0.5rem)] flex-col overflow-hidden rounded-t-3xl border border-[var(--pos-border)] bg-[var(--pos-surface)] p-3 pb-[max(.75rem,env(safe-area-inset-bottom))] shadow-2xl md:static md:z-auto md:max-h-none md:rounded-2xl md:p-4 md:shadow-sm'
                                : 'hidden md:flex md:min-h-0 md:flex-col md:overflow-hidden md:rounded-2xl md:border md:border-[var(--pos-border)] md:bg-[var(--pos-surface)] md:p-4 md:shadow-sm'
                            : 'space-y-4 rounded-2xl border border-[var(--pos-border)] bg-[var(--pos-surface)] p-4 shadow-sm xl:sticky xl:top-4 md:p-5',
                    ]"
                >
                    <div :class="focusView ? 'pos-checkout-content pos-hidden-scrollbar flex min-h-0 min-w-0 flex-1 flex-col gap-3 overflow-x-hidden overflow-y-auto pr-1 md:pr-2' : 'space-y-4'">
                    <div class="flex shrink-0 items-start justify-between gap-2">
                    <div><h2 class="text-lg font-semibold">{{ isScanFirst ? 'Checkout' : 'Current order' }}</h2><p class="pos-checkout-subtitle text-sm text-muted-foreground">{{ state.cart.length }} line item{{ state.cart.length === 1 ? '' : 's' }}</p></div>
                        <div class="flex items-center gap-1">
                            <button v-if="focusView" type="button" class="min-h-12 rounded-lg px-3 text-sm font-medium underline md:hidden" @click="mobileCartOpen = false">Continue shopping</button>
                            <button v-if="state.cart.length" type="button" class="min-h-12 rounded-lg px-3 text-sm text-muted-foreground underline" @click="clearCartWithAudit">Clear cart</button>
                        </div>
                    </div>

                    <section v-if="hasLoyalty" class="pos-checkout-loyalty space-y-2 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] p-2 text-[var(--pos-text)]" aria-label="Customer loyalty">
                        <div v-if="selectedCustomer" class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="truncate text-sm font-semibold">{{ selectedCustomer.name }}</p>
                                    <p class="text-xs text-muted-foreground">{{ selectedCustomer.phone }}</p>
                                </div>
                                <button type="button" class="min-h-12 shrink-0 rounded-lg px-3 text-sm underline" @click="selectLoyaltyCustomer(null)">Change</button>
                            </div>
                            <div v-if="pointsMode" class="flex items-center justify-between gap-2 text-xs">
                                <span class="font-semibold">{{ selectedCustomer.points_balance ?? 0 }} points</span>
                                <span>Cart earns {{ loyaltyPointsEstimate }} · Redeem {{ loyaltyPointsRedeemable }}</span>
                            </div>
                            <div v-else class="flex items-center justify-between gap-2 text-xs">
                                <span class="font-semibold">{{ selectedCustomer.stamps_balance }} / {{ activeLoyaltyProgram?.stamps_required }} stamps</span>
                                <span>Cart earns {{ loyaltyStampsEstimate }}</span>
                            </div>
                            <div v-if="!pointsMode" class="h-2 overflow-hidden rounded-full bg-[var(--pos-secondary)]" role="progressbar" :aria-valuenow="selectedCustomer.stamps_balance" :aria-valuemin="0" :aria-valuemax="activeLoyaltyProgram?.stamps_required" :aria-label="`${selectedCustomer.stamps_balance} of ${activeLoyaltyProgram?.stamps_required} stamps`">
                                <div class="h-full rounded-full bg-[var(--pos-primary)] transition-all" :style="{ width: `${stampProgress}%` }"></div>
                            </div>
                            <button
                                v-if="pointsMode ? loyaltyPointsRedeemable > 0 : selectedCustomer.stamps_balance >= Number(activeLoyaltyProgram?.stamps_required ?? 0)"
                                type="button"
                                class="min-h-12 w-full rounded-lg border px-3 text-sm font-semibold transition-colors"
                                :class="state.loyaltyRedeem
                                    ? 'border-[var(--pos-primary)] bg-[var(--pos-primary)] text-primary-foreground'
                                    : 'border-[var(--pos-border)] bg-[var(--pos-surface)] text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]'"
                                :aria-pressed="state.loyaltyRedeem"
                                @click="toggleLoyaltyRedemption"
                            >
                                {{ state.loyaltyRedeem
                                    ? 'Reward selected · Tap to remove'
                                    : pointsMode
                                        ? `Redeem ${loyaltyPointsRedeemable} points · ${money(loyaltyPointsDiscountAvailable)}`
                                        : `Redeem ${activeLoyaltyProgram?.program_name}` }}
                            </button>
                            <label v-if="!pointsMode && state.loyaltyRedeem && activeLoyaltyProgram?.reward_type === 'free_item'" class="grid gap-1 text-sm">
                                Free item (up to {{ money(activeLoyaltyProgram.reward_value) }})
                                <select v-model="state.rewardItemKey" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-[var(--pos-text)]">
                                    <option :value="null">Choose a qualifying cart item</option>
                                    <option v-for="line in freeItemOptions" :key="line.key" :value="line.key">{{ line.product_name }} · {{ money(line.unit_price) }}</option>
                                </select>
                            </label>
                            <p v-if="state.loyaltyRedeem && loyaltyDiscountAmount" class="text-xs font-medium text-[var(--pos-primary)]">Reward discount · −{{ money(loyaltyDiscountAmount) }}</p>
                            <p v-if="!pointsMode && state.loyaltyRedeem && activeLoyaltyProgram?.reward_type === 'free_item' && !freeItemOptions.length" class="text-xs text-rose-800">Add a qualifying item priced at or below {{ money(activeLoyaltyProgram.reward_value) }} to redeem this reward.</p>
                        </div>
                        <template v-else>
                            <div class="flex gap-2">
                                <label class="min-w-0 flex-1">
                                    <span class="sr-only">Search loyalty members by name or mobile number</span>
                                    <input v-model="loyaltySearch" type="search" autocomplete="off" class="min-h-12 w-full min-w-0 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-bg)] px-3 text-sm text-[var(--pos-text)]" placeholder="Customer name or 09 mobile number">
                                </label>
                                <button type="button" class="min-h-12 shrink-0 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-sm font-semibold text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]" @click="showNewCustomerForm = true; customerFormError = ''">
                                    + New member
                                </button>
                            </div>
                            <div v-if="customerSearchResults.length" class="max-h-32 space-y-1 overflow-y-auto">
                                <button v-for="customer in customerSearchResults" :key="customer.phone" type="button" class="flex min-h-12 w-full items-center justify-between rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-left text-sm text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]" @click="selectLoyaltyCustomer(customer)">
                                    <span class="truncate">{{ customer.name }} · {{ customer.phone }}</span>
                                    <span class="shrink-0 text-xs">{{ pointsMode ? `${customer.points_balance ?? 0} points` : `${customer.stamps_balance} stamps` }}</span>
                                </button>
                            </div>
                            <p v-if="loyaltySearch.trim() && !customerSearchResults.length" class="text-xs text-muted-foreground">No matching member saved on this device. Use “New member” to register them.</p>
                        </template>
                    </section>

                    <section v-if="hasRestaurant" :class="focusView ? 'grid grid-cols-1 gap-2 rounded-lg border bg-muted/20 p-2' : 'grid gap-3 rounded-lg border bg-muted/20 p-3 sm:grid-cols-2'">
                        <label class="grid gap-1 text-sm">Order type
                            <select v-model="state.activeOrderType" class="min-h-12 rounded-lg border bg-background px-3">
                                <option value="dine_in">Dine in</option>
                                <option value="take_out">Take out</option>
                                <option value="delivery">Delivery</option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm">Table / tab identifier
                            <input v-model="state.activeTableLabel" maxlength="100" class="min-h-12 rounded-lg border bg-background px-3" placeholder="e.g. Table 4">
                        </label>
                    </section>

                    <div v-if="state.cart.length && (!isScanFirst || mobileCartOpen)" :class="focusView ? 'space-y-3' : 'max-h-[34vh] space-y-3 overflow-y-auto pr-1'">
                        <article v-for="line in state.cart" :key="line.key" class="grid grid-cols-[minmax(0,1fr)_auto] gap-2 border-b pb-3">
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-sm font-medium">{{ line.product_name }}{{ line.variant_name ? ` · ${line.variant_name}` : '' }}</p>
                                <p v-if="line.modifiers_json.length" class="truncate text-xs text-muted-foreground">{{ line.modifiers_json.map((modifier) => modifier.name).join(', ') }}</p>
                                <p class="text-xs text-muted-foreground">{{ money(line.unit_price) }} each</p>
                            </div>
                            <div class="flex items-center gap-1">
                                <button type="button" class="size-12 rounded-lg border text-lg" :aria-label="`Remove ${quantityStep} ${line.product_name}`" @click="changeQuantity(line, -quantityStep)">−</button>
                                <input :value="line.quantity" type="number" min="0.01" :step="hasWeightBulk ? '0.01' : '1'" :aria-label="`${line.product_name} quantity`" class="h-12 w-16 rounded-lg border bg-background text-center text-sm" @change="setQuantity(line, Number(($event.target as HTMLInputElement).value))">
                                <button type="button" class="size-12 rounded-lg border text-lg disabled:opacity-40" :aria-label="`Add ${quantityStep} ${line.product_name}`" :disabled="!state.settings?.allow_negative_stock && availableStock(line.product_id) < quantityStep" @click="changeQuantity(line, quantityStep)">+</button>
                            </div>
                            <p class="col-span-2 text-right text-sm font-semibold">{{ money(line.unit_price * line.quantity) }}</p>
                            <div v-if="hasWeightBulk" class="col-span-2 flex flex-wrap items-center gap-2">
                                <span class="text-xs text-muted-foreground">Quick quantity</span>
                                <button v-for="quantity in [0.25, 0.5, 1]" :key="quantity" type="button" class="min-h-10 rounded-lg border px-3 text-sm" @click="setQuantity(line, quantity)">{{ quantity }} {{ state.catalog.find(product => product.id === line.product_id)?.unit_name || 'kg' }}</button>
                            </div>
                            <label v-if="hasService" class="col-span-2 grid gap-1 text-sm">Assigned staff
                                <select v-model="line.assigned_staff_id" class="min-h-12 rounded-lg border bg-background px-3">
                                    <option :value="null">Unassigned</option>
                                    <option v-for="member in state.staff" :key="member.id" :value="member.id">{{ member.name }}</option>
                                </select>
                            </label>
                            <label v-if="hasService" class="col-span-2 grid gap-1 text-sm">Job ticket status
                                <select v-model="line.service_status" class="min-h-12 rounded-lg border bg-background px-3">
                                    <option value="pending">Pending</option>
                                    <option value="ready">Ready for pickup</option>
                                    <option value="claimed">Claimed</option>
                                </select>
                            </label>
                            <label v-if="hasService || hasRetail || hasCafe" class="col-span-2 grid gap-1 text-sm">{{ hasService ? 'Job / claim note' : hasRetail ? 'Serial / warranty note' : 'Drink / modifier note' }}
                                <input v-model="line.item_note" maxlength="1000" class="min-h-12 rounded-lg border bg-background px-3" placeholder="Optional">
                            </label>
                        </article>
                    </div>
                    <div v-else-if="!state.cart.length && (!isScanFirst || mobileCartOpen)" class="rounded-2xl border border-dashed border-[var(--pos-border)] bg-[var(--pos-bg)] p-6 text-center">
                        <p class="font-medium">Your cart is empty</p>
                        <p class="mt-1 text-sm text-muted-foreground">Choose a product to start an order.</p>
                    </div>

                    <button v-if="hasSpecialtyExpiry || hasRetail" type="button" class="min-h-12 w-full rounded-lg border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 text-sm font-semibold text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]" :class="seniorPwdDiscountActive ? 'border-[var(--pos-primary)] bg-[var(--pos-secondary)]' : ''" :aria-pressed="seniorPwdDiscountActive" @click="toggleSeniorPwdDiscount">
                        {{ seniorPwdDiscountActive ? 'Remove Senior / PWD discount' : `Apply Senior / PWD · 20% · ${money(seniorPwdDiscountEstimate)}` }}
                    </button>

                    <div :class="focusView ? 'pos-checkout-discount grid grid-cols-1 gap-3' : 'grid grid-cols-1 gap-3 sm:grid-cols-2'">
                        <label class="grid gap-1 text-sm">Discount (₱)
                            <input v-model.number="discountInput" type="number" min="0" :max="subtotal" step="0.01" class="min-h-12 w-full min-w-0 rounded-lg border bg-background px-3">
                        </label>
                        <label class="grid gap-1 text-sm">Reason (optional)
                            <input v-model="discountReason" maxlength="255" placeholder="e.g. Promo" class="min-h-12 w-full min-w-0 rounded-lg border bg-background px-3">
                        </label>
                    </div>

                    </div>

                    <div v-if="!isCompactTiles" :class="focusView ? 'pos-checkout-footer hidden shrink-0 space-y-2 border-t bg-[var(--pos-surface)] pt-3 md:mt-2 md:block' : 'space-y-3 border-t pt-3'">
                        <div class="pos-checkout-summary space-y-1 border-b pb-3 text-sm">
                            <div class="flex justify-between"><span>Subtotal</span><span class="tabular-nums">{{ money(subtotal) }}</span></div>
                            <div v-if="discountAmount" class="flex justify-between text-muted-foreground"><span>Discount</span><span class="tabular-nums">−{{ money(discountAmount) }}</span></div>
                            <div v-if="loyaltyDiscountAmount" class="flex justify-between text-[var(--pos-primary)]"><span>Loyalty reward</span><span class="tabular-nums">−{{ money(loyaltyDiscountAmount) }}</span></div>
                            <div class="flex justify-between pt-1 text-xl font-extrabold"><span>Total due</span><span class="pos-checkout-total tabular-nums">{{ money(grandTotal) }}</span></div>
                        </div>
                        <div v-if="focusView" class="grid grid-cols-2 gap-2 sm:grid-cols-4" role="group" aria-label="Payment method">
                            <button v-for="method in configuredPayments" :key="method" type="button" class="min-h-12 rounded-lg border px-2 text-sm font-semibold" :class="paymentMethod === method ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'" :aria-pressed="paymentMethod === method" @click="paymentMethod = method">
                                {{ method === 'bank_transfer' ? 'Bank transfer' : method.toUpperCase() }}
                            </button>
                        </div>
                        <label v-if="!focusView" class="grid gap-1 text-sm">Payment method
                            <select v-if="!focusView" v-model="paymentMethod" class="min-h-12 rounded-lg border bg-background px-3" :disabled="!configuredPayments.length">
                                <option v-for="method in configuredPayments" :key="method" :value="method">{{ method === 'bank_transfer' ? 'Bank transfer' : method.toUpperCase() }}</option>
                            </select>
                        </label>
                        <template v-if="paymentMethod === 'cash'">
                            <div :class="focusView ? 'grid min-w-0 grid-cols-2 items-end gap-2' : 'space-y-3'">
                                <label class="grid min-w-0 gap-1 text-sm">Cash received
                                    <input v-model.number="cashTendered" type="number" min="0" step="0.01" inputmode="decimal" class="pos-checkout-cash-input min-h-12 w-full min-w-0 rounded-lg border bg-background px-3 text-lg font-semibold" aria-label="Cash received in Philippine pesos">
                                </label>
                                <div v-if="focusView" class="pos-checkout-change min-w-0 overflow-hidden rounded-xl p-2 text-center" :class="cashShort ? 'bg-rose-50 text-rose-900' : 'bg-emerald-50 text-emerald-950'">
                                    <p class="text-xs font-medium uppercase tracking-wide">{{ cashShort ? 'Still needed' : 'Change due' }}</p>
                                    <p class="pos-checkout-change-value mt-1 text-2xl font-bold tabular-nums">{{ money(cashShort || changeDue) }}</p>
                                </div>
                            </div>
                            <div class="pos-checkout-denominations grid grid-cols-4 gap-2">
                                <button v-for="bill in [20, 50, 100, 200, 500, 1000]" :key="bill" type="button" class="min-h-12 rounded-lg border text-sm font-medium hover:bg-muted" @click="cashTendered = bill">₱{{ bill }}</button>
                                <button type="button" class="min-h-12 rounded-lg border text-sm font-medium hover:bg-muted" @click="cashTendered = grandTotal">Exact</button>
                            </div>
                            <div v-if="!focusView" class="rounded-xl p-4 text-center" :class="cashShort ? 'bg-rose-50 text-rose-900' : 'bg-emerald-50 text-emerald-950'">
                                <p class="text-xs font-medium uppercase tracking-wide">{{ cashShort ? 'Still needed' : 'Change due' }}</p>
                                <p class="mt-1 text-3xl font-bold">{{ money(cashShort || changeDue) }}</p>
                            </div>
                        </template>
                        <label v-else class="grid gap-1 text-sm">Reference number (optional)
                            <input v-model="referenceNumber" maxlength="255" class="min-h-12 rounded-lg border bg-background px-3" placeholder="Enter payment reference">
                        </label>

                        <p v-if="checkoutError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ checkoutError }}</p>
                        <div class="pos-checkout-actions grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-3 text-sm font-semibold text-[var(--pos-text)] transition hover:bg-[var(--pos-secondary)] disabled:opacity-50" :disabled="!state.cart.length" @click="parkOrder">{{ hasRestaurant ? 'Save as open tab' : 'Park order' }}</button>
                            <button type="button" class="min-h-12 rounded-lg bg-[var(--pos-primary)] px-3 text-base font-bold text-white shadow-sm transition hover:opacity-90 focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)] focus-visible:ring-offset-2 focus-visible:ring-offset-[var(--pos-surface)] disabled:cursor-not-allowed disabled:opacity-50" :disabled="!canCheckout || checkoutBusy" title="Keyboard shortcut: Ctrl+Enter" @click="checkout">Complete sale</button>
                        </div>
                        <p v-if="!currentShift" class="pos-checkout-shortcut text-center text-xs text-muted-foreground">Open a shift to enable checkout. Press Ctrl+Enter for quick checkout.</p>
                        <p v-else class="pos-checkout-shortcut text-center text-xs text-muted-foreground">Press Ctrl+Enter to complete this sale · Changes save to this device first.</p>
                    </div>
                    <div v-if="isCompactTiles" class="pos-checkout-footer hidden shrink-0 space-y-2 border-t border-[var(--pos-border)] bg-[var(--pos-surface)] pt-3 md:mt-2 md:block">
                        <div class="pos-checkout-summary space-y-1 border-b border-[var(--pos-border)] pb-2 text-sm">
                            <div class="flex justify-between"><span>Subtotal</span><span class="tabular-nums">{{ money(subtotal) }}</span></div>
                            <div v-if="totalDiscountAmount" class="flex justify-between text-[var(--pos-muted)]"><span>Discounts</span><span class="tabular-nums">−{{ money(totalDiscountAmount) }}</span></div>
                            <div class="flex justify-between pt-1 text-lg font-extrabold"><span>Total due</span><span class="pos-checkout-total tabular-nums">{{ money(grandTotal) }}</span></div>
                        </div>
                        <p class="text-center text-xs text-[var(--pos-muted)]">Payment options appear at checkout.</p>
                        <div class="pos-checkout-actions grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-3 text-sm font-semibold text-[var(--pos-text)] transition hover:bg-[var(--pos-secondary)] disabled:opacity-50" :disabled="!state.cart.length" @click="parkOrder">{{ hasRestaurant ? 'Save tab' : 'Park order' }}</button>
                            <button type="button" class="min-h-12 rounded-lg bg-[var(--pos-primary)] px-3 text-sm font-bold text-white shadow-sm transition hover:opacity-90 focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)] disabled:opacity-50" :disabled="!state.cart.length || checkoutBusy" @click="openMobileCheckout">Checkout</button>
                        </div>
                    </div>
                    <div v-if="focusView" class="grid shrink-0 grid-cols-2 gap-2 border-t border-[var(--pos-border)] pt-3 md:hidden">
                        <button type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] px-3 text-sm font-semibold text-[var(--pos-text)] transition hover:bg-[var(--pos-secondary)] disabled:opacity-50" :disabled="!state.cart.length" @click="parkOrder">{{ hasRestaurant ? 'Save tab' : 'Park order' }}</button>
                        <button type="button" class="min-h-12 rounded-xl bg-[var(--pos-primary)] px-3 text-sm font-bold text-white shadow-sm transition hover:opacity-90 focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)] disabled:opacity-50" :disabled="!state.cart.length || checkoutBusy" @click="openMobileCheckout">Checkout · {{ money(grandTotal) }}</button>
                    </div>
                </aside>
            </div>

            <div v-if="focusView && !mobileCartOpen && !mobileCheckoutOpen" class="fixed inset-x-0 bottom-0 z-30 border-t border-[var(--pos-border)] bg-[var(--pos-surface)] px-3 pt-2 shadow-[0_-8px_24px_rgba(15,23,42,0.12)] pb-[max(.5rem,env(safe-area-inset-bottom))] md:hidden" role="region" aria-label="Cart total and actions">
                <div class="mx-auto flex max-w-2xl items-center justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs text-[var(--pos-muted)]">{{ state.cart.length }} item{{ state.cart.length === 1 ? '' : 's' }}</p>
                        <p class="truncate text-lg font-extrabold tabular-nums text-[var(--pos-primary)]">{{ money(grandTotal) }}</p>
                    </div>
                    <button type="button" class="min-h-12 min-w-36 rounded-xl bg-[var(--pos-primary)] px-5 font-bold text-white shadow-sm transition hover:opacity-90 focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)] focus-visible:ring-offset-2 focus-visible:ring-offset-[var(--pos-surface)] disabled:opacity-50" :disabled="!state.cart.length" @click="mobileCartOpen = true">
                        View Cart
                    </button>
                </div>
            </div>

            <PosProductCustomization
                :open="Boolean(customizingProduct)"
                :product="customizingProduct"
                :quantity="customizationQuantity"
                :variant-id="customizationVariantId"
                :modifier-ids="customizationModifierIds"
                :allows-decimal="customizationAllowsDecimal"
                :service="hasService"
                :staff="state.staff"
                :assigned-staff-id="customizationStaffId"
                :unit-price="customizationUnitPrice"
                :error="customizationError"
                @close="closeProductCustomization"
                @confirm="confirmProductCustomization"
                @update:quantity="customizationQuantity = $event"
                @update:variant-id="customizationVariantId = $event"
                @update:modifier-ids="customizationModifierIds = $event"
                @update:assigned-staff-id="customizationStaffId = $event"
            />

            <div v-if="showNewCustomerForm" class="fixed inset-0 z-[90] flex items-end justify-center bg-slate-950/65 p-0 sm:items-center sm:p-4" @click.self="showNewCustomerForm = false">
                <section class="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-t-3xl border border-[var(--pos-border)] bg-[var(--pos-surface)] p-4 text-[var(--pos-text)] shadow-2xl sm:rounded-3xl sm:p-6" role="dialog" aria-modal="true" aria-labelledby="loyalty-customer-title">
                    <header class="flex items-start justify-between gap-3">
                        <div>
                            <h2 id="loyalty-customer-title" class="text-xl font-bold">Add loyalty member</h2>
                            <p class="mt-1 text-sm text-[var(--pos-muted)]">Registration is voluntary and not required for a regular purchase.</p>
                        </div>
                        <button type="button" class="min-h-12 min-w-12 rounded-xl border border-[var(--pos-border)]" aria-label="Close member registration" @click="showNewCustomerForm = false">×</button>
                    </header>
                    <form class="space-y-3" @submit.prevent="saveNewLoyaltyCustomer">
                        <label class="grid gap-1 text-sm font-medium">Name
                            <input v-model="newCustomerName" required maxlength="255" autocomplete="name" class="min-h-12 w-full min-w-0 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-bg)] px-3 text-[var(--pos-text)]">
                        </label>
                        <label class="grid gap-1 text-sm font-medium">Mobile number
                            <input v-model="newCustomerPhone" required type="tel" inputmode="numeric" pattern="09[0-9]{9}" maxlength="11" autocomplete="tel-national" placeholder="09XXXXXXXXX" class="min-h-12 w-full min-w-0 rounded-lg border border-[var(--pos-border)] bg-[var(--pos-bg)] px-3 text-[var(--pos-text)]">
                        </label>
                        <p class="text-xs text-[var(--pos-muted)]">Name and mobile number are used to maintain this store’s loyalty balance.</p>
                        <label class="flex min-h-12 items-start gap-2 text-sm">
                            <input v-model="newCustomerConsent" required type="checkbox" class="mt-0.5 size-4">
                            <span>The customer agrees to have these details recorded for the loyalty program.</span>
                        </label>
                        <p v-if="customerFormError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ customerFormError }}</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-3 font-semibold" @click="showNewCustomerForm = false">Cancel</button>
                            <button type="submit" class="min-h-12 rounded-lg bg-[var(--pos-primary)] px-3 font-semibold text-primary-foreground">Save and attach</button>
                        </div>
                    </form>
                </section>
            </div>

            <div v-if="itemLookupOpen" class="fixed inset-0 z-[80] flex items-end justify-center bg-slate-950/70 p-0 sm:items-center sm:p-4" @click.self="closeItemLookup">
                <section class="flex max-h-[94dvh] w-full max-w-5xl flex-col overflow-hidden rounded-t-3xl border border-[var(--pos-border)] bg-[var(--pos-surface)] text-[var(--pos-text)] shadow-2xl sm:rounded-3xl" role="dialog" aria-modal="true" aria-labelledby="item-lookup-title">
                    <header class="flex shrink-0 items-center justify-between gap-3 border-b border-[var(--pos-border)] p-4">
                        <div>
                            <h2 id="item-lookup-title" class="text-lg font-bold">Item lookup</h2>
                            <p class="text-sm text-[var(--pos-muted)]">Search or scan, then press Enter or Add. Add multiple items before closing.</p>
                        </div>
                        <button type="button" class="min-h-12 min-w-12 rounded-xl border border-[var(--pos-border)]" aria-label="Close item lookup" @click="closeItemLookup">×</button>
                    </header>
                    <div class="shrink-0 space-y-3 border-b border-[var(--pos-border)] p-4">
                        <input ref="lookupSearchInput" v-model="lookupSearch" type="search" autocomplete="off" class="min-h-12 w-full rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-4 text-base outline-none focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)]" placeholder="Product name, SKU, or barcode…" @keydown.enter.prevent="handleLookupEnter">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <nav class="flex min-w-0 flex-1 gap-2 overflow-x-auto" aria-label="Lookup categories">
                                <button v-for="category in categoriesForFilter" :key="category.id ?? 'lookup-all'" type="button" class="min-h-11 shrink-0 rounded-full border border-[var(--pos-border)] px-4 text-sm font-semibold focus-visible:ring-2 focus-visible:ring-[var(--pos-primary)]" :class="category.id === null
                                    ? lookupCategory === null ? 'border-[var(--pos-primary)] bg-[var(--pos-primary)] text-white shadow-sm' : 'text-[var(--pos-text)] hover:bg-[var(--pos-secondary)]'
                                    : lookupCategory === category.id ? 'shadow-sm ring-1 ring-inset ring-[var(--pos-primary)]' : 'hover:brightness-95'" :style="categoryFilterStyle(category)" @click="lookupCategory = category.id">
                                    {{ category.name }}
                                </button>
                            </nav>
                            <label class="flex min-h-11 shrink-0 items-center gap-2 rounded-lg border border-[var(--pos-border)] px-3 text-sm font-semibold">
                                <input type="checkbox" class="size-5 rounded border-[var(--pos-border)]" :checked="showPhotos" aria-label="Show product photos" @change="setShowPhotos(($event.target as HTMLInputElement).checked)">
                                Show photos
                            </label>
                        </div>
                    </div>
                    <div class="min-h-0 flex-1 overflow-y-auto p-4">
                        <div v-if="lookupFilteredProducts.length" class="pos-item-lookup-grid">
                            <PosProductCard
                                v-for="product in lookupFilteredProducts"
                                :key="product.id"
                                :product="product"
                                :display-price="productPrice(product) + selectedModifierList(product).reduce((sum, modifier) => sum + Number(modifier.additional_price), 0)"
                                :available-stock="availableStock(product.id)"
                                :category-name="state.categories.find((category) => category.id === product.category_id)?.name"
                                :category-color="state.categories.find((category) => category.id === product.category_id)?.color"
                                :has-specialty-expiry="hasSpecialtyExpiry"
                                :has-options="productNeedsCustomization(product)"
                                compact
                                :show-photo="showPhotos"
                                @add="addLookupProduct(product)"
                            />
                        </div>
                        <p v-else class="rounded-xl border border-dashed border-[var(--pos-border)] p-8 text-center text-sm text-[var(--pos-muted)]">
                            {{ state.catalog.length ? 'No matching items. Try another name, SKU, barcode, or category.' : 'No products are available in this catalog.' }}
                        </p>
                    </div>
                    <footer class="flex shrink-0 justify-end border-t border-[var(--pos-border)] p-3">
                        <button type="button" class="min-h-12 rounded-xl bg-[var(--pos-primary)] px-6 font-bold text-white" @click="closeItemLookup">Done</button>
                    </footer>
                </section>
            </div>

            <div v-if="recentSalesOpen" class="fixed inset-0 z-[85] flex items-end justify-center bg-slate-950/60 p-0 sm:items-center sm:p-4" @click.self="recentSalesOpen = false">
                <section class="flex max-h-[90dvh] w-full max-w-2xl flex-col overflow-hidden rounded-t-3xl bg-[var(--pos-surface)] text-[var(--pos-text)] shadow-2xl sm:rounded-3xl" role="dialog" aria-modal="true" aria-labelledby="recent-sales-title">
                    <header class="flex items-center justify-between gap-3 border-b border-[var(--pos-border)] p-4">
                        <div>
                            <h2 id="recent-sales-title" class="text-lg font-bold">Recent sales · Receipt reprint</h2>
                            <p class="text-sm text-[var(--pos-muted)]">Sales saved on this device</p>
                        </div>
                        <button type="button" class="min-h-12 min-w-12 rounded-xl border border-[var(--pos-border)]" aria-label="Close recent sales" @click="recentSalesOpen = false">×</button>
                    </header>
                    <div class="min-h-0 flex-1 space-y-2 overflow-y-auto p-4">
                        <article v-for="sale in state.sales.slice(0, 30)" :key="sale.uuid" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--pos-border)] p-3">
                            <div class="min-w-0">
                                <p class="truncate font-semibold">{{ receiptDisplayNumber(sale) }} · {{ money(sale.grand_total) }}</p>
                                <p class="text-xs text-[var(--pos-muted)]">{{ new Date(sale.sold_at).toLocaleString('en-PH', { timeZone: 'Asia/Manila' }) }} · {{ sale.sale_items.length }} line items · {{ sale.status === 'voided' ? 'Voided' : sale.synced ? 'Synced' : 'Pending sync' }}</p>
                            </div>
                            <div class="flex gap-2">
                                <button type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] px-4 text-sm font-semibold hover:bg-[var(--pos-secondary)]" @click="openRecentSale(sale)">Reprint</button>
                                <button v-if="sale.status === 'completed' && sale.synced" type="button" class="min-h-12 rounded-xl border border-rose-300 px-4 text-sm font-semibold text-rose-800 hover:bg-rose-50" @click="beginSaleVoid(sale)">Void sale</button>
                            </div>
                        </article>
                        <p v-if="!state.sales.length" class="rounded-xl border border-dashed border-[var(--pos-border)] p-8 text-center text-sm text-[var(--pos-muted)]">No sales are stored on this device yet.</p>
                    </div>
                </section>
            </div>

            <div v-if="voidingSale" class="fixed inset-0 z-[95] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-3 sm:p-6">
                <section class="my-auto w-full max-w-lg space-y-4 rounded-2xl border bg-[var(--pos-surface)] p-5 text-[var(--pos-text)] shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="sale-void-title">
                    <header>
                        <h2 id="sale-void-title" class="text-xl font-bold text-rose-800">Void sale {{ receiptDisplayNumber(voidingSale) }}</h2>
                        <p class="mt-1 text-sm text-[var(--pos-muted)]">This records an audit event and cannot be undone. Sale total: {{ money(voidingSale.grand_total) }}.</p>
                    </header>
                    <label class="grid gap-1 text-sm font-semibold">Manager / Owner PIN
                        <input v-model="saleVoidPin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3" aria-label="Manager or Owner PIN">
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Void reason
                        <textarea v-model="saleVoidReason" required maxlength="1000" rows="3" class="rounded-lg border border-[var(--pos-border)] bg-transparent p-3" placeholder="Customer returned item, wrong transaction, or other reason"></textarea>
                    </label>
                    <label class="flex min-h-12 items-center gap-3 rounded-lg border border-[var(--pos-border)] px-3 text-sm font-medium">
                        <input v-model="restoreInventoryOnVoid" type="checkbox" class="size-5 rounded border-[var(--pos-border)]">
                        Restore items to inventory
                    </label>
                    <p class="text-xs text-[var(--pos-muted)]">Leave unchecked for spoiled, damaged, or prepared items that must not return to sellable stock.</p>
                    <p v-if="saleVoidError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ saleVoidError }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-4 font-semibold" :disabled="saleVoidBusy" @click="voidingSale = null">Cancel</button>
                        <button type="button" class="min-h-12 rounded-lg bg-rose-700 px-4 font-bold text-white disabled:opacity-50" :disabled="saleVoidBusy || !online" @click="submitSaleVoid">{{ saleVoidBusy ? 'Voiding…' : 'Confirm void' }}</button>
                    </div>
                </section>
            </div>

            <div v-if="cartVoidAction" class="fixed inset-0 z-[95] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-3 sm:p-6">
                <section class="my-auto w-full max-w-md space-y-4 rounded-2xl border bg-[var(--pos-surface)] p-5 text-[var(--pos-text)] shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="cart-void-title">
                    <header>
                        <h2 id="cart-void-title" class="text-xl font-bold">Authorize cart change</h2>
                        <p class="mt-1 text-sm text-[var(--pos-muted)]">
                            {{ cartVoidAction.action === 'clear_cart' ? `Clear ${cartVoidAction.lines.length} cart line${cartVoidAction.lines.length === 1 ? '' : 's'}?` : `Remove or reduce ${cartVoidAction.lines[0]?.line.product_name ?? 'this item'}?` }}
                        </p>
                    </header>
                    <label v-if="cartVoidRequiresPrompt() && !['tenant_admin', 'manager'].includes(userRole)" class="grid gap-1 text-sm font-semibold">Manager / Owner PIN
                        <input v-model="cartVoidPin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3">
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Reason
                        <input v-model="cartVoidReason" maxlength="1000" autocomplete="off" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3" placeholder="Customer changed mind, wrong scan, pricing error">
                    </label>
                    <p class="text-xs text-[var(--pos-muted)]">This action is added to the cart-void audit log. It will remain queued locally if the device is offline.</p>
                    <p v-if="cartVoidError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ cartVoidError }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-4 font-semibold" :disabled="cartVoidBusy" @click="cartVoidAction = null">Cancel</button>
                        <button type="button" class="min-h-12 rounded-lg bg-[var(--pos-primary)] px-4 font-bold text-white disabled:opacity-50" :disabled="cartVoidBusy" @click="submitCartVoid">{{ cartVoidBusy ? 'Saving…' : 'Confirm change' }}</button>
                    </div>
                </section>
            </div>

            <div v-if="quickRestockProduct" class="fixed inset-0 z-[94] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-3 sm:p-6">
                <section class="my-auto w-full max-w-md space-y-4 rounded-2xl border bg-[var(--pos-surface)] p-5 text-[var(--pos-text)] shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="quick-restock-title">
                    <header>
                        <h2 id="quick-restock-title" class="text-xl font-bold">Manager stock-in required</h2>
                        <p class="mt-1 text-sm text-[var(--pos-muted)]">{{ quickRestockProduct.name }} has {{ quickRestockProduct.stock_qty }} {{ quickRestockProduct.unit_name }} available. Record received stock to continue.</p>
                    </header>
                    <label class="grid gap-1 text-sm font-semibold">Manager / Owner PIN
                        <input v-model="quickRestockPin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" minlength="4" maxlength="6" autocomplete="new-password" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3">
                    </label>
                    <label class="grid gap-1 text-sm font-semibold">Quantity received
                        <input v-model.number="quickRestockQuantity" type="number" min="0.01" step="0.01" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3">
                    </label>
                    <template v-if="hasSpecialtyExpiry">
                        <label class="grid gap-1 text-sm font-semibold">Batch number
                            <input v-model="quickRestockBatch" maxlength="255" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3">
                        </label>
                        <label class="grid gap-1 text-sm font-semibold">Expiry date
                            <input v-model="quickRestockExpiry" type="date" class="min-h-12 rounded-lg border border-[var(--pos-border)] bg-transparent px-3">
                        </label>
                    </template>
                    <p v-if="quickRestockError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ quickRestockError }}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button type="button" class="min-h-12 rounded-lg border border-[var(--pos-border)] px-4 font-semibold" :disabled="quickRestockBusy" @click="quickRestockProduct = null">Cancel</button>
                        <button type="button" class="min-h-12 rounded-lg bg-[var(--pos-primary)] px-4 font-bold text-white disabled:opacity-50" :disabled="quickRestockBusy || !online" @click="submitQuickRestock">{{ quickRestockBusy ? 'Recording…' : 'Receive & add item' }}</button>
                    </div>
                </section>
            </div>

            <div v-if="mobileCheckoutOpen" class="fixed inset-0 z-[90] flex items-end justify-center bg-slate-950/65 p-0 sm:items-center sm:p-4" @click.self="closeMobileCheckout">
                <section class="flex max-h-[94dvh] w-full max-w-xl flex-col overflow-hidden rounded-t-3xl bg-[var(--pos-surface)] text-[var(--pos-text)] shadow-2xl sm:rounded-3xl" role="dialog" aria-modal="true" aria-labelledby="mobile-checkout-title">
                    <header class="flex items-center justify-between gap-3 border-b border-[var(--pos-border)] p-4">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-[var(--pos-muted)]">Order total</p>
                            <h2 id="mobile-checkout-title" class="text-2xl font-extrabold tabular-nums text-[var(--pos-primary)]">{{ money(grandTotal) }}</h2>
                        </div>
                        <button type="button" class="min-h-12 min-w-12 rounded-xl border border-[var(--pos-border)]" aria-label="Close checkout" @click="closeMobileCheckout">×</button>
                    </header>
                    <div class="min-h-0 flex-1 space-y-4 overflow-y-auto p-4">
                        <div class="grid grid-cols-2 gap-2 sm:grid-cols-4" role="group" aria-label="Payment method">
                            <button v-for="method in configuredPayments" :key="method" type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] px-2 text-sm font-semibold" :class="paymentMethod === method ? 'border-[var(--pos-primary)] bg-[var(--pos-primary)] text-white' : 'hover:bg-[var(--pos-secondary)]'" :aria-pressed="paymentMethod === method" @click="paymentMethod = method">
                                {{ method === 'bank_transfer' ? 'Bank transfer' : method.toUpperCase() }}
                            </button>
                        </div>

                        <template v-if="paymentMethod === 'cash'">
                            <label class="grid gap-2 text-sm font-semibold">
                                Cash received
                                <input v-model.number="cashTendered" type="number" min="0" step="0.01" inputmode="decimal" class="min-h-14 rounded-xl border border-[var(--pos-border)] bg-transparent px-4 text-2xl font-bold tabular-nums focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--pos-primary)]" aria-label="Cash received in Philippine pesos">
                            </label>
                            <div class="grid grid-cols-3 gap-2">
                                <button v-for="amount in [20, 50, 100, 500, 1000]" :key="amount" type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] text-sm font-semibold hover:bg-[var(--pos-secondary)]" @click="addCashDenomination(amount)">+ ₱{{ amount }}</button>
                                <button type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] text-sm font-semibold hover:bg-[var(--pos-secondary)]" @click="cashTendered = grandTotal">Exact amount</button>
                            </div>
                            <div class="rounded-xl p-3 text-center" :class="cashShort ? 'bg-rose-50 text-rose-900' : 'bg-emerald-50 text-emerald-950'">
                                <p class="text-xs font-semibold uppercase tracking-wide">{{ cashShort ? 'Still needed' : 'Change due' }}</p>
                                <p class="mt-1 text-2xl font-extrabold tabular-nums">{{ money(cashShort || changeDue) }}</p>
                            </div>
                        </template>
                        <label v-else class="grid gap-2 text-sm font-semibold">
                            Reference number
                            <input v-model="referenceNumber" maxlength="255" class="min-h-12 rounded-xl border border-[var(--pos-border)] bg-transparent px-3" placeholder="Payment reference (optional)">
                        </label>

                        <div v-if="!currentShift" class="rounded-xl bg-amber-50 p-3 text-sm text-amber-950">Open a cashier shift before completing checkout.</div>
                        <p v-if="checkoutError" class="rounded-xl bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ checkoutError }}</p>
                    </div>
                    <footer class="grid grid-cols-2 gap-2 border-t border-[var(--pos-border)] p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                        <button type="button" class="min-h-12 rounded-xl border border-[var(--pos-border)] px-3 font-semibold" @click="closeMobileCheckout">Back to cart</button>
                        <button type="button" class="min-h-12 rounded-xl bg-[var(--pos-primary)] px-3 font-bold text-white disabled:opacity-50" :disabled="!canCheckout || checkoutBusy" @click="checkout">{{ checkoutBusy ? 'Saving…' : 'Complete sale' }}</button>
                    </footer>
                </section>
            </div>
        </main>

        <div v-if="receiptSale" class="fixed inset-0 z-[60] flex items-center justify-center overflow-y-auto bg-slate-950/70 p-3 sm:p-6">
            <section class="my-auto flex max-h-[calc(100dvh-1.5rem)] w-full max-w-lg flex-col overflow-hidden rounded-2xl border bg-card shadow-2xl sm:max-h-[calc(100dvh-3rem)]" role="dialog" aria-modal="true" aria-labelledby="sale-receipt-title">
                <header class="receipt-actions flex shrink-0 items-center justify-between gap-3 border-b p-3 sm:p-4">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-emerald-700">{{ receiptIsReprint ? 'Receipt reprint' : 'Sale complete' }}</p>
                        <h2 id="sale-receipt-title" class="text-lg font-bold">Customer receipt</h2>
                    </div>
                    <button type="button" class="min-h-11 shrink-0 rounded-lg border px-3 text-sm font-medium" @click="receiptSale = null">Close</button>
                </header>
                <div class="min-h-0 flex-1 overflow-y-auto bg-slate-100 p-3 sm:p-4">
                    <CustomerReceipt
                        :sale="receiptSale"
                        :settings="state.settings"
                        :store-mode="state.settings?.store_mode"
                        :loyalty-customer="receiptCustomer"
                    />
                </div>
                <p v-if="receiptActionError" class="receipt-actions px-4 pt-3 text-sm text-destructive" role="alert">{{ receiptActionError }}</p>
                <footer class="receipt-actions grid shrink-0 grid-cols-1 gap-2 border-t p-3 sm:grid-cols-3 sm:p-4">
                    <button type="button" class="min-h-12 rounded-lg bg-primary px-3 text-sm font-semibold text-primary-foreground" @click="printCustomerReceipt">Print Receipt</button>
                    <button type="button" class="min-h-12 rounded-lg border px-3 text-sm font-semibold" @click="shareReceiptSummary">Copy / Share Receipt Summary</button>
                    <button type="button" class="min-h-12 rounded-lg border px-3 text-sm font-semibold" @click="receiptSale = null; receiptActionError = ''">New Sale</button>
                </footer>
            </section>
        </div>

        <div v-if="posLocked" class="fixed inset-0 z-[70] flex min-h-dvh items-center justify-center overflow-y-auto bg-slate-950/95 p-3 text-white sm:p-6">
            <section class="w-full max-w-md space-y-5 rounded-2xl border border-white/10 bg-slate-900 p-4 shadow-2xl sm:p-6" aria-labelledby="pos-lock-title">
                <header class="space-y-1 text-center">
                    <p class="text-sm text-slate-300">{{ state.settings?.store_name || 'CA-POS' }} · {{ archetypeName }}</p>
                    <h1 id="pos-lock-title" class="text-2xl font-bold">
                        {{ pinPurpose === 'start_day' ? (canReopenBusinessDay ? 'Business Day Closed — Reopen Required' : 'Store Closed — Start of Day Required') : pinPurpose === 'start' ? 'Start your shift' : 'POS is locked' }}
                    </h1>
                    <p class="text-sm text-slate-300">
                        {{ pinPurpose === 'start_day'
                            ? (isManager
                                ? (canReopenBusinessDay
                                    ? 'Today’s Z-Reading is finalized. A manager can reopen this same day without resetting its sales or receipt sequence.'
                                    : 'Verify an Admin or Manager PIN to open a fresh business day.')
                                : (canReopenBusinessDay
                                    ? 'A Tenant Admin or Manager must reopen today’s business day before checkout.'
                                    : 'A Tenant Admin or Manager must start the business day before checkout.'))
                            : pinPurpose === 'start' ? 'Verify your POS PIN to open the drawer and start selling.' : 'Enter a team member PIN to resume this shift.' }}
                    </p>
                </header>

                <template v-if="pinPurpose === 'start_day' && pinVerifiedUser">
                    <div class="rounded-xl bg-slate-800 p-4 text-center">
                        <p class="text-xs uppercase tracking-wide text-slate-300">Verified Admin or Manager</p>
                        <p class="mt-1 text-lg font-semibold">{{ pinVerifiedUser.name }}</p>
                        <p class="mt-1 text-sm text-slate-300">
                            {{ canReopenBusinessDay
                                ? 'Existing sales, the previous Z-Reading, and receipt numbering will be retained. The next Z-Reading gets a new number.'
                                : 'Today starts with ₱0.00 in sales and the next receipt will be #001.' }}
                        </p>
                    </div>
                    <label v-if="canReopenBusinessDay" class="grid gap-2 text-sm font-medium">
                        Reason for reopening
                        <textarea v-model.trim="reopenReason" required minlength="5" maxlength="500" rows="3" class="rounded-lg border border-slate-600 bg-slate-950 px-3 py-2 text-white" placeholder="Explain why this finalized day needs to be reopened"></textarea>
                    </label>
                    <button
                        type="button"
                        class="min-h-12 w-full rounded-lg bg-emerald-500 px-4 text-base font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                        :disabled="pinBusy || !online || (canReopenBusinessDay && reopenReason.trim().length < 5)"
                        @click="canReopenBusinessDay ? reopenBusinessDay() : startBusinessDay()"
                    >
                        {{ pinBusy ? (canReopenBusinessDay ? 'Reopening…' : 'Starting…') : (canReopenBusinessDay ? 'Reopen Business Day' : 'Start of Day') }}
                    </button>
                    <button type="button" class="min-h-11 w-full rounded-lg border border-slate-600 px-4 text-sm" @click="resetPinEntry('start_day')">Use another PIN</button>
                </template>
                <template v-else-if="pinPurpose === 'start_day' && !isManager">
                    <p class="rounded-xl bg-slate-800 p-4 text-center text-sm text-slate-200">
                        {{ canReopenBusinessDay
                            ? 'This terminal is locked until a Tenant Admin or Manager reopens today’s business day.'
                            : 'This terminal is locked until a Tenant Admin or Manager starts today’s business day.' }}
                    </p>
                </template>
                <template v-if="pinPurpose === 'start' && pinVerifiedUser">
                    <div class="rounded-xl bg-slate-800 p-4 text-center">
                        <p class="text-xs uppercase tracking-wide text-slate-300">Verified team member</p>
                        <p class="mt-1 text-lg font-semibold">{{ pinVerifiedUser.name }}</p>
                    </div>
                    <label class="grid gap-2 text-sm font-medium">Opening cash
                        <input v-model.number="openingCash" type="number" min="0" step="0.01" inputmode="decimal" class="min-h-12 rounded-lg border border-slate-600 bg-slate-950 px-3 text-lg text-white" aria-label="Opening cash in Philippine pesos">
                    </label>
                    <button type="button" class="min-h-12 w-full rounded-lg bg-emerald-500 px-4 text-base font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50" :disabled="!storageReady" @click="openShift">
                        {{ online ? 'Open shift' : 'Open shift offline' }}
                    </button>
                    <button type="button" class="min-h-11 w-full rounded-lg border border-slate-600 px-4 text-sm" @click="resetPinEntry('start')">Use another PIN</button>
                </template>

                <template v-else-if="pinPurpose !== 'start_day' || (isManager && !pinVerifiedUser)">
                    <div class="flex justify-center gap-3" aria-label="PIN entry">
                        <span v-for="index in 6" :key="index" class="size-4 rounded-full border-2 border-slate-400" :class="index <= pinEntry.length ? 'bg-emerald-400 border-emerald-400' : ''"></span>
                    </div>
                    <div v-if="pinCandidates.length > 1" class="grid gap-2" role="group" aria-label="Choose team member">
                        <button v-for="candidate in pinCandidates" :key="candidate.user.id" type="button" class="min-h-12 rounded-lg border border-slate-600 px-4 text-left hover:bg-slate-800" @click="selectPinCandidate(candidate)">
                            {{ candidate.user.name }} <span class="text-sm text-slate-300">· {{ candidate.user.role.replace('_', ' ') }}</span>
                        </button>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <button v-for="digit in ['1','2','3','4','5','6','7','8','9']" :key="digit" type="button" class="min-h-14 rounded-xl border border-slate-700 bg-slate-800 text-2xl font-semibold hover:bg-slate-700" @click="appendPinDigit(digit)">{{ digit }}</button>
                        <button type="button" class="min-h-14 rounded-xl border border-slate-700 text-sm font-semibold hover:bg-slate-800" @click="clearPinEntry">Clear</button>
                        <button type="button" class="min-h-14 rounded-xl border border-slate-700 bg-slate-800 text-2xl font-semibold hover:bg-slate-700" @click="appendPinDigit('0')">0</button>
                        <button type="button" class="min-h-14 rounded-xl border border-slate-700 text-sm font-semibold hover:bg-slate-800" aria-label="Backspace" @click="backspacePinEntry">⌫</button>
                    </div>
                    <button type="button" class="min-h-12 w-full rounded-lg bg-emerald-500 px-4 text-base font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50" :disabled="pinBusy || pinEntry.length < 4" @click="submitPin">
                        {{ pinBusy ? 'Checking PIN…' : 'Continue' }}
                    </button>
                    <p class="text-center text-xs text-slate-400">Use the keypad or type 0–9. Press Enter to continue and Backspace to correct.</p>
                </template>
                <div v-if="pinPurpose === 'start' && currentBusinessDay && !currentShift && isManager" class="space-y-2 rounded-xl border border-amber-300/30 bg-amber-300/10 p-3">
                    <p class="text-sm text-slate-200">No cashier shift is open. An authorized manager can close the business day here.</p>
                    <button type="button" class="min-h-12 w-full rounded-lg border border-amber-300/50 bg-amber-300 px-4 font-bold text-slate-950 hover:bg-amber-200 disabled:cursor-not-allowed disabled:opacity-60" :disabled="!online || pinBusy" @click="openZReadingPreview">
                        {{ online ? 'Run Z-Reading (End of Day)' : 'Reconnect to run Z-Reading' }}
                    </button>
                </div>
                <p v-if="pinError" class="rounded-lg border border-rose-400/40 bg-rose-950/60 p-3 text-center text-sm text-rose-200" role="alert">{{ pinError }}</p>
                <p v-if="!online" class="text-center text-xs text-amber-200">
                    {{ pinPurpose === 'start_day' ? (canReopenBusinessDay ? 'Reconnect to the store server before reopening the business day.' : 'Reconnect to the store server before starting a new business day.') : 'Offline mode · only PINs verified online on this device can unlock POS.' }}
                </p>
            </section>
        </div>

        <div v-if="endShiftModalOpen && currentShift" class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-slate-950/80 p-3 sm:p-6">
            <section class="my-auto w-full max-w-lg space-y-4 rounded-2xl border bg-card p-4 shadow-2xl sm:p-6" aria-labelledby="end-shift-title" role="dialog" aria-modal="true">
                <header>
                    <h2 id="end-shift-title" class="text-xl font-bold">End shift</h2>
                    <p class="text-sm text-muted-foreground">Verify a POS PIN and count the drawer. The terminal will lock after closing.</p>
                </header>
                <div class="grid grid-cols-2 gap-2 text-sm">
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">Cash sales</p><p class="font-semibold">{{ money(xReading?.totals.cash_sales ?? currentShift.total_cash_sales) }}</p></div>
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">GCash / Maya</p><p class="font-semibold">{{ money(xReading?.totals.gcash_sales ?? 0) }} / {{ money(xReading?.totals.maya_sales ?? 0) }}</p></div>
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">Discounts / loyalty</p><p class="font-semibold">{{ money(xReading?.totals.discounts ?? 0) }} / {{ money(xReading?.totals.loyalty_discounts ?? 0) }}</p></div>
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">Transactions</p><p class="font-semibold">{{ xReading?.totals.transactions_count ?? 0 }}</p></div>
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">Expected cash</p><p class="font-semibold">{{ money(xReading?.totals.expected_cash ?? localShiftExpected) }}</p></div>
                    <div class="rounded-lg bg-muted/50 p-3"><p class="text-muted-foreground">Variance preview</p><p class="font-semibold" :class="Number(closingCash) - Number(xReading?.totals.expected_cash ?? localShiftExpected) < 0 ? 'text-rose-700' : 'text-emerald-700'">{{ money(Number(closingCash) - Number(xReading?.totals.expected_cash ?? localShiftExpected)) }}</p></div>
                </div>
                <label class="grid gap-1 text-sm font-medium">Actual cash count
                    <input v-model.number="closingCash" type="number" min="0" step="0.01" inputmode="decimal" class="min-h-12 rounded-lg border bg-background px-3 text-lg" aria-label="Actual cash counted at end of shift">
                </label>
                <label v-if="isManager && currentBusinessDay?.status === 'open' && online" class="flex min-h-12 items-center gap-3 rounded-lg border border-primary/30 bg-primary/5 px-3 text-sm font-semibold">
                    <input v-model="endShiftAndRunZReading" type="checkbox" class="size-5 rounded border-input">
                    End Shift &amp; Run Z-Reading
                </label>
                <p v-else-if="isManager && currentBusinessDay?.status === 'open' && !online" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-950">
                    Z-Reading requires a connection. After closing the shift, reconnect and run it from the locked screen.
                </p>
                <div class="flex justify-center gap-2" aria-label="PIN entry">
                    <span v-for="index in 6" :key="index" class="size-3.5 rounded-full border-2 border-muted-foreground" :class="index <= pinEntry.length ? 'border-primary bg-primary' : ''"></span>
                </div>
                <button type="button" class="min-h-10 rounded-lg border px-3 text-sm font-medium hover:bg-muted" @click="printReading">Print X-Reading</button>
                <div v-if="pinCandidates.length > 1" class="grid gap-2" role="group" aria-label="Choose team member">
                    <button v-for="candidate in pinCandidates" :key="candidate.user.id" type="button" class="min-h-11 rounded-lg border px-3 text-left hover:bg-muted" @click="selectPinCandidate(candidate)">{{ candidate.user.name }} · {{ candidate.user.role.replace('_', ' ') }}</button>
                </div>
                <div class="grid grid-cols-3 gap-2">
                    <button v-for="digit in ['1','2','3','4','5','6','7','8','9']" :key="digit" type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" @click="appendPinDigit(digit)">{{ digit }}</button>
                    <button type="button" class="min-h-11 rounded-lg border text-xs font-medium hover:bg-muted" @click="clearPinEntry">Clear</button>
                    <button type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" @click="appendPinDigit('0')">0</button>
                    <button type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" aria-label="Backspace" @click="backspacePinEntry">⌫</button>
                </div>
                <p v-if="!pinVerifiedUser" class="text-center text-xs text-muted-foreground">Enter your PIN, then confirm the shift close.</p>
                <p v-if="pinError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ pinError }}</p>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" class="min-h-12 rounded-lg border px-4 text-sm font-semibold" @click="cancelShiftEnd">Cancel</button>
                    <button type="button" class="min-h-12 rounded-lg bg-rose-700 px-4 text-sm font-bold text-white disabled:opacity-50" :disabled="!pinVerifiedUser || pinBusy" @click="closeShift">{{ endShiftAndRunZReading ? 'End Shift & Run Z-Reading' : 'Confirm end shift' }}</button>
                </div>
            </section>
        </div>

        <div v-if="xReadingModalOpen && xReading" class="fixed inset-0 z-[90] flex items-center justify-center overflow-y-auto bg-slate-950/80 p-3 sm:p-6">
            <section class="print-report my-auto w-full max-w-xl space-y-4 rounded-2xl border bg-card p-5 shadow-2xl sm:p-7" aria-labelledby="x-reading-title" role="dialog" aria-modal="true">
                <header class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">{{ state.settings?.store_name }}</p>
                        <h2 id="x-reading-title" class="text-2xl font-bold">Cashier X-Reading</h2>
                        <p class="text-sm text-muted-foreground">Shift opened {{ new Date(xReading.shift.opened_at).toLocaleString() }}</p>
                    </div>
                    <button type="button" class="min-h-11 rounded-lg border px-3 text-sm print:hidden" @click="xReadingModalOpen = false">Close</button>
                </header>
                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-muted-foreground">Opening float</dt><dd class="font-semibold">{{ money(xReading.totals.opening_float ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Cash sales</dt><dd class="font-semibold">{{ money(xReading.totals.cash_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">GCash</dt><dd class="font-semibold">{{ money(xReading.totals.gcash_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Maya</dt><dd class="font-semibold">{{ money(xReading.totals.maya_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Discounts</dt><dd class="font-semibold">{{ money(xReading.totals.discounts ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Loyalty discounts</dt><dd class="font-semibold">{{ money(xReading.totals.loyalty_discounts ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Gross / net sales</dt><dd class="font-semibold">{{ money(xReading.totals.gross_sales ?? 0) }} / {{ money(xReading.totals.net_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Voided sales</dt><dd class="font-semibold">{{ xReading.totals.voided_count ?? 0 }} · {{ money(xReading.totals.voided_sales_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Cancelled cart items</dt><dd class="font-semibold">{{ xReading.totals.cart_void_count ?? 0 }} · {{ money(xReading.totals.cart_void_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Taxable sales / VAT</dt><dd class="font-semibold">{{ money(xReading.totals.taxable_sales_total ?? 0) }} / {{ money(xReading.totals.vat_amount_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">VAT-exempt / zero-rated</dt><dd class="font-semibold">{{ money(xReading.totals.vat_exempt_sales_total ?? 0) }} / {{ money(xReading.totals.zero_rated_sales_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Senior / PWD discounts</dt><dd class="font-semibold">{{ money(xReading.totals.senior_pwd_discount_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Transactions</dt><dd class="font-semibold">{{ xReading.totals.transactions_count ?? 0 }}</dd></div>
                    <div><dt class="text-muted-foreground">Expected cash</dt><dd class="font-semibold">{{ money(xReading.totals.expected_cash ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Actual / variance</dt><dd class="font-semibold">{{ xReading.totals.actual_cash === null || xReading.totals.actual_cash === undefined ? 'Not counted' : `${money(xReading.totals.actual_cash)} / ${money(xReading.totals.variance ?? 0)}` }}</dd></div>
                </dl>
                <p class="text-xs text-muted-foreground">X-Reading is a live shift summary and does not close the shift or reset the business-day totals.</p>
                <button type="button" class="min-h-11 w-full rounded-lg border px-4 font-semibold hover:bg-muted print:hidden" @click="printReading">Print X-Reading</button>
            </section>
        </div>

        <div v-if="zReadingModalOpen && zReadingPreview" class="fixed inset-0 z-[80] flex items-center justify-center overflow-y-auto bg-slate-950/80 p-3 sm:p-6">
            <section class="my-auto w-full max-w-2xl space-y-4 rounded-2xl border bg-card p-4 shadow-2xl sm:p-6" aria-labelledby="z-reading-preview-title" role="dialog" aria-modal="true">
                <header>
                    <h2 id="z-reading-preview-title" class="text-xl font-bold">End of Day · Z-Reading Preview</h2>
                    <p class="text-sm text-muted-foreground">{{ zReadingPreview.business_day.business_date }} · Snapshot is final and will not delete sales history.</p>
                </header>
                <dl class="grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Gross sales</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.gross_sales ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Discounts</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.discounts_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Loyalty discounts</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.loyalty_discounts_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Net sales</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.net_sales ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Cash / expected</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.cash_total ?? 0) }} / {{ money(zReadingPreview.business_day.live_totals?.expected_cash_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">GCash / Maya</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.gcash_total ?? 0) }} / {{ money(zReadingPreview.business_day.live_totals?.maya_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Transactions / voids</dt><dd class="font-semibold">{{ zReadingPreview.business_day.live_totals?.transactions_count ?? 0 }} / {{ zReadingPreview.business_day.live_totals?.voided_count ?? 0 }}</dd></div>
                    <div class="rounded-lg bg-rose-50 p-3"><dt class="text-rose-800">Voided sales total</dt><dd class="font-semibold text-rose-900">{{ money(zReadingPreview.business_day.live_totals?.voided_sales_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-amber-50 p-3"><dt class="text-amber-900">Cancelled cart items</dt><dd class="font-semibold text-amber-950">{{ zReadingPreview.business_day.live_totals?.cart_void_count ?? 0 }} · {{ money(zReadingPreview.business_day.live_totals?.cart_void_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Taxable sales / VAT</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.taxable_sales_total ?? 0) }} / {{ money(zReadingPreview.business_day.live_totals?.vat_amount_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">VAT-exempt / zero-rated</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.vat_exempt_sales_total ?? 0) }} / {{ money(zReadingPreview.business_day.live_totals?.zero_rated_sales_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Senior / PWD discounts</dt><dd class="font-semibold">{{ money(zReadingPreview.business_day.live_totals?.senior_pwd_discount_total ?? 0) }}</dd></div>
                    <div class="rounded-lg bg-muted/50 p-3"><dt class="text-muted-foreground">Receipt range</dt><dd class="font-semibold">{{ zReadingPreview.business_day.live_totals?.first_receipt_no ?? '—' }} – {{ zReadingPreview.business_day.live_totals?.last_receipt_no ?? '—' }}</dd></div>
                </dl>
                <p class="rounded-lg p-3 text-sm" :class="zReadingPreview.can_close ? 'bg-emerald-50 text-emerald-900' : 'bg-amber-50 text-amber-950'">
                    {{ zReadingPreview.message }} Open shifts: {{ zReadingPreview.open_shifts_count }}.
                </p>
                <template v-if="zReadingPreview.can_close">
                    <p class="text-sm font-medium">Enter a Tenant Admin or Manager PIN to finalize.</p>
                    <div class="flex justify-center gap-2" aria-label="Manager PIN entry">
                        <span v-for="index in 6" :key="index" class="size-3.5 rounded-full border-2 border-muted-foreground" :class="index <= pinEntry.length ? 'border-primary bg-primary' : ''"></span>
                    </div>
                    <div v-if="pinCandidates.length > 1" class="grid gap-2 sm:grid-cols-2" role="group" aria-label="Choose manager">
                        <button v-for="candidate in pinCandidates" :key="candidate.user.id" type="button" class="min-h-11 rounded-lg border px-3 text-left hover:bg-muted" @click="selectPinCandidate(candidate)">{{ candidate.user.name }} · {{ candidate.user.role.replace('_', ' ') }}</button>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <button v-for="digit in ['1','2','3','4','5','6','7','8','9']" :key="digit" type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" @click="appendPinDigit(digit)">{{ digit }}</button>
                        <button type="button" class="min-h-11 rounded-lg border text-xs font-medium hover:bg-muted" @click="clearPinEntry">Clear</button>
                        <button type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" @click="appendPinDigit('0')">0</button>
                        <button type="button" class="min-h-11 rounded-lg border text-lg font-semibold hover:bg-muted" aria-label="Backspace" @click="backspacePinEntry">⌫</button>
                    </div>
                    <button v-if="!pinVerifiedUser && !pinCandidates.length" type="button" class="min-h-11 w-full rounded-lg border px-4 text-sm font-semibold hover:bg-muted disabled:cursor-not-allowed disabled:opacity-50" :disabled="pinBusy || pinEntry.length < 4" @click="submitPin">
                        {{ pinBusy ? 'Verifying PIN…' : 'Verify PIN' }}
                    </button>
                </template>
                <p v-if="pinVerifiedUser && pinPurpose === 'end_day'" class="text-sm font-semibold text-emerald-800">Verified: {{ pinVerifiedUser.name }}</p>
                <p v-if="pinError" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-900" role="alert">{{ pinError }}</p>
                <div class="grid grid-cols-2 gap-2">
                    <button type="button" class="min-h-12 rounded-lg border px-4 text-sm font-semibold" @click="zReadingModalOpen = false; resetPinEntry(currentShift ? 'unlock' : 'start')">Cancel</button>
                    <button type="button" class="min-h-12 rounded-lg bg-rose-700 px-4 text-sm font-bold text-white disabled:opacity-50" :disabled="!zReadingPreview.can_close || !pinVerifiedUser || pinBusy" @click="finalizeBusinessDay">{{ pinBusy ? 'Finalizing…' : 'Finalize Z-Reading' }}</button>
                </div>
            </section>
        </div>

        <div v-if="zReadingReportOpen && zReadingReport" class="fixed inset-0 z-[100] flex items-center justify-center overflow-y-auto bg-slate-950/80 p-3 sm:p-6">
            <section class="print-report my-auto w-full max-w-2xl space-y-4 rounded-2xl border bg-card p-5 shadow-2xl sm:p-7" aria-labelledby="z-reading-report-title" role="dialog" aria-modal="true">
                <header class="flex items-start justify-between gap-3">
                    <div>
                        <p class="text-xs uppercase tracking-wide text-muted-foreground">{{ state.settings?.store_name }}</p>
                        <h2 id="z-reading-report-title" class="text-2xl font-bold">Z-Reading #{{ String(zReadingReport.z_reading_number ?? 0).padStart(3, '0') }}</h2>
                        <p class="text-sm text-muted-foreground">Business day {{ zReadingReport.business_date }} · Closed {{ zReadingReport.closed_at }}</p>
                    </div>
                    <button type="button" class="min-h-11 rounded-lg border px-3 text-sm print:hidden" @click="zReadingReportOpen = false">Close</button>
                </header>
                <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
                    <div><dt class="text-muted-foreground">Opening float</dt><dd class="font-semibold">{{ money(zReadingReport.opening_float_total) }}</dd></div>
                    <div><dt class="text-muted-foreground">Gross sales</dt><dd class="font-semibold">{{ money(zReadingReport.gross_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Discounts</dt><dd class="font-semibold">{{ money(zReadingReport.discounts_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Loyalty discounts</dt><dd class="font-semibold">{{ money(zReadingReport.loyalty_discounts_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Net sales</dt><dd class="font-semibold">{{ money(zReadingReport.net_sales ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Cash / expected</dt><dd class="font-semibold">{{ money(zReadingReport.cash_total ?? 0) }} / {{ money(zReadingReport.expected_cash_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Counted / variance</dt><dd class="font-semibold">{{ money(zReadingReport.actual_cash_total ?? 0) }} / {{ money(zReadingReport.cash_variance_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">GCash / Maya</dt><dd class="font-semibold">{{ money(zReadingReport.gcash_total ?? 0) }} / {{ money(zReadingReport.maya_total ?? 0) }}</dd></div>
                    <div><dt class="text-muted-foreground">Transactions / voids</dt><dd class="font-semibold">{{ zReadingReport.transactions_count ?? 0 }} / {{ zReadingReport.voided_count ?? 0 }}</dd></div>
                    <div><dt class="text-muted-foreground">Cumulative grand total</dt><dd class="font-semibold">{{ money(zReadingReport.cumulative_grand_total ?? 0) }}</dd></div>
                </dl>
                <p class="text-xs text-muted-foreground">Receipt range: {{ zReadingReport.first_receipt_no ?? '—' }} – {{ zReadingReport.last_receipt_no ?? '—' }}</p>
                <button type="button" class="min-h-11 w-full rounded-lg border px-4 font-semibold hover:bg-muted print:hidden" @click="printReading">Print Z-Reading</button>
            </section>
        </div>
    </component>
</template>

<style>
@media print {
    body * {
        visibility: hidden !important;
    }

    .print-report,
    .print-report * {
        visibility: visible !important;
    }

    .print-report {
        position: fixed !important;
        inset: 0 !important;
        width: 100% !important;
        max-width: none !important;
        border: 0 !important;
        box-shadow: none !important;
        background: white !important;
        color: black !important;
    }
}
</style>
