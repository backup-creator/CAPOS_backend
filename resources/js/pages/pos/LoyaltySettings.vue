<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

type Program = {
    is_enabled: boolean;
    program_name: string;
    stamps_required: number;
    reward_type: 'fixed_discount' | 'free_item';
    reward_value: string | number;
    qualifying_category_ids: number[] | null;
} | null;
type Category = { id: number; name: string };
type Member = {
    id: number;
    name: string;
    phone: string;
    stamps_balance: number;
    lifetime_stamps: number;
    total_visits: number;
    created_at: string;
};
type Paginator<T> = { data: T[]; links: Array<{ url: string | null; label: string; active: boolean }> };

const props = defineProps<{
    program: Program;
    enabled: boolean;
    canUseLoyalty: boolean;
    planName: string;
    categories: Category[];
    members: Paginator<Member>;
}>();
const paginationLabel = (label: string) => label.replace('&laquo;', '‹').replace('&raquo;', '›');

const form = useForm<{
    is_enabled: boolean;
    program_name: string;
    stamps_required: number;
    reward_type: 'fixed_discount' | 'free_item';
    reward_value: number;
    qualifying_category_ids: number[] | null;
}>({
    is_enabled: props.enabled,
    program_name: props.program?.program_name ?? 'Cafe Stamp Card',
    stamps_required: props.program?.stamps_required ?? 10,
    reward_type: props.program?.reward_type ?? 'fixed_discount',
    reward_value: Number(props.program?.reward_value ?? 120),
    qualifying_category_ids: props.program?.qualifying_category_ids ?? null,
});

function chooseAllCategories(enabled: boolean) {
    form.qualifying_category_ids = enabled ? null : [];
}
</script>

<template>
    <Head title="Cafe Loyalty" />
    <AppLayout :breadcrumbs="[{ title: 'Cafe Loyalty', href: '/loyalty' }]">
        <main class="mx-auto w-full max-w-5xl space-y-6 p-4 md:p-6">
            <header>
                <h1 class="text-2xl font-semibold">Cafe Loyalty</h1>
                <p class="mt-1 text-sm text-muted-foreground">Reward regulars with a simple digital stamp card. Members join voluntarily with their consent.</p>
            </header>

            <aside v-if="!canUseLoyalty" class="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-5 text-amber-950">
                <h2 class="font-semibold">Upgrade to unlock Cafe Loyalty</h2>
                <p class="text-sm">Digital stamp cards are included with Standard and Premium. Your current plan is {{ planName }}; member records remain safely stored while the feature is unavailable.</p>
                <Link href="/billing" class="inline-flex min-h-11 items-center rounded-lg bg-amber-900 px-4 text-sm font-semibold text-white">View plans</Link>
            </aside>

            <form class="space-y-6 rounded-xl border bg-card p-5 md:p-7" @submit.prevent="form.post('/loyalty', { preserveScroll: true })">
                <fieldset :disabled="!canUseLoyalty" class="space-y-6 disabled:opacity-60">
                    <label class="flex min-h-12 items-center gap-3 rounded-lg border p-3">
                        <input v-model="form.is_enabled" type="checkbox" class="size-5">
                        <span>
                            <span class="block font-medium">Enable loyalty at checkout</span>
                            <span class="text-sm text-muted-foreground">Cashiers can attach members, earn stamps, and redeem rewards.</span>
                        </span>
                    </label>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <label class="grid gap-1 text-sm sm:col-span-2">Program name
                            <input v-model="form.program_name" required maxlength="255" class="min-h-11 rounded-lg border bg-background px-3">
                            <span v-if="form.errors.program_name" class="text-destructive">{{ form.errors.program_name }}</span>
                        </label>
                        <label class="grid gap-1 text-sm">Stamps required
                            <input v-model.number="form.stamps_required" required type="number" min="1" max="1000" class="min-h-11 rounded-lg border bg-background px-3">
                            <span class="text-xs text-muted-foreground">One stamp is earned per whole qualifying item unit.</span>
                            <span v-if="form.errors.stamps_required" class="text-destructive">{{ form.errors.stamps_required }}</span>
                        </label>
                        <label class="grid gap-1 text-sm">Reward type
                            <select v-model="form.reward_type" class="min-h-11 rounded-lg border bg-background px-3">
                                <option value="fixed_discount">Fixed peso discount</option>
                                <option value="free_item">One free qualifying item</option>
                            </select>
                            <span class="text-xs text-muted-foreground">Free-item rewards cover one cart item up to the configured reward value.</span>
                        </label>
                        <label class="grid gap-1 text-sm sm:col-span-2">Reward value (₱)
                            <input v-model.number="form.reward_value" required type="number" min="0.01" step="0.01" class="min-h-11 rounded-lg border bg-background px-3">
                            <span v-if="form.errors.reward_value" class="text-destructive">{{ form.errors.reward_value }}</span>
                        </label>
                    </div>

                    <section class="space-y-3 border-t pt-5">
                        <div>
                            <h2 class="font-semibold">Qualifying categories</h2>
                            <p class="text-sm text-muted-foreground">Choose which products earn stamps. Select all categories to let every item qualify.</p>
                        </div>
                        <label class="flex min-h-11 items-center gap-3 rounded-lg border p-3">
                            <input type="checkbox" class="size-4" :checked="form.qualifying_category_ids === null" @change="chooseAllCategories(($event.target as HTMLInputElement).checked)">
                            <span class="text-sm font-medium">All categories qualify</span>
                        </label>
                        <div v-if="form.qualifying_category_ids !== null" class="grid gap-2 sm:grid-cols-2">
                            <label v-for="category in categories" :key="category.id" class="flex min-h-11 items-center gap-3 rounded-lg border p-3">
                                <input v-model="form.qualifying_category_ids" type="checkbox" :value="category.id" class="size-4">
                                <span class="text-sm">{{ category.name }}</span>
                            </label>
                            <p v-if="!categories.length" class="text-sm text-muted-foreground">Add categories in Products &amp; Catalog before choosing qualifying items.</p>
                        </div>
                        <p v-if="form.errors.qualifying_category_ids" class="text-sm text-destructive">{{ form.errors.qualifying_category_ids }}</p>
                    </section>
                </fieldset>

                <div class="flex flex-wrap items-center gap-3 border-t pt-5">
                    <button type="submit" class="min-h-11 rounded-lg bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:opacity-50" :disabled="form.processing || !canUseLoyalty">Save loyalty settings</button>
                    <span v-if="form.recentlySuccessful" class="text-sm text-emerald-700">Saved successfully.</span>
                    <span v-if="form.hasErrors" class="text-sm text-destructive">Check the highlighted settings and try again.</span>
                </div>
            </form>

            <section class="space-y-4 rounded-xl border bg-card p-5 md:p-7">
                <header class="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h2 class="text-lg font-semibold">Loyalty members</h2>
                        <p class="text-sm text-muted-foreground">Balances are visible only to this tenant’s administrators.</p>
                    </div>
                    <p class="text-sm text-muted-foreground">{{ members.data.length }} shown</p>
                </header>
                <div v-if="members.data.length" class="overflow-x-auto">
                    <table class="w-full min-w-[560px] text-left text-sm">
                        <thead class="border-b text-xs uppercase text-muted-foreground">
                            <tr><th class="py-2 pr-3 font-medium">Member</th><th class="py-2 pr-3 font-medium">Stamp balance</th><th class="py-2 pr-3 font-medium">Lifetime stamps</th><th class="py-2 font-medium">Visits</th></tr>
                        </thead>
                        <tbody>
                            <tr v-for="member in members.data" :key="member.id" class="border-b last:border-0">
                                <td class="py-3 pr-3"><span class="block font-medium">{{ member.name }}</span><span class="text-xs text-muted-foreground">{{ member.phone }}</span></td>
                                <td class="py-3 pr-3 font-semibold">{{ member.stamps_balance }}</td>
                                <td class="py-3 pr-3">{{ member.lifetime_stamps }}</td>
                                <td class="py-3">{{ member.total_visits }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div v-else class="rounded-lg border border-dashed p-8 text-center">
                    <p class="font-medium">No loyalty members yet</p>
                    <p class="mt-1 text-sm text-muted-foreground">Members can join from the customer bar in the POS terminal after the program is enabled.</p>
                </div>
                <nav v-if="members.links.length > 3" class="flex flex-wrap gap-2" aria-label="Member pages">
                    <Link v-for="link in members.links" :key="link.label" :href="link.url ?? '#'" preserve-scroll class="inline-flex min-h-10 items-center rounded-lg border px-3 text-sm" :class="link.active ? 'border-primary bg-primary text-primary-foreground' : 'hover:bg-muted'" :aria-disabled="!link.url">{{ paginationLabel(link.label) }}</Link>
                </nav>
            </section>
        </main>
    </AppLayout>
</template>
