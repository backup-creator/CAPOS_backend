<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import UpgradePromptBanner, { type UpgradeViolation } from '@/components/UpgradePromptBanner.vue';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

type Category = { id: number; name: string; slug: string; sort_order: number; is_active: boolean; color: string };
type Variant = { id: number; product_id?: number; name: string; sku?: string | null; barcode?: string | null; cost_price?: string; selling_price: string; is_active?: boolean };
type Modifier = { id: number; name: string; additional_price: string; is_active: boolean; products?: Array<{ id: number }> };
type StoreOption = { store_uuid: string; name: string };
type ProductForm = {
    category_id: number | ''; name: string; sku: string; barcode: string; cost_price: number; selling_price: number;
    stock_qty: number; low_stock_threshold: number; unit_name: string; purchase_unit_name: string; units_per_purchase: number;
    has_variants: boolean; track_inventory: boolean; is_active: boolean; image: File | null; batch_number: string; expiry_date: string;
    tax_category: 'standard' | 'exempt' | 'zero_rated' | null;
};
type CategoryForm = { name: string; slug: string; sort_order: number; is_active: boolean; color: string };
type Product = {
    id: number; category_id: number | null; name: string; sku: string | null; barcode: string | null;
    image_path?: string | null;
    cost_price: string; selling_price: string; stock_qty: string; low_stock_threshold: string;
    unit_name: string; purchase_unit_name: string | null; units_per_purchase: string;
    has_variants: boolean; track_inventory: boolean; is_active: boolean; batch_number?: string | null; expiry_date?: string | null;
    tax_category: 'standard' | 'exempt' | 'zero_rated' | null;
    category: Category | null; variants: Variant[]; modifiers: Modifier[];
};

const props = defineProps<{ products: Product[]; categories: Category[]; modifiers: Modifier[]; stores: StoreOption[]; selectedStoreUuid: string; storeMode: string; enabledModules: string[]; vatRegistered: boolean }>();
const defaultCategoryColor = '#64748b';
function createCategoryFormDefaults(): CategoryForm {
    return { name: '', slug: '', sort_order: 0, is_active: true, color: defaultCategoryColor };
}
const page = usePage<{ flash?: { upgradePrompt?: UpgradeViolation | null; categoryNotice?: string | null } }>();
const upgradeViolation = computed(() => page.props.flash?.upgradePrompt ?? null);
const categoryRouteNotice = computed(() => page.props.flash?.categoryNotice ?? '');
const hasExpiry = computed(() => props.enabledModules.includes('specialty_expiry'));
const hasCafe = computed(() => props.enabledModules.includes('cafe'));
const unitHint = computed(() => props.enabledModules.includes('weight_bulk')
    ? 'kg or L'
    : props.enabledModules.includes('service') ? 'service or session' : 'pcs');
function createProductFormDefaults(): ProductForm {
    return {
        category_id: '', name: '', sku: '', barcode: '', cost_price: 0, selling_price: 0,
        stock_qty: 0, low_stock_threshold: 5,
        unit_name: props.enabledModules.includes('weight_bulk') ? 'kg' : props.enabledModules.includes('service') ? 'service' : 'pcs',
        purchase_unit_name: '', units_per_purchase: 1, has_variants: false, track_inventory: !props.enabledModules.includes('service'),
        is_active: true, image: null, batch_number: '', expiry_date: '', tax_category: null,
    };
}
const productForm = useForm<ProductForm>(createProductFormDefaults());
const hasProductDetailErrors = computed(() => Object.keys(productForm.errors).some((field) => (
    !['name', 'category_id', 'selling_price', 'stock_qty'].includes(field)
)));
const categoryForm = useForm<CategoryForm>(createCategoryFormDefaults());
const variantForm = useForm<{ product_id: number | ''; name: string; sku: string; barcode: string; cost_price: number; selling_price: number; is_active: boolean }>({ product_id: '', name: '', sku: '', barcode: '', cost_price: 0, selling_price: 0, is_active: true });
const modifierForm = useForm<{ name: string; additional_price: number; product_ids: number[]; is_active: boolean }>({ name: '', additional_price: 0, product_ids: [], is_active: true });
const editingProduct = ref<number | null>(null);
const editingCategory = ref<number | null>(null);
const categorySaveNotice = ref('');
const editingVariant = ref<number | null>(null);
const editingModifier = ref<number | null>(null);
const selectedImagePreviewUrl = ref<string | null>(null);
const failedProductImageIds = ref(new Set<number>());
const productSettingsOpen = ref(false);

function productImageUrl(path: string | null | undefined): string | null {
    if (!path) return null;
    return /^https?:\/\//i.test(path) || path.startsWith('/') ? path : `/storage/${path}`;
}

const currentProductImageUrl = computed(() => productImageUrl(
    props.products.find((product) => product.id === editingProduct.value)?.image_path,
));
const productImagePreviewUrl = computed(() => selectedImagePreviewUrl.value ?? currentProductImageUrl.value);

function clearSelectedImagePreview() {
    if (selectedImagePreviewUrl.value?.startsWith('blob:')) {
        URL.revokeObjectURL(selectedImagePreviewUrl.value);
    }
    selectedImagePreviewUrl.value = null;
}

function resetProductForm() {
    clearSelectedImagePreview();
    productForm.defaults(createProductFormDefaults()).reset();
    productForm.clearErrors();
    productSettingsOpen.value = false;
}

function cancelProductEdit() {
    resetProductForm();
    editingProduct.value = null;
}

function updateProductSettingsOpen(event: Event) {
    if (event.currentTarget instanceof HTMLDetailsElement) {
        productSettingsOpen.value = event.currentTarget.open;
    }
}

function markProductImageFailed(productId: number) {
    failedProductImageIds.value = new Set([...failedProductImageIds.value, productId]);
}

function submitProduct() {
    const options = {
        forceFormData: true,
        onSuccess: () => {
            resetProductForm();
            editingProduct.value = null;
        },
    };
    if (editingProduct.value) {
        const productId = editingProduct.value;
        productForm.transform((data) => ({ ...data, _method: 'put' })).post(`/products/${productId}?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`, options);
    } else {
        productForm.transform((data) => data).post(`/products?store_uuid=${encodeURIComponent(props.selectedStoreUuid)}`, options);
    }
}
function selectStore(storeUuid: string) {
    router.get('/products', { store_uuid: storeUuid }, { preserveScroll: true, replace: true });
}
function editProduct(product: Product) {
    clearSelectedImagePreview();
    editingProduct.value = product.id;
    productForm.defaults({
        category_id: product.category_id ?? '', name: product.name, sku: product.sku ?? '', barcode: product.barcode ?? '',
        cost_price: Number(product.cost_price), selling_price: Number(product.selling_price), stock_qty: Number(product.stock_qty),
        low_stock_threshold: Number(product.low_stock_threshold), unit_name: product.unit_name,
        purchase_unit_name: product.purchase_unit_name ?? '', units_per_purchase: Number(product.units_per_purchase),
        has_variants: product.has_variants, track_inventory: product.track_inventory, is_active: product.is_active, image: null,
        batch_number: product.batch_number ?? '', expiry_date: product.expiry_date ?? '',
        tax_category: product.tax_category ?? null,
    }).reset();
    productForm.clearErrors();
    productSettingsOpen.value = false;
}
function editCategory(category: Category) {
    categorySaveNotice.value = '';
    categoryForm.clearErrors();
    editingCategory.value = category.id;
    categoryForm.defaults({
        name: category.name,
        slug: category.slug,
        sort_order: category.sort_order,
        is_active: category.is_active,
        color: category.color || defaultCategoryColor,
    }).reset();
}
function submitCategory() {
    const action = editingCategory.value ? 'updated' : 'created';
    categorySaveNotice.value = '';
    const options = {
        onSuccess: () => {
            categorySaveNotice.value = `Category ${action}.`;
            categoryForm.defaults(createCategoryFormDefaults()).reset();
            categoryForm.clearErrors();
            editingCategory.value = null;
        },
    };
    if (editingCategory.value) {
        categoryForm.put(`/categories/${editingCategory.value}`, options);
    } else {
        categoryForm.post('/categories', options);
    }
}
function remove(path: string) {
    if (window.confirm('Archive this record?')) router.delete(path);
}
function editVariant(variant: Variant & { product_id: number; sku?: string | null; barcode?: string | null; cost_price?: string; is_active?: boolean }) {
    editingVariant.value = variant.id;
    variantForm.defaults({
        product_id: variant.product_id, name: variant.name, sku: variant.sku || '', barcode: variant.barcode || '',
        cost_price: Number(variant.cost_price || 0), selling_price: Number(variant.selling_price),
        is_active: variant.is_active ?? true,
    }).reset();
}
function submitVariant() {
    const options = { onSuccess: () => { variantForm.reset(); editingVariant.value = null; } };
    if (editingVariant.value) {
        variantForm.put(`/variants/${editingVariant.value}`, options);
    } else {
        variantForm.post('/variants', options);
    }
}
function editModifier(modifier: Modifier) {
    editingModifier.value = modifier.id;
    modifierForm.defaults({
        name: modifier.name, additional_price: Number(modifier.additional_price),
        product_ids: modifier.products?.map((product) => product.id) || [], is_active: modifier.is_active,
    }).reset();
}
function submitModifier() {
    const options = { onSuccess: () => { modifierForm.reset(); editingModifier.value = null; } };
    if (editingModifier.value) {
        modifierForm.put(`/modifiers/${editingModifier.value}`, options);
    } else {
        modifierForm.post('/modifiers', options);
    }
}
function selectImage(event: Event) {
    const image = (event.target as HTMLInputElement).files?.[0] ?? null;
    clearSelectedImagePreview();
    productForm.image = image;
    productForm.clearErrors('image');
    selectedImagePreviewUrl.value = image ? URL.createObjectURL(image) : null;
}

onBeforeUnmount(clearSelectedImagePreview);
function focusProductForm() {
    document.getElementById('product-form')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>

<template>
    <Head title="Products & Catalog" />
    <AppLayout :breadcrumbs="[{ title: 'Products', href: '/products' }]">
        <main class="space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-3">
                <div><h1 class="text-2xl font-semibold">Products & catalog</h1><p class="text-sm text-muted-foreground">Manage products for your {{ storeMode.replace('_', ' ') }} workspace. Stock shown is for the selected branch.</p></div>
                <label v-if="stores.length > 1" class="grid gap-1 text-sm">Branch
                    <select :value="selectedStoreUuid" class="min-h-11 rounded-md border bg-background px-3" @change="selectStore(($event.target as HTMLSelectElement).value)">
                        <option v-for="store in stores" :key="store.store_uuid" :value="store.store_uuid">{{ store.name }}</option>
                    </select>
                </label>
            </header>
            <UpgradePromptBanner :violation="upgradeViolation" />

            <section class="grid gap-6 xl:grid-cols-3">
                <form id="product-form" class="space-y-4 rounded-xl border bg-card p-5 xl:col-span-2" @submit.prevent="submitProduct">
                    <div class="space-y-1">
                        <h2 class="font-semibold">{{ editingProduct ? 'Edit product' : 'Add a product' }}</h2>
                        <p class="text-sm text-muted-foreground">Enter the basics first. Fields marked <span class="font-semibold text-destructive">*</span> are required. Open More product settings to review prefilled stock defaults and optional details.</p>
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <label class="grid gap-1 text-sm lg:col-span-2">
                            <span>Product name <span class="font-semibold text-destructive">*</span></span>
                            <input v-model="productForm.name" required autocomplete="off" placeholder="e.g. Bottled water 500 ml" class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('name')">
                            <span v-if="productForm.errors.name" class="text-xs text-destructive">{{ productForm.errors.name }}</span>
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span>Category <span class="text-muted-foreground">(optional)</span></span>
                            <select v-model="productForm.category_id" class="min-h-11 rounded-md border bg-background px-3" @change="productForm.clearErrors('category_id')">
                                <option value="">Uncategorized</option>
                                <option v-for="category in categories" :key="category.id" :value="category.id">{{ category.name }}</option>
                            </select>
                            <span v-if="productForm.errors.category_id" class="text-xs text-destructive">{{ productForm.errors.category_id }}</span>
                        </label>
                        <label class="grid gap-1 text-sm">
                            <span>Selling price (₱) <span class="font-semibold text-destructive">*</span></span>
                            <input v-model.number="productForm.selling_price" type="number" min="0" step="0.01" required placeholder="0.00" class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('selling_price')">
                            <span v-if="productForm.errors.selling_price" class="text-xs text-destructive">{{ productForm.errors.selling_price }}</span>
                        </label>
                        <label v-if="productForm.track_inventory" class="grid gap-1 text-sm">
                            <span>Starting stock ({{ productForm.unit_name || unitHint }}) <span v-if="!editingProduct" class="font-semibold text-destructive">*</span></span>
                            <input v-model.number="productForm.stock_qty" type="number" min="0" step="0.01" :required="!editingProduct" :disabled="Boolean(editingProduct)" placeholder="0" class="min-h-11 rounded-md border bg-background px-3 disabled:opacity-60" @input="productForm.clearErrors('stock_qty')">
                            <span v-if="editingProduct" class="text-xs text-muted-foreground">Adjust existing stock from Inventory so the change is recorded.</span>
                            <span v-else class="text-xs text-muted-foreground">How many {{ productForm.unit_name || unitHint }} are on hand now?</span>
                            <span v-if="productForm.errors.stock_qty" class="text-xs text-destructive">{{ productForm.errors.stock_qty }}</span>
                        </label>
                        <div v-else class="flex items-center rounded-md border border-dashed bg-muted/40 p-3 text-sm text-muted-foreground">
                            Inventory tracking is off for this product. No starting stock is needed.
                        </div>
                    </div>
                    <details class="rounded-lg border p-3" :open="productSettingsOpen || hasProductDetailErrors" @toggle="updateProductSettingsOpen">
                        <summary class="min-h-11 cursor-pointer content-center font-medium">More product settings <span class="font-normal text-muted-foreground">(review defaults and optional details)</span></summary>
                        <p class="mb-3 text-xs text-muted-foreground">Current defaults: unit {{ productForm.unit_name }}, cost ₱0, low-stock alert {{ productForm.low_stock_threshold }}, and purchase size {{ productForm.units_per_purchase }}. Adjust them if your products differ.</p>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <label class="grid gap-1 text-sm">SKU <span class="text-xs text-muted-foreground">Optional internal code</span><input v-model="productForm.sku" placeholder="e.g. DRK-001" class="min-h-11 rounded-md border bg-background px-3"></label>
                            <label class="grid gap-1 text-sm">Barcode <span class="text-xs text-muted-foreground">Optional; for scanner lookup</span><input v-model="productForm.barcode" class="min-h-11 rounded-md border bg-background px-3"></label>
                            <label class="grid gap-1 text-sm">Unit name <span class="text-xs text-muted-foreground">e.g. {{ unitHint }}</span><input v-model="productForm.unit_name" required class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('unit_name')"><span v-if="productForm.errors.unit_name" class="text-xs text-destructive">{{ productForm.errors.unit_name }}</span></label>
                            <label class="grid gap-1 text-sm">Cost price (₱) <span class="text-xs text-muted-foreground">For profit tracking; leave 0 if unknown</span><input v-model.number="productForm.cost_price" type="number" min="0" step="0.01" required class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('cost_price')"><span v-if="productForm.errors.cost_price" class="text-xs text-destructive">{{ productForm.errors.cost_price }}</span></label>
                            <label class="grid gap-1 text-sm">Low-stock alert <span class="text-xs text-muted-foreground">Warn when stock reaches this amount</span><input v-model.number="productForm.low_stock_threshold" type="number" min="0" step="0.01" required class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('low_stock_threshold')"><span v-if="productForm.errors.low_stock_threshold" class="text-xs text-destructive">{{ productForm.errors.low_stock_threshold }}</span></label>
                            <label class="grid gap-1 text-sm">Purchase unit <span class="text-xs text-muted-foreground">Optional, e.g. case</span><input v-model="productForm.purchase_unit_name" placeholder="e.g. case" class="min-h-11 rounded-md border bg-background px-3"></label>
                            <label class="grid gap-1 text-sm">Units per purchase unit <span class="text-xs text-muted-foreground">Default: 1</span><input v-model.number="productForm.units_per_purchase" type="number" min="0.01" step="0.01" required class="min-h-11 rounded-md border bg-background px-3" @input="productForm.clearErrors('units_per_purchase')"><span v-if="productForm.errors.units_per_purchase" class="text-xs text-destructive">{{ productForm.errors.units_per_purchase }}</span></label>
                            <label class="grid gap-1 text-sm">Product image <span class="text-xs text-muted-foreground">Optional; square or portrait images work best</span><input type="file" accept="image/*" class="min-h-11 rounded-md border bg-background px-3 py-2" @change="selectImage"></label>
                            <div class="flex items-center gap-3 text-xs text-muted-foreground">
                                <img v-if="productImagePreviewUrl" :src="productImagePreviewUrl" :alt="`${productForm.name || 'Product'} image preview`" class="size-14 rounded-lg border bg-muted object-contain p-1">
                                <div v-else class="flex size-14 items-center justify-center rounded-lg border border-dashed bg-muted text-sm font-bold">
                                    {{ productForm.name.trim().charAt(0).toUpperCase() || '?' }}
                                </div>
                                <span>{{ selectedImagePreviewUrl ? 'Selected image preview' : productImagePreviewUrl ? 'Current product image' : 'No product image yet' }}</span>
                            </div>
                            <label class="grid gap-1 text-sm">Tax category
                                <select v-model="productForm.tax_category" class="min-h-11 rounded-md border bg-background px-3" @change="productForm.clearErrors('tax_category')">
                                    <option :value="null">Unclassified</option>
                                    <option value="standard">Standard-rated</option>
                                    <option value="exempt">VAT-exempt</option>
                                    <option value="zero_rated">Zero-rated</option>
                                </select>
                                <span v-if="vatRegistered" class="text-xs text-muted-foreground">Required before checkout in a VAT-registered store. Variants and modifiers inherit this category.</span>
                            </label>
                            <template v-if="hasExpiry">
                                <label class="grid gap-1 text-sm">Batch number<input v-model="productForm.batch_number" maxlength="255" class="min-h-11 rounded-md border bg-background px-3"></label>
                                <label class="grid gap-1 text-sm">Expiry date<input v-model="productForm.expiry_date" type="date" class="min-h-11 rounded-md border bg-background px-3"></label>
                            </template>
                        </div>
                        <div class="mt-4 flex flex-wrap gap-5 text-sm">
                            <label v-if="hasCafe" class="flex min-h-11 items-center gap-2"><input v-model="productForm.has_variants" type="checkbox"> Has variants</label>
                            <label class="flex min-h-11 items-center gap-2"><input v-model="productForm.track_inventory" type="checkbox"> Track inventory</label>
                            <label class="flex min-h-11 items-center gap-2"><input v-model="productForm.is_active" type="checkbox"> Active</label>
                        </div>
                    </details>
                    <p v-if="Object.keys(productForm.errors).length" role="alert" class="text-sm text-destructive">Some details need attention. Check the highlighted fields and expand More product settings if needed.</p>
                    <div class="flex flex-wrap gap-2">
                    <button class="min-h-11 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground disabled:cursor-wait disabled:opacity-60" :disabled="productForm.processing">{{ productForm.processing ? 'Saving product...' : editingProduct ? 'Save changes' : 'Add product' }}</button>
                    <button v-if="editingProduct" type="button" class="min-h-11 rounded-md border px-4 text-sm" @click="cancelProductEdit">Cancel</button>
                    </div>
                </form>

                <form class="space-y-3 rounded-xl border bg-card p-5" @submit.prevent="submitCategory">
                    <h2 class="font-semibold">{{ editingCategory ? 'Edit category' : 'Add category' }}</h2>
                    <p v-if="categoryRouteNotice" role="alert" aria-live="assertive" class="rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">{{ categoryRouteNotice }}</p>
                    <p v-if="categorySaveNotice" role="status" aria-live="polite" class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-100">{{ categorySaveNotice }}</p>
                    <div v-if="Object.keys(categoryForm.errors).length" role="alert" class="rounded-md border border-destructive/30 bg-destructive/5 p-3 text-sm text-destructive">
                        <p class="font-medium">Category could not be saved:</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            <li v-for="(message, field) in categoryForm.errors" :key="field">
                                <span class="font-medium">{{ field }}:</span> {{ message }}
                            </li>
                        </ul>
                    </div>
                    <label class="grid gap-1 text-sm">Name<input v-model="categoryForm.name" required class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Slug (optional)<input v-model="categoryForm.slug" class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Sort order<input v-model.number="categoryForm.sort_order" type="number" min="0" class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">
                        POS display color
                        <span class="flex items-center gap-3">
                            <input v-model="categoryForm.color" type="color" aria-label="POS display color" class="h-11 w-14 rounded-md border bg-background p-1">
                            <span class="font-mono text-xs text-muted-foreground">{{ categoryForm.color }}</span>
                        </span>
                    </label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="categoryForm.is_active" type="checkbox"> Active</label>
                    <button type="submit" class="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground disabled:cursor-wait disabled:opacity-60" :disabled="categoryForm.processing">{{ categoryForm.processing ? 'Saving category…' : 'Save category' }}</button>
                    <ul class="divide-y pt-2 text-sm"><li v-for="category in categories" :key="category.id" class="flex items-center justify-between py-2"><span class="flex items-center gap-2"><span class="size-3 rounded-full border border-border" :style="{ backgroundColor: category.color || defaultCategoryColor }" aria-hidden="true"></span>{{ category.name }}</span><span class="flex gap-3"><button type="button" class="underline" @click="editCategory(category)">Edit</button><button type="button" class="text-destructive underline" @click="remove(`/categories/${category.id}`)">Archive</button></span></li></ul>
                </form>
            </section>

            <section class="rounded-xl border bg-card p-5">
                <h2 class="mb-4 font-semibold">Catalog ({{ products.length }})</h2>
                <div v-if="!products.length" class="rounded-lg border border-dashed p-8 text-center">
                    <p class="font-medium">No products in your catalog yet.</p>
                    <p class="mt-1 text-sm text-muted-foreground">Add the first item so cashiers can start selling.</p>
                    <button type="button" class="mt-4 min-h-11 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground" @click="focusProductForm">Add your first product</button>
                </div>
                <div v-else class="overflow-x-auto">
                    <table class="w-full min-w-[820px] text-left text-sm">
                        <thead class="border-b text-muted-foreground"><tr><th class="py-2">Product</th><th>SKU / Barcode</th><th>Category</th><th>Price</th><th>Stock</th><th></th></tr></thead>
                        <tbody class="divide-y">
                            <tr v-for="product in products" :key="product.id" class="align-top">
                                <td class="py-3">
                                    <div class="flex items-start gap-3">
                                        <img
                                            v-if="productImageUrl(product.image_path) && !failedProductImageIds.has(product.id)"
                                            :src="productImageUrl(product.image_path) ?? undefined"
                                            :alt="`${product.name} product image`"
                                            loading="lazy"
                                            class="size-12 shrink-0 rounded-lg border bg-muted object-contain p-1"
                                            @error="markProductImageFailed(product.id)"
                                        >
                                        <div v-else class="flex size-12 shrink-0 items-center justify-center rounded-lg border border-dashed bg-muted text-sm font-bold text-muted-foreground" :aria-label="`${product.name} has no available image`">
                                            {{ product.name.trim().charAt(0).toUpperCase() || '?' }}
                                        </div>
                                        <div class="min-w-0">
                                            <strong>{{ product.name }}</strong>
                                            <div v-if="product.variants.length" class="mt-1 text-xs text-muted-foreground">Variants: {{ product.variants.map(item => `${item.name} ₱${item.selling_price}`).join(', ') }}</div>
                                            <div v-if="product.modifiers.length" class="text-xs text-muted-foreground">Add-ons: {{ product.modifiers.map(item => item.name).join(', ') }}</div>
                                        </div>
                                    </div>
                                </td>
                                <td>{{ product.sku || '—' }}<div class="text-xs text-muted-foreground">{{ product.barcode || '—' }}</div></td>
                                <td>{{ product.category?.name || '—' }}</td>
                                <td>₱{{ product.selling_price }}</td>
                                <td>{{ product.track_inventory ? `${product.stock_qty} ${product.unit_name}` : 'Not tracked' }}</td>
                                <td class="space-x-3 whitespace-nowrap"><button class="underline" @click="editProduct(product)">Edit</button><button class="text-destructive underline" @click="remove(`/products/${product.id}`)">Archive</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="hasCafe" class="grid gap-6 lg:grid-cols-2">
                <form class="space-y-3 rounded-xl border bg-card p-5" @submit.prevent="submitVariant">
                <h2 class="font-semibold">{{ editingVariant ? 'Edit product variant' : 'Add product variant' }}</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm sm:col-span-2">Product<select v-model="variantForm.product_id" required class="rounded-md border bg-background px-3 py-2"><option value="">Select product</option><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }}</option></select></label>
                        <label class="grid gap-1 text-sm">Name<input v-model="variantForm.name" required class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">SKU<input v-model="variantForm.sku" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Barcode<input v-model="variantForm.barcode" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Cost<input v-model.number="variantForm.cost_price" type="number" min="0" step="0.01" class="rounded-md border bg-background px-3 py-2"></label>
                        <label class="grid gap-1 text-sm">Price<input v-model.number="variantForm.selling_price" type="number" min="0" step="0.01" class="rounded-md border bg-background px-3 py-2"></label>
                    </div>
                    <label class="flex items-center gap-2 text-sm"><input v-model="variantForm.is_active" type="checkbox"> Active variant</label>
                    <div class="flex gap-2"><button class="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground">Save variant</button><button v-if="editingVariant" type="button" class="rounded-md border px-4 py-2 text-sm" @click="variantForm.reset(); editingVariant = null">Cancel</button></div>
                    <div v-for="product in products" :key="product.id" class="border-t pt-2 text-sm">
                        <p class="font-medium">{{ product.name }}</p>
                        <div v-for="variant in product.variants" :key="variant.id" class="flex justify-between py-1 text-muted-foreground">
                            <span>{{ variant.name }} · ₱{{ variant.selling_price }}</span>
                            <span class="space-x-3"><button type="button" class="underline" @click="editVariant({ ...variant, product_id: product.id })">Edit</button><button type="button" class="text-destructive underline" @click="remove(`/variants/${variant.id}`)">Delete</button></span>
                        </div>
                    </div>
                </form>
                <form class="space-y-3 rounded-xl border bg-card p-5" @submit.prevent="submitModifier">
                    <h2 class="font-semibold">{{ editingModifier ? 'Edit modifier / add-on' : 'Add modifier / add-on' }}</h2>
                    <label class="grid gap-1 text-sm">Name<input v-model="modifierForm.name" required class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Additional price<input v-model.number="modifierForm.additional_price" type="number" min="0" step="0.01" class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Available for products<select v-model="modifierForm.product_ids" multiple class="min-h-24 rounded-md border bg-background px-3 py-2"><option v-for="product in products" :key="product.id" :value="product.id">{{ product.name }}</option></select></label>
                    <label class="flex items-center gap-2 text-sm"><input v-model="modifierForm.is_active" type="checkbox"> Active modifier</label>
                    <div class="flex gap-2"><button class="rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground">Save modifier</button><button v-if="editingModifier" type="button" class="rounded-md border px-4 py-2 text-sm" @click="modifierForm.reset(); editingModifier = null">Cancel</button></div>
                    <ul class="divide-y text-sm"><li v-for="modifier in modifiers" :key="modifier.id" class="flex justify-between py-2">{{ modifier.name }} (+₱{{ modifier.additional_price }})<span class="space-x-3"><button type="button" class="underline" @click="editModifier(modifier)">Edit</button><button type="button" class="text-destructive underline" @click="remove(`/modifiers/${modifier.id}`)">Delete</button></span></li></ul>
                </form>
            </section>
        </main>
    </AppLayout>
</template>
