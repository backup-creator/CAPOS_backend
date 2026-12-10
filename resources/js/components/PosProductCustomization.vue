<script setup lang="ts">
type Modifier = { id: number; name: string; additional_price: string | number };
type Variant = { id: number; name: string; selling_price: string | number };
type Product = {
    name: string;
    unit_name: string;
    variants: Variant[];
    modifiers: Modifier[];
};
type Staff = { id: number; name: string };

const props = defineProps<{
    open: boolean;
    product: Product | null;
    quantity: number;
    variantId: number | null;
    modifierIds: number[];
    allowsDecimal: boolean;
    service: boolean;
    staff: Staff[];
    assignedStaffId: number | null;
    unitPrice: number;
    error: string;
}>();

const emit = defineEmits<{
    close: [];
    confirm: [];
    'update:quantity': [quantity: number];
    'update:variantId': [id: number | null];
    'update:modifierIds': [ids: number[]];
    'update:assignedStaffId': [id: number | null];
}>();

function toggleModifier(id: number) {
    emit(
        'update:modifierIds',
        props.modifierIds.includes(id)
            ? props.modifierIds.filter((selectedId) => selectedId !== id)
            : [...props.modifierIds, id],
    );
}
</script>

<template>
    <div v-if="open && product" class="fixed inset-0 z-[85] flex items-end justify-center bg-slate-950/60 p-0 sm:items-center sm:p-4" @click.self="emit('close')">
        <section
            class="flex max-h-[92dvh] w-full max-w-xl flex-col overflow-hidden rounded-t-3xl bg-[var(--pos-surface)] text-[var(--pos-text)] shadow-2xl sm:rounded-3xl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="product-customization-title"
        >
            <header class="flex items-center justify-between gap-3 border-b border-[var(--pos-border)] p-4 sm:p-5">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-wide text-[var(--pos-muted)]">Customize item</p>
                    <h2 id="product-customization-title" class="text-lg font-bold">{{ product.name }}</h2>
                </div>
                <button type="button" class="min-h-12 min-w-12 rounded-xl border border-[var(--pos-border)] text-lg" aria-label="Close customization" @click="emit('close')">×</button>
            </header>

            <div class="min-h-0 flex-1 space-y-5 overflow-y-auto p-4 sm:p-5">
                <p v-if="error" class="rounded-xl bg-rose-50 p-3 text-sm font-medium text-rose-900" role="alert">{{ error }}</p>
                <fieldset v-if="product.variants.length" class="grid gap-2">
                    <legend class="mb-2 text-sm font-semibold">Size / variant</legend>
                    <label v-for="variant in product.variants" :key="variant.id" class="flex min-h-12 cursor-pointer items-center justify-between gap-3 rounded-xl border border-[var(--pos-border)] px-3">
                        <span class="flex items-center gap-3">
                            <input
                                type="radio"
                                name="product-variant"
                                :checked="variantId === variant.id"
                                @change="emit('update:variantId', variant.id)"
                            >
                            <span class="font-medium">{{ variant.name }}</span>
                        </span>
                        <span class="tabular-nums font-semibold">{{ Number(variant.selling_price).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' }) }}</span>
                    </label>
                </fieldset>

                <fieldset v-if="product.modifiers.length" class="grid gap-2">
                    <legend class="mb-2 text-sm font-semibold">Add-ons</legend>
                    <label v-for="modifier in product.modifiers" :key="modifier.id" class="flex min-h-12 cursor-pointer items-center justify-between gap-3 rounded-xl border border-[var(--pos-border)] px-3">
                        <span class="flex items-center gap-3">
                            <input type="checkbox" :checked="modifierIds.includes(modifier.id)" @change="toggleModifier(modifier.id)">
                            <span class="font-medium">{{ modifier.name }}</span>
                        </span>
                        <span class="tabular-nums text-sm">+ {{ Number(modifier.additional_price).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' }) }}</span>
                    </label>
                </fieldset>

                <section v-if="allowsDecimal" class="space-y-3">
                    <label class="grid gap-2 text-sm font-semibold">
                        Quantity ({{ product.unit_name || 'kg' }})
                        <input
                            :value="quantity"
                            type="number"
                            min="0.01"
                            step="0.01"
                            inputmode="decimal"
                            class="min-h-12 rounded-xl border border-[var(--pos-border)] bg-transparent px-3 text-lg tabular-nums focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--pos-primary)]"
                            @input="emit('update:quantity', Number(($event.target as HTMLInputElement).value))"
                        >
                    </label>
                    <div class="grid grid-cols-3 gap-2">
                        <button
                            v-for="amount in [0.25, 0.5, 1.25]"
                            :key="amount"
                            type="button"
                            class="min-h-12 rounded-xl border border-[var(--pos-border)] font-semibold tabular-nums hover:bg-[var(--pos-secondary)]"
                            @click="emit('update:quantity', amount)"
                        >{{ amount }} {{ product.unit_name }}</button>
                    </div>
                </section>

                <label v-if="service" class="grid gap-2 text-sm font-semibold">
                    Assigned staff
                    <select
                        :value="assignedStaffId ?? ''"
                        class="min-h-12 rounded-xl border border-[var(--pos-border)] bg-[var(--pos-surface)] px-3"
                        @change="emit('update:assignedStaffId', ($event.target as HTMLSelectElement).value ? Number(($event.target as HTMLSelectElement).value) : null)"
                    >
                        <option value="">Unassigned</option>
                        <option v-for="member in staff" :key="member.id" :value="member.id">{{ member.name }}</option>
                    </select>
                </label>
            </div>

            <footer class="border-t border-[var(--pos-border)] p-4 pb-[max(1rem,env(safe-area-inset-bottom))] sm:p-5">
                <button type="button" class="min-h-12 w-full rounded-xl bg-[var(--pos-primary)] px-4 font-bold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2" @click="emit('confirm')">
                    Add {{ quantity }} × {{ Number((unitPrice * quantity).toFixed(2)).toLocaleString('en-PH', { style: 'currency', currency: 'PHP' }) }}
                </button>
            </footer>
        </section>
    </div>
</template>
