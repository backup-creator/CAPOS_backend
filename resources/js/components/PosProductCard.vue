<script setup lang="ts">
import { computed, ref, watch } from 'vue';

type Product = {
    id: number;
    name: string;
    sku: string | null;
    barcode: string | null;
    image_path?: string | null;
    selling_price: string | number;
    wholesale_price?: string | number | null;
    stock_qty: string | number;
    unit_name: string;
    track_inventory: boolean;
    tax_category?: 'standard' | 'exempt' | 'zero_rated' | null;
    batch_number?: string | null;
    expiry_date?: string | null;
};

const props = defineProps<{
    product: Product;
    displayPrice: number;
    availableStock: number;
    categoryName?: string;
    categoryColor?: string | null;
    hasSpecialtyExpiry: boolean;
    hasOptions: boolean;
    allowNegativeStock?: boolean;
    compact?: boolean;
    showPhoto?: boolean;
}>();

const emit = defineEmits<{
    add: [];
}>();

const imageUrl = computed(() => {
    const path = props.product.image_path;
    if (!path) return null;
    return /^https?:\/\//.test(path) || path.startsWith('/') ? path : `/storage/${path}`;
});
const failedImageUrl = ref<string | null>(null);

watch(imageUrl, () => {
    failedImageUrl.value = null;
});

function handleImageError() {
    failedImageUrl.value = imageUrl.value;
}

const expiryWarning = computed(() => {
    if (!props.product.expiry_date) return false;
    const expiry = new Date(`${props.product.expiry_date}T23:59:59`);
    const daysRemaining = Math.ceil((expiry.getTime() - Date.now()) / 86400000);
    return daysRemaining <= 30;
});

const outOfStock = computed(() => props.product.track_inventory && props.availableStock <= 0);
const strictOutOfStock = computed(() => outOfStock.value && !props.allowNegativeStock);
const oversellAvailable = computed(() => outOfStock.value && props.allowNegativeStock);
</script>

<template>
    <article class="group flex min-w-0 flex-col overflow-hidden border border-[var(--pos-border)] bg-[var(--pos-surface)] shadow-sm transition duration-200 hover:-translate-y-0.5 hover:shadow-md" :class="compact ? 'rounded-xl' : 'rounded-2xl'">
        <div v-if="!compact || showPhoto" class="relative overflow-hidden bg-[var(--pos-bg)]" :class="compact ? (showPhoto ? 'h-32 sm:h-36' : 'h-20 sm:h-24') : 'aspect-[4/3]'">
            <img
                v-if="imageUrl && failedImageUrl !== imageUrl"
                :src="imageUrl"
                :alt="product.name"
                loading="lazy"
                class="h-full w-full object-contain p-1"
                @error="handleImageError"
            >
            <div v-else class="flex h-full flex-col items-center justify-center gap-1 text-[var(--pos-primary)]">
                <span class="text-4xl font-bold" aria-hidden="true">{{ product.name.charAt(0).toUpperCase() }}</span>
            </div>
            <span v-if="strictOutOfStock" class="pos-stock-badge pos-stock-badge--danger absolute left-2 top-2">Sold out</span>
            <span v-else-if="oversellAvailable" class="pos-stock-badge pos-stock-badge--warning absolute left-2 top-2">{{ availableStock < 0 ? `${availableStock} in stock` : '0 in stock' }} — Oversell</span>
            <span v-else-if="product.track_inventory && availableStock <= 5" class="pos-stock-badge pos-stock-badge--warning absolute left-2 top-2">Low stock</span>
            <span
                v-if="hasSpecialtyExpiry && expiryWarning"
                class="absolute right-2 top-2 rounded-full bg-[var(--pos-danger)] px-2.5 py-1 text-xs font-bold text-white"
            >Expiry soon</span>
        </div>

        <div class="flex flex-1 flex-col" :class="compact ? 'gap-1.5 p-2' : 'gap-2 p-3'">
            <div class="grid min-w-0 gap-1">
                <h2 class="line-clamp-2 min-h-10 text-sm font-semibold leading-5 text-[var(--pos-text)]" :class="compact ? '' : 'sm:text-base'">{{ product.name }}</h2>
                <span
                    v-if="categoryName"
                    class="inline-flex max-w-full items-center gap-1.5 justify-self-start rounded-full border px-2 py-0.5 text-[11px] font-semibold leading-4 text-[var(--pos-text)]"
                    :style="{ borderColor: categoryColor || 'var(--pos-category-fallback)' }"
                >
                    <span class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: categoryColor || 'var(--pos-category-fallback)' }" aria-hidden="true"></span>
                    <span class="truncate">{{ categoryName }}</span>
                </span>
                <p v-if="product.sku || product.barcode" class="truncate text-xs text-[var(--pos-muted)]">{{ product.sku || product.barcode }}</p>
            </div>

            <div class="flex min-h-6 flex-wrap items-center gap-1.5">
                <span v-if="compact && !showPhoto && strictOutOfStock" class="pos-stock-badge pos-stock-badge--danger">Sold out · Manager restock</span>
                <span v-else-if="compact && !showPhoto && oversellAvailable" class="pos-stock-badge pos-stock-badge--warning">{{ availableStock < 0 ? `${availableStock} in stock` : '0 in stock' }} · Oversell</span>
                <span v-if="product.track_inventory" class="pos-stock-badge pos-stock-badge--neutral">
                    {{ Number.isFinite(availableStock) ? availableStock : product.stock_qty }} {{ product.unit_name }} left
                </span>
                <span v-if="product.wholesale_price" class="rounded-md border border-[var(--pos-border)] px-2 py-1 text-xs font-medium text-[var(--pos-text)]">
                    Wholesale {{ Number(product.wholesale_price).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' }) }}
                </span>
                <span v-if="hasSpecialtyExpiry && product.batch_number" class="rounded-md bg-[var(--pos-secondary)] px-2 py-1 text-xs text-[var(--pos-text)]">
                    Batch {{ product.batch_number }}
                </span>
                <span v-if="hasSpecialtyExpiry && product.expiry_date" class="rounded-md bg-[var(--pos-secondary)] px-2 py-1 text-xs text-[var(--pos-text)]">
                    Expires {{ product.expiry_date }}
                </span>
            </div>

            <div class="mt-auto flex items-end justify-between gap-2">
                <p class="tabular-nums text-lg font-extrabold text-[var(--pos-primary)] sm:text-xl">
                    {{ displayPrice.toLocaleString('en-PH', { style: 'currency', currency: 'PHP', minimumFractionDigits: 2 }) }}
                </p>
                <button
                    type="button"
                    class="min-h-12 shrink-0 rounded-xl bg-[var(--pos-primary)] px-3 text-sm font-bold text-white shadow-sm transition hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--pos-primary)] disabled:cursor-not-allowed disabled:opacity-45"
                    @click="emit('add')"
                >
                    {{ strictOutOfStock ? 'Manager restock' : hasOptions ? 'Customize' : 'Add' }}
                </button>
            </div>
        </div>
        <div class="pos-product-card__category-accent" :class="{ 'pos-product-card__category-accent--compact': compact }" :style="{ backgroundColor: categoryColor || 'var(--pos-category-fallback)' }" aria-hidden="true"></div>
    </article>
</template>
