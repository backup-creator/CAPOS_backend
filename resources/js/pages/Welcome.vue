<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { Coffee, Pill, Scale, Scissors, Store, Utensils } from 'lucide-vue-next';
import { computed, ref, type Component } from 'vue';

type LegacyPlan = {
    slug: string;
    name: string;
    available_modules: string[];
};
type ConfiguredPlan = {
    code: string;
    name: string;
    monthly_price_centavos: number;
    annual_price_centavos: number;
    trial_days: number;
    limits: Record<string, number | null>;
    features: Record<string, boolean>;
    sla_target: string | null;
    support_tier: string;
};
type Preset = { label: string; description: string; icon: string; modules: string[] };

const props = defineProps<{ plans: LegacyPlan[]; saasPlans: ConfiguredPlan[]; presets: Record<string, Preset> }>();

const peso = (centavos: number) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
}).format(centavos / 100);
const icons: Record<string, Component> = { Store, Coffee, Utensils, Pill, Scissors, Scale };
const benefits: Record<string, string> = {
    retail: 'Scan barcodes, convert cases into pieces, and stay ahead of low stock.',
    cafe: 'Manage sizes, add-ons, and a clear pickup queue for every order.',
    restaurant: 'Track dine-in and take-out orders, tables, and open tabs.',
    specialty_expiry: 'Keep batch details visible and get alerts for products nearing expiry.',
    service: 'Assign work to staff and follow service jobs, claims, and commissions.',
    weight_bulk: 'Sell by decimal quantities with quick fractions for kilos and liters.',
};
const archetypeCards = Object.entries(props.presets).map(([key, preset]) => {
    const plan = props.plans.find((candidate) => candidate.available_modules.includes(key));

    return {
        key,
        ...preset,
        benefit: benefits[key],
        iconComponent: icons[preset.icon],
        planName: plan?.name,
        href: plan ? `/register?plan=${encodeURIComponent(plan.slug)}&business_type=${encodeURIComponent(key)}` : null,
    };
});
const previews = [
    { key: 'retail', label: 'Retail', sales: '₱8,420', metric: '67 transactions', alertTitle: 'Low-stock alert', alert: 'Instant noodles · 18 pcs left. Restock by case or piece.' },
    { key: 'cafe', label: 'Cafe', sales: '₱12,640', metric: '4 orders in pickup queue', alertTitle: 'Cafe order flow', alert: 'Large milk tea sizes and add-ons are ready at checkout.' },
    { key: 'restaurant', label: 'Eatery', sales: '₱15,420', metric: '4 open tables', alertTitle: 'Open table', alert: 'Table 4 · 2 items on tab, ready for more items or checkout.' },
    { key: 'specialty_expiry', label: 'Botika', sales: '₱19,280', metric: '76 transactions', alertTitle: 'Expiring batch', alert: 'Vitamin C · batch B-2406 expires in 18 days.' },
    { key: 'service', label: 'Salon', sales: '₱6,750', metric: '₱850 staff commissions', alertTitle: 'Service jobs', alert: 'Mia completed 3 services; one repair job is ready to claim.' },
    { key: 'weight_bulk', label: 'Fresh/Bulk', sales: '₱7,890', metric: '0.50 kg sold', alertTitle: 'Fractional sale', alert: 'Jasmine rice · measured and sold by weight.' },
];
const selectedPreviewKey = ref('retail');
const selectedPreview = computed(() => previews.find((preview) => preview.key === selectedPreviewKey.value) ?? previews[0]);
const standardTrialDays = computed(() => props.saasPlans.find((plan) => plan.code === 'cloud_standard')?.trial_days ?? 0);

function limit(plan: ConfiguredPlan, key: string, suffix = ''): string {
    const value = plan.limits[key];
    return value === null || value === undefined ? 'Unlimited' : `${value.toLocaleString()}${suffix}`;
}
</script>

<template>
    <Head title="CA-POS | Offline-first POS for Philippine MSMEs">
        <meta name="description" content="Offline-ready point-of-sale and inventory for Philippine MSMEs, from sari-sari stores and cafes to eateries, pharmacies, salons, and bulk goods shops." />
        <meta property="og:title" content="CA-POS — POS for Philippine MSMEs" />
        <meta property="og:description" content="Manage sales, inventory, shifts, and payments across six Philippine business types, even when the internet is unreliable." />
        <meta property="og:image" content="/images/social-preview.svg" />
        <meta property="og:type" content="website" />
    </Head>
    <MarketingLayout>
        <main>
            <section class="mx-auto grid max-w-7xl items-center gap-12 px-5 py-20 lg:grid-cols-[1.1fr_0.9fr] lg:py-28">
                <div>
                    <p class="inline-flex rounded-full border bg-card px-3 py-1 text-sm font-medium">Made for Philippine MSMEs</p>
                    <h1 class="mt-6 max-w-3xl text-4xl font-bold tracking-tight sm:text-6xl">One dependable POS for every Filipino store.</h1>
                    <p class="mt-6 max-w-2xl text-lg leading-8 text-muted-foreground">
                        From sari-sari stores and cafes to eateries, pharmacies, salons, and bulk goods shops—manage sales, inventory, shifts, and payments in one offline-ready workspace.
                    </p>
                    <div class="mt-8 flex flex-wrap gap-3">
                        <Link href="/register?plan_code=cloud_standard" class="rounded-md bg-primary px-5 py-3 font-semibold text-primary-foreground">
                            {{ standardTrialDays ? `Start ${standardTrialDays}-day trial` : 'Start a workspace' }}
                        </Link>
                        <a href="#plans" class="rounded-md border px-5 py-3 font-semibold">Compare plans</a>
                    </div>
                    <p class="mt-3 text-sm text-muted-foreground">No card required. Sandbox billing only; no real payment processing.</p>
                </div>
                <div class="rounded-2xl border bg-card p-6 shadow-sm" aria-label="Example store dashboard">
                    <div class="flex items-start justify-between border-b pb-5">
                        <div><p class="text-sm text-muted-foreground">Today · Demo Store</p><h2 class="mt-1 text-xl font-semibold">Store overview</h2></div>
                        <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-medium text-emerald-800">Shift open</span>
                    </div>
                    <div class="flex flex-wrap gap-2 py-4" aria-label="Preview store type">
                        <button
                            v-for="preview in previews"
                            :key="preview.key"
                            type="button"
                            class="min-h-10 rounded-full border px-3 text-sm font-medium transition-colors"
                            :class="selectedPreviewKey === preview.key ? 'border-primary bg-primary text-primary-foreground' : 'bg-background hover:bg-muted'"
                            :aria-pressed="selectedPreviewKey === preview.key"
                            @click="selectedPreviewKey = preview.key"
                        >
                            {{ preview.label }}
                        </button>
                    </div>
                    <div class="grid grid-cols-2 gap-3 py-5">
                        <article class="rounded-lg bg-muted/60 p-4"><p class="text-sm text-muted-foreground">Sales today</p><p class="mt-2 text-2xl font-bold">{{ selectedPreview.sales }}</p></article>
                        <article class="rounded-lg bg-muted/60 p-4"><p class="text-sm text-muted-foreground">{{ selectedPreview.label }} snapshot</p><p class="mt-2 text-lg font-semibold">{{ selectedPreview.metric }}</p></article>
                    </div>
                    <div class="rounded-lg border p-4">
                        <div class="flex items-center justify-between gap-3 text-sm"><span class="font-semibold">{{ selectedPreview.alertTitle }}</span><span class="rounded-full bg-amber-100 px-2 py-1 text-xs font-medium text-amber-900">Action needed</span></div>
                        <p class="mt-2 text-sm text-muted-foreground">{{ selectedPreview.alert }}</p>
                    </div>
                </div>
            </section>

            <section id="business-types" class="border-y bg-muted/30">
                <div class="mx-auto max-w-7xl px-5 py-16">
                    <div class="mx-auto max-w-2xl text-center">
                        <h2 class="text-3xl font-bold tracking-tight">Built for 6 Philippine Business Types</h2>
                        <p class="mt-3 text-muted-foreground">Choose the workflow that fits your business. Plan availability is shown before you sign up.</p>
                    </div>
                    <div class="mt-9 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <article v-for="preset in archetypeCards" :key="preset.key" class="flex flex-col rounded-xl border bg-card p-5 shadow-sm">
                            <component :is="preset.iconComponent" class="size-6 text-primary" aria-hidden="true" />
                            <h3 class="mt-3 text-lg font-semibold">{{ preset.label }}</h3>
                            <p class="mt-1 text-sm text-muted-foreground">{{ preset.description }}</p>
                            <p class="mt-3 flex-1 text-sm leading-6">{{ preset.benefit }}</p>
                            <Link
                                v-if="preset.href"
                                :href="preset.href"
                                class="mt-5 inline-flex min-h-11 items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold hover:border-primary hover:text-primary"
                            >
                                Choose {{ preset.label }}<span class="sr-only"> business type on {{ preset.planName }}</span>
                            </Link>
                            <span v-else class="mt-5 inline-flex min-h-11 items-center justify-center rounded-md border px-4 py-2 text-sm text-muted-foreground">Currently unavailable</span>
                        </article>
                    </div>
                </div>
            </section>

            <section class="border-b">
                <div class="mx-auto grid max-w-7xl gap-8 px-5 py-14 md:grid-cols-3">
                    <article><h2 class="font-semibold">Keep selling offline</h2><p class="mt-2 text-sm leading-6 text-muted-foreground">Queue POS activity on devices and sync it safely with UUID-based retry protection.</p></article>
                    <article><h2 class="font-semibold">Manage inventory your way</h2><p class="mt-2 text-sm leading-6 text-muted-foreground">Track stock, expiry batches, unit conversions, and fractional quantities for the way you sell.</p></article>
                    <article><h2 class="font-semibold">Run every shift clearly</h2><p class="mt-2 text-sm leading-6 text-muted-foreground">Reconcile cash and e-wallets, manage open tables, and follow service jobs with a clear audit trail.</p></article>
                </div>
            </section>

            <section id="plans" class="mx-auto max-w-7xl scroll-mt-8 px-5 py-20">
                <div class="mx-auto max-w-2xl text-center">
                    <h2 class="text-3xl font-bold tracking-tight">Plans that grow with your store</h2>
                    <p class="mt-3 text-muted-foreground">PHP pricing, clear limits, and no hidden processor fees. Paid checkout is simulated in this MVP.</p>
                </div>
                <div class="mt-10 grid gap-5 lg:grid-cols-3">
                    <article v-for="plan in saasPlans" :key="plan.code" class="flex flex-col rounded-xl border bg-card p-6" :class="plan.code === 'cloud_standard' ? 'ring-2 ring-primary' : ''">
                        <p class="text-lg font-semibold">{{ plan.name }}</p>
                        <p class="mt-3 text-3xl font-bold">{{ peso(plan.monthly_price_centavos) }}<span class="text-sm font-normal text-muted-foreground"> / month</span></p>
                        <p class="mt-1 text-sm text-muted-foreground">{{ plan.annual_price_centavos === 0 ? 'Free forever' : `${peso(plan.annual_price_centavos)} billed annually` }}</p>
                        <ul class="mt-6 flex-1 space-y-3 text-sm">
                            <li>{{ limit(plan, 'max_users') }} seats</li>
                            <li>{{ limit(plan, 'max_stores') }} stores</li>
                            <li>{{ limit(plan, 'max_skus') }} active SKUs</li>
                            <li>{{ limit(plan, 'api_calls_per_day') }} API calls / day</li>
                            <li>{{ limit(plan, 'storage_mb', ' MB') }} storage</li>
                            <li>{{ plan.support_tier }} support · {{ plan.sla_target ?? 'No SLA target' }} SLA</li>
                            <li>{{ plan.trial_days ? `${plan.trial_days}-day free trial` : 'No free trial' }}</li>
                            <li v-for="(enabled, feature) in plan.features" :key="feature">{{ String(feature).replaceAll('_', ' ') }}: {{ enabled ? 'included' : 'not included' }}</li>
                        </ul>
                        <Link :href="`/register?plan_code=${plan.code}`" class="mt-7 block rounded-md border px-4 py-3 text-center font-medium" :class="plan.code === 'cloud_standard' ? 'border-primary bg-primary text-primary-foreground' : ''">
                            {{ plan.trial_days ? `Try ${plan.trial_days} days free` : 'Choose plan' }}
                        </Link>
                    </article>
                </div>
                <p class="mt-8 text-center text-xs text-muted-foreground">Prices and quotas come from the active CA-POS plan configuration. Payment references in this demo do not represent real charges.</p>
            </section>
        </main>
    </MarketingLayout>
</template>
