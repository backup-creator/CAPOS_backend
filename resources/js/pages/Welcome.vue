<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { Coffee, Pill, Scale, Scissors, Store, Utensils } from 'lucide-vue-next';
import { computed, ref, type Component } from 'vue';

type ConfiguredPlan = {
    code: string;
    name: string;
    monthly_price_centavos: number;
    annual_price_centavos: number;
    store_addon_monthly_price_centavos?: number;
    trial_days: number;
    limits?: {
        modules?: string[];
        max_stores?: number | null;
        [key: string]: number | string[] | null | undefined;
    };
    features?: Record<string, boolean>;
    sla_target: string | null;
    support_tier: string;
};
type Preset = { label: string; description: string; icon: string; modules: string[] };

const props = withDefaults(
    defineProps<{
        saasPlans?: ConfiguredPlan[] | null;
        presets?: Record<string, Preset> | null;
    }>(),
    {
        saasPlans: () => [],
        presets: () => ({}),
    },
);
const saasPlans = Array.isArray(props.saasPlans) ? props.saasPlans : [];
const presets = props.presets && typeof props.presets === 'object' ? props.presets : {};

const peso = (centavos: number) =>
    new Intl.NumberFormat('en-PH', {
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
const businessAccents: Record<string, string> = {
    retail: '#d38b18',
    cafe: '#8b5a3c',
    restaurant: '#d95f45',
    specialty_expiry: '#4d7450',
    service: '#80608d',
    weight_bulk: '#4f827d',
};
const businessSurfaces: Record<string, string> = {
    retail: '#fff5dc',
    cafe: '#f5eadf',
    restaurant: '#fff0e8',
    specialty_expiry: '#edf3e8',
    service: '#f2ecf4',
    weight_bulk: '#eaf3f0',
};
const archetypeCards = Object.entries(presets).map(([key, preset], index) => {
    const requiredModules = Array.isArray(preset?.modules) ? preset.modules : [];
    const plan = saasPlans.find((candidate) => {
        const modules = candidate?.limits?.modules;

        return Array.isArray(modules) && requiredModules.every((module) => modules.includes(module));
    });

    return {
        key,
        number: String(index + 1).padStart(2, '0'),
        ...preset,
        benefit: benefits[key],
        accent: businessAccents[key] ?? '#4d7450',
        surface: businessSurfaces[key] ?? '#fffdf7',
        iconComponent: icons[preset.icon],
        planName: plan?.name,
        href: plan ? `/register?plan_code=${encodeURIComponent(plan.code)}&business_type=${encodeURIComponent(key)}` : null,
    };
});
const previews = [
    {
        key: 'retail',
        label: 'Retail',
        sales: '₱8,420',
        metric: '67 transactions',
        alertTitle: 'Low-stock alert',
        alert: 'Instant noodles · 18 pcs left. Restock by case or piece.',
    },
    {
        key: 'cafe',
        label: 'Cafe',
        sales: '₱12,640',
        metric: '4 orders in pickup queue',
        alertTitle: 'Cafe order flow',
        alert: 'Large milk tea sizes and add-ons are ready at checkout.',
    },
    {
        key: 'restaurant',
        label: 'Eatery',
        sales: '₱15,420',
        metric: '4 open tables',
        alertTitle: 'Open table',
        alert: 'Table 4 · 2 items on tab, ready for more items or checkout.',
    },
    {
        key: 'specialty_expiry',
        label: 'Botika',
        sales: '₱19,280',
        metric: '76 transactions',
        alertTitle: 'Expiring batch',
        alert: 'Vitamin C · batch B-2406 expires in 18 days.',
    },
    {
        key: 'service',
        label: 'Salon',
        sales: '₱6,750',
        metric: '₱850 staff commissions',
        alertTitle: 'Service jobs',
        alert: 'Mia completed 3 services; one repair job is ready to claim.',
    },
    {
        key: 'weight_bulk',
        label: 'Fresh/Bulk',
        sales: '₱7,890',
        metric: '0.50 kg sold',
        alertTitle: 'Fractional sale',
        alert: 'Jasmine rice · measured and sold by weight.',
    },
];
const selectedPreviewKey = ref('retail');
const selectedPreview = computed(() => previews.find((preview) => preview.key === selectedPreviewKey.value) ?? previews[0]);
const standardTrialDays = computed(() => saasPlans.find((plan) => plan.code === 'cloud_standard')?.trial_days ?? 0);
const premiumIncludedLocations = computed(() => {
    const included = saasPlans.find((plan) => plan.code === 'cloud_premium')?.limits?.max_stores;

    if (included === null || included === undefined) {
        return 'unlimited locations';
    }

    return `${included.toLocaleString()} ${included === 1 ? 'location' : 'locations'}`;
});
const premiumStoreAddonPrice = computed(() => saasPlans.find((plan) => plan.code === 'cloud_premium')?.store_addon_monthly_price_centavos ?? 0);
const planBenefits: Record<string, string> = {
    starter_free: 'Start with one Cloud workspace for everyday sales, inventory, and shift tracking.',
    cloud_standard: 'Keep a growing store connected with Cloud reporting and practical team tools.',
    cloud_premium: 'Coordinate multiple locations with shared Cloud visibility and advanced operations tools.',
};

function limit(plan: ConfiguredPlan, key: string, suffix = ''): string {
    const value = plan.limits?.[key];
    return value === null || value === undefined ? 'Unlimited' : `${value.toLocaleString()}${suffix}`;
}

function planBenefit(code: string): string {
    return planBenefits[code] ?? 'Run your store with connected Cloud POS tools and clear plan limits.';
}

function includedFeatures(plan: ConfiguredPlan): string[] {
    return Object.entries(plan.features ?? {})
        .filter(([, enabled]) => enabled)
        .map(([feature]) => feature.replaceAll('_', ' '));
}

function excludedFeatures(plan: ConfiguredPlan): string[] {
    return Object.entries(plan.features ?? {})
        .filter(([, enabled]) => !enabled)
        .map(([feature]) => feature.replaceAll('_', ' '));
}

function locationAllowance(plan: ConfiguredPlan): string {
    const limit = plan.limits?.max_stores;
    if (limit === null || limit === undefined) {
        return 'Unlimited locations';
    }

    return `${limit.toLocaleString()} ${limit === 1 ? 'location' : 'locations'} included`;
}
</script>

<template>
    <Head title="CA-POS | Tindahan operations, ready offline">
        <meta
            name="description"
            content="A dependable, offline-ready POS for Philippine tindahan, cafes, eateries, pharmacies, salons, and bulk goods shops."
        />
        <meta property="og:title" content="CA-POS — Tindahan operations, ready offline" />
        <meta
            property="og:description"
            content="Keep sales, inventory, and shifts moving across six Philippine business types, even when the connection drops."
        />
        <meta property="og:image" content="/images/social-preview.svg" />
        <meta property="og:type" content="website" />
    </Head>
    <MarketingLayout>
        <main class="overflow-hidden bg-[#f7f2e8] text-[#1c3025]">
            <section class="relative isolate overflow-hidden bg-[#153c2c] text-[#fffdf6]">
                <div class="pointer-events-none absolute -right-32 -top-40 size-[30rem] rounded-full border border-white/10"></div>
                <div class="pointer-events-none absolute -right-12 -top-20 size-[22rem] rounded-full border border-white/10"></div>
                <div class="relative mx-auto grid max-w-7xl items-center gap-12 px-5 py-14 sm:py-20 lg:grid-cols-[0.9fr_1.1fr] lg:py-24">
                    <div class="max-w-xl">
                        <p
                            class="inline-flex items-center gap-2 rounded-full border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-semibold uppercase tracking-[0.16em] text-[#f9c869]"
                        >
                            <span class="size-2 rounded-full bg-[#f9c869]"></span>
                            Cloud POS and Standalone Offline
                        </p>
                        <h1 class="mt-6 text-5xl font-black leading-[0.98] tracking-[-0.055em] sm:text-6xl lg:text-7xl">
                            Your store keeps moving.
                            <span class="mt-2 block text-[#f9c869]">Even when the signal doesn’t.</span>
                        </h1>
                        <p class="mt-6 max-w-lg text-base leading-7 text-white/75 sm:text-lg">
                            Choose Cloud for connected stores and web reporting, or Standalone for a single device that works without a Cloud account.
                            Both are built for Philippine shops and everyday shifts.
                        </p>
                        <div class="mt-6 grid gap-3 sm:grid-cols-2">
                            <article class="rounded-2xl border border-white/20 bg-white/[0.08] p-4">
                                <p class="text-[11px] font-black uppercase tracking-[0.14em] text-[#f9c869]">Cloud POS · Online + Sync</p>
                                <p class="mt-1 text-xs leading-5 text-white/75">
                                    Multi-device sync, Cloud backup, web admin portal, and online dashboard.
                                </p>
                                <Link
                                    href="/register"
                                    class="mt-3 inline-flex min-h-10 items-center rounded-lg bg-[#f9c869] px-3 text-xs font-bold text-[#183324] transition hover:bg-[#ffd98c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                                >
                                    Start Cloud Free
                                </Link>
                            </article>
                            <article class="rounded-2xl border border-white/20 bg-white/[0.04] p-4">
                                <p class="text-[11px] font-black uppercase tracking-[0.14em] text-white">Standalone Offline</p>
                                <p class="mt-1 text-xs leading-5 text-white/70">
                                    Single-device POS for offline-only use. No Cloud account required.
                                </p>
                                <a
                                    href="#standalone"
                                    class="mt-3 inline-flex min-h-10 items-center rounded-lg border border-white/30 px-3 text-xs font-bold text-white transition hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white"
                                >
                                    Explore Standalone Offline
                                </a>
                            </article>
                        </div>
                        <div class="mt-4 flex flex-wrap gap-x-5 gap-y-2 text-xs font-medium text-white/65">
                            <span>Built for sari-sari stores, cafes, eateries, botikas, salons, and bulk shops</span>
                            <span>{{ standardTrialDays ? `${standardTrialDays}-day Cloud Standard trial available` : 'Cloud plans for every store' }}</span>
                        </div>
                    </div>

                    <div class="relative mx-auto w-full max-w-2xl">
                        <div
                            class="absolute -right-2 -top-3 z-10 hidden rotate-3 rounded-lg bg-[#e46b4f] px-3 py-2 text-xs font-black uppercase tracking-wider text-white shadow-lg sm:block"
                        >
                            Ready for the counter
                        </div>
                        <div
                            class="rounded-[1.75rem] border border-white/15 bg-[#fffdf7] p-3 text-[#193126] shadow-[0_24px_70px_rgba(0,0,0,0.28)] sm:p-5"
                        >
                            <div class="flex items-center justify-between gap-4 border-b border-[#e7e0d2] px-2 pb-4">
                                <div>
                                    <p class="text-xs font-semibold uppercase tracking-[0.14em] text-[#718074]">Today · Demo Store</p>
                                    <h2 class="mt-1 text-xl font-extrabold tracking-tight">Counter snapshot</h2>
                                </div>
                                <span class="inline-flex items-center gap-2 rounded-full bg-[#e5f1e5] px-3 py-1.5 text-xs font-bold text-[#22623e]">
                                    <span class="size-2 rounded-full bg-[#2f9256]"></span>
                                    Shift open
                                </span>
                            </div>
                            <div class="flex gap-2 overflow-x-auto py-4" aria-label="Preview store type">
                                <button
                                    v-for="preview in previews"
                                    :key="preview.key"
                                    type="button"
                                    class="min-h-10 shrink-0 rounded-full border px-3 text-sm font-bold transition"
                                    :class="
                                        selectedPreviewKey === preview.key
                                            ? 'border-[#153c2c] bg-[#153c2c] text-white shadow-sm'
                                            : 'border-[#ddd5c7] bg-white text-[#465548] hover:border-[#153c2c]'
                                    "
                                    :aria-pressed="selectedPreviewKey === preview.key"
                                    @click="selectedPreviewKey = preview.key"
                                >
                                    {{ preview.label }}
                                </button>
                            </div>
                            <div class="grid gap-3 sm:grid-cols-[1.1fr_0.9fr]">
                                <article class="rounded-2xl bg-[#f5efe3] p-4 sm:p-5">
                                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#728074]">Sales today</p>
                                    <p class="mt-2 text-3xl font-black tracking-tight text-[#153c2c] sm:text-4xl">{{ selectedPreview.sales }}</p>
                                    <p class="mt-2 text-sm font-semibold text-[#566557]">{{ selectedPreview.metric }}</p>
                                </article>
                                <article class="rounded-2xl border border-[#e7e0d2] p-4 sm:p-5">
                                    <p class="text-xs font-bold uppercase tracking-[0.12em] text-[#728074]">{{ selectedPreview.label }} workflow</p>
                                    <p class="mt-2 text-sm font-semibold leading-6">{{ selectedPreview.alert }}</p>
                                </article>
                            </div>
                            <div
                                class="mt-3 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[#ead8aa] bg-[#fff8e7] px-4 py-3"
                            >
                                <div class="flex items-center gap-3">
                                    <span class="grid size-9 place-items-center rounded-lg bg-[#f9c869] text-sm font-black text-[#183324]">!</span>
                                    <div>
                                        <p class="text-sm font-bold">{{ selectedPreview.alertTitle }}</p>
                                        <p class="text-xs text-[#667366]">A clear next step for your team</p>
                                    </div>
                                </div>
                                <span class="rounded-full bg-[#f5e4bd] px-3 py-1 text-xs font-bold text-[#75551c]">Action needed</span>
                            </div>
                            <div
                                class="mt-4 flex items-center justify-between border-t border-dashed border-[#ddd5c7] px-2 pt-3 text-xs font-semibold text-[#718074]"
                            >
                                <span>CA-POS · Built for local stores</span>
                                <span>Offline-ready</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="border-b border-[#e4dac6] bg-[#fffdf7]">
                <div
                    class="mx-auto flex max-w-7xl flex-wrap items-center justify-center gap-x-10 gap-y-3 px-5 py-5 text-center text-xs font-bold uppercase tracking-[0.14em] text-[#526354] sm:justify-between"
                >
                    <span>One counter</span>
                    <span>Six store workflows</span>
                    <span>Offline-first</span>
                    <span>Plans in PHP</span>
                </div>
            </section>

            <section id="features" tabindex="-1" aria-labelledby="features-heading" class="scroll-mt-20 bg-[#f7f2e8]">
                <div class="mx-auto max-w-7xl px-5 py-16 sm:py-20">
                    <div class="flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                        <div class="max-w-2xl">
                            <p class="text-xs font-black uppercase tracking-[0.18em] text-[#b37420]">Features for your workflow</p>
                            <h2 id="features-heading" class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">
                                Different counters. One calmer way to run them.
                            </h2>
                        </div>
                        <p class="max-w-md text-sm leading-6 text-[#657365]">
                            Choose the workflow that fits your business. Plan availability is clear before you sign up.
                        </p>
                    </div>
                    <div class="mt-9 grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <article
                            v-for="preset in archetypeCards"
                            :key="preset.key"
                            class="group flex min-h-64 flex-col rounded-3xl border border-t-4 border-[#ded6c6] p-5 shadow-[0_8px_24px_rgba(42,53,38,0.05)] transition duration-200 hover:-translate-y-1 hover:shadow-[0_16px_34px_rgba(42,53,38,0.1)]"
                            :style="{ borderTopColor: preset.accent, backgroundColor: preset.surface }"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <span class="grid size-12 place-items-center rounded-2xl bg-white/80 shadow-sm" :style="{ color: preset.accent }">
                                    <component :is="preset.iconComponent" class="size-6" aria-hidden="true" />
                                </span>
                                <span class="font-mono text-xs font-bold tracking-widest text-[#7b8578]">{{ preset.number }}</span>
                            </div>
                            <h3 class="mt-5 text-xl font-extrabold tracking-tight">{{ preset.label }}</h3>
                            <p class="mt-1 text-sm font-medium text-[#687568]">{{ preset.description }}</p>
                            <p class="mt-3 flex-1 text-sm leading-6 text-[#3d4c40]">{{ preset.benefit }}</p>
                            <Link
                                v-if="preset.href"
                                :href="preset.href"
                                class="mt-5 inline-flex min-h-11 items-center justify-between gap-2 rounded-xl border border-[#cfc7b8] bg-white/70 px-4 text-sm font-bold transition hover:border-[#153c2c] hover:bg-[#153c2c] hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#153c2c]"
                            >
                                Choose {{ preset.label }} <span aria-hidden="true">→</span
                                ><span class="sr-only"> business type on {{ preset.planName }}</span>
                            </Link>
                            <span v-else class="mt-5 inline-flex min-h-11 items-center rounded-xl border border-[#cfc7b8] px-4 text-sm text-[#687568]"
                                >Currently unavailable</span
                            >
                        </article>
                    </div>
                </div>
            </section>

            <section id="how-it-works" tabindex="-1" aria-labelledby="how-it-works-heading" class="scroll-mt-20 bg-[#153c2c] text-[#fffdf6]">
                <div class="mx-auto max-w-7xl px-5 py-16 sm:py-20">
                    <div class="max-w-2xl">
                        <p class="text-xs font-black uppercase tracking-[0.18em] text-[#f9c869]">From first sale to shift close</p>
                        <h2 id="how-it-works-heading" class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">
                            The everyday work, without the extra scramble.
                        </h2>
                    </div>
                    <div class="mt-9 grid gap-4 lg:grid-cols-4">
                        <article class="rounded-3xl border border-white/15 bg-white/[0.06] p-6 lg:col-span-2">
                            <span class="text-xs font-black tracking-[0.16em] text-[#f9c869]">01 · KEEP SELLING</span>
                            <h3 class="mt-4 text-xl font-extrabold">The internet can drop. Your counter doesn’t have to.</h3>
                            <p class="mt-2 max-w-lg text-sm leading-6 text-white/70">
                                Queue POS activity on-device and sync it safely when the connection returns.
                            </p>
                            <div class="mt-6 flex items-center gap-2 rounded-xl bg-[#0f3022] px-4 py-3 text-sm font-semibold">
                                <span class="size-2 rounded-full bg-[#f9c869]"></span>
                                Offline-ready · sync status stays visible
                            </div>
                        </article>
                        <article class="rounded-3xl bg-[#f9c869] p-6 text-[#193126]">
                            <span class="text-xs font-black tracking-[0.16em] text-[#77551c]">02 · KNOW YOUR STOCK</span>
                            <h3 class="mt-4 text-xl font-extrabold">Cases, pieces, batches, or kilos.</h3>
                            <p class="mt-2 text-sm leading-6 text-[#4e5e4f]">
                                Keep everyday inventory in the units and details your store actually uses.
                            </p>
                        </article>
                        <article class="rounded-3xl bg-[#e9eee2] p-6 text-[#193126]">
                            <span class="text-xs font-black tracking-[0.16em] text-[#4f7454]">03 · CLOSE WITH CLARITY</span>
                            <h3 class="mt-4 text-xl font-extrabold">Every shift has a clear handoff.</h3>
                            <p class="mt-2 text-sm leading-6 text-[#59685a]">
                                Reconcile cash and e-wallet totals, open tables, and service jobs with an audit trail.
                            </p>
                        </article>
                    </div>
                </div>
            </section>

            <section id="plans" tabindex="-1" aria-labelledby="plans-heading" class="scroll-mt-20 bg-[#f7f2e8]">
                <div class="mx-auto max-w-7xl px-5 py-16 sm:py-20">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div class="max-w-2xl">
                            <p class="text-xs font-black uppercase tracking-[0.18em] text-[#b37420]">Cloud subscriptions</p>
                            <h2 id="plans-heading" class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">Start small. Grow at your pace.</h2>
                        </div>
                        <p class="max-w-md text-sm leading-6 text-[#657365]">
                            Compare Cloud benefits first, then review each plan’s limits, trial, and billing details.
                        </p>
                    </div>
                    <div class="mt-9 grid gap-5 lg:grid-cols-3">
                        <article
                            v-for="plan in saasPlans"
                            :key="plan.code"
                            class="flex flex-col rounded-3xl border p-6 sm:p-7"
                            :class="
                                plan.code === 'cloud_standard'
                                    ? 'border-[#153c2c] bg-[#153c2c] text-white shadow-[0_18px_40px_rgba(21,60,44,0.2)]'
                                    : 'border-[#ded6c6] bg-[#fffdf7] text-[#1c3025]'
                            "
                        >
                            <p class="text-lg font-extrabold">{{ plan.name }}</p>
                            <p class="mt-2 text-sm leading-6 opacity-80">{{ planBenefit(plan.code) }}</p>
                            <div class="mt-6 flex-1">
                                <p class="text-xs font-black uppercase tracking-[0.12em] opacity-70">Included capabilities</p>
                                <ul class="mt-3 space-y-2 text-sm">
                                    <li v-for="feature in includedFeatures(plan)" :key="feature" class="flex items-start gap-2">
                                        <span class="font-black text-[#f9c869]" aria-hidden="true">✓</span>
                                        <span>{{ feature }}</span>
                                    </li>
                                    <li v-if="includedFeatures(plan).length === 0" class="text-sm opacity-75">
                                        Cloud workspace for daily sales, stock, and shift tracking.
                                    </li>
                                </ul>

                                <p class="mt-6 text-3xl font-black tracking-tight">
                                    {{ peso(plan.monthly_price_centavos) }}<span class="text-sm font-semibold opacity-70"> / month</span>
                                </p>
                                <p class="mt-1 text-sm opacity-70">
                                    {{ plan.annual_price_centavos === 0 ? 'Free forever' : `${peso(plan.annual_price_centavos)} billed annually` }}
                                </p>

                                <p class="mt-6 text-xs font-black uppercase tracking-[0.12em] opacity-70">Limits and billing</p>
                                <ul class="mt-3 space-y-2 text-sm">
                                    <li>{{ limit(plan, 'max_users') }} seats</li>
                                    <li>{{ locationAllowance(plan) }}</li>
                                    <li v-if="plan.store_addon_monthly_price_centavos">
                                        Extra location: {{ peso(plan.store_addon_monthly_price_centavos) }} / month
                                    </li>
                                    <li>{{ limit(plan, 'max_skus') }} active SKUs</li>
                                    <li>{{ limit(plan, 'api_calls_per_day') }} API calls / day</li>
                                    <li>{{ limit(plan, 'storage_mb', ' MB') }} storage</li>
                                    <li>{{ plan.support_tier }} support · {{ plan.sla_target ?? 'No SLA target' }} SLA</li>
                                    <li>{{ plan.trial_days ? `${plan.trial_days}-day free trial` : 'No free trial' }}</li>
                                    <li v-for="feature in excludedFeatures(plan)" :key="feature" class="text-xs opacity-70">
                                        {{ feature }} not included
                                    </li>
                                </ul>
                            </div>
                            <Link
                                :href="`/register?plan_code=${plan.code}`"
                                class="mt-7 inline-flex min-h-12 items-center justify-center rounded-xl px-4 text-center font-bold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#f9c869]"
                                :class="
                                    plan.code === 'cloud_standard'
                                        ? 'bg-[#f9c869] text-[#183324] hover:bg-[#ffd98c]'
                                        : 'border border-[#cfc7b8] hover:border-[#153c2c] hover:bg-[#153c2c] hover:text-white'
                                "
                            >
                                {{ plan.code === 'starter_free' ? 'Start Cloud Free' : plan.trial_days ? `Try ${plan.trial_days} days free` : 'Choose plan' }}
                            </Link>
                        </article>
                    </div>
                    <p class="mt-5 text-sm leading-6 text-[#657365]">
                        The included Cloud Premium allowance ({{ premiumIncludedLocations }}) is shared across all business workspaces in one account.
                        Additional locations cost {{ peso(premiumStoreAddonPrice) }} each per month.
                    </p>
                    <p class="mt-7 text-xs leading-5 text-[#657365]">
                        Prices and quotas come from the active CA-POS plan configuration. Billing checkout is simulated in this MVP; no real payment
                        is collected.
                    </p>
                </div>
            </section>

            <section id="standalone" tabindex="-1" aria-labelledby="standalone-heading" class="scroll-mt-20 bg-[#fffdf7]">
                <div class="mx-auto max-w-7xl px-5 py-14 sm:py-16">
                    <div class="max-w-3xl">
                        <p class="text-xs font-black uppercase tracking-[0.18em] text-[#4f7454]">Standalone Offline Edition</p>
                        <h2 id="standalone-heading" class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">
                            A separate POS for device-only operations.
                        </h2>
                        <p class="mt-3 text-sm leading-6 text-[#657365]">
                            Standalone editions are offline app licensing options, not Cloud subscriptions. They do not include Cloud sync or the web portal.
                        </p>
                    </div>
                    <div class="mt-7 grid gap-5 md:grid-cols-2">
                        <article class="flex flex-col rounded-3xl border border-[#ded6c6] bg-white p-6 sm:p-7">
                            <p class="text-xs font-black uppercase tracking-[0.14em] text-[#657365]">Standalone Free</p>
                            <h3 class="mt-2 text-xl font-extrabold">Free Offline Download</h3>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                Run one store on one device without an internet connection, Cloud account, or web portal.
                            </p>
                            <ul class="mt-4 grid grow content-start gap-2 pl-5 text-sm leading-5 text-[#526354] marker:text-[#4f7454]">
                                <li>Offline catalog, sales, receipts, and shifts</li>
                                <li>Up to 15 active products</li>
                                <li>CSV export and local backup/restore</li>
                            </ul>
                            <Link
                                href="/downloads"
                                class="mt-6 inline-flex min-h-11 items-center justify-center rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                            >
                                Download Free Edition
                            </Link>
                        </article>
                        <article class="flex flex-col rounded-3xl border border-[#ded6c6] bg-white p-6 sm:p-7">
                            <p class="text-xs font-black uppercase tracking-[0.14em] text-[#657365]">Standalone Pro</p>
                            <h3 class="mt-2 text-xl font-extrabold">Offline License Key</h3>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                Everything in Free, plus more tools for growing a store:
                            </p>
                            <ul class="mt-4 grid grow content-start gap-2 pl-5 text-sm leading-5 text-[#526354] marker:text-[#4f7454]">
                                <li>Bulk product import and no 15-product limit</li>
                                <li>Points loyalty, historical profit, and low-stock alerts</li>
                                <li>Custom branding, 80 mm printing, and automatic cash-drawer kick</li>
                            </ul>
                            <p class="mt-4 text-xs leading-5 text-[#657365]">
                                Pro needs a one-time CAPOS1 key for your Store ID. It works offline and does not add Cloud sync or a web portal.
                            </p>
                            <div class="mt-6 flex flex-wrap items-center gap-x-4 gap-y-2">
                                <Link
                                    href="/downloads"
                                    class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                                >
                                    Get the offline app
                                </Link>
                                <a
                                    href="/#standalone-pro-license"
                                    class="rounded py-2 text-sm font-bold text-[#526354] underline decoration-[#cfc7b8] underline-offset-4 hover:text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]"
                                >
                                    How activation works
                                </a>
                            </div>
                        </article>
                    </div>
                </div>
            </section>

            <section id="faq" tabindex="-1" aria-labelledby="faq-heading" class="scroll-mt-20 bg-[#f7f2e8]">
                <div class="mx-auto max-w-4xl px-5 py-14 sm:py-16">
                    <div class="max-w-2xl">
                        <p class="text-xs font-black uppercase tracking-[0.18em] text-[#b37420]">Quick answers</p>
                        <h2 id="faq-heading" class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">Frequently asked questions</h2>
                    </div>
                    <div class="mt-7 divide-y divide-[#ded6c6] rounded-2xl border border-[#ded6c6] bg-[#fffdf7] px-5 sm:px-7">
                        <details class="group py-5">
                            <summary class="cursor-pointer font-bold text-[#1c3025] marker:text-[#b37420] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]">
                                Can I use the POS without internet?
                            </summary>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                Cloud POS can queue supported sales on the device and sync when the connection returns. Standalone is offline-only on one device and has no Cloud sync.
                            </p>
                        </details>
                        <details class="group py-5">
                            <summary class="cursor-pointer font-bold text-[#1c3025] marker:text-[#b37420] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]">
                                What is the difference between Cloud Starter Free and Standalone Free?
                            </summary>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                Cloud Starter Free is a Cloud workspace with plan limits. Standalone Free is a single-device offline download with no Cloud account, sync, or web portal.
                            </p>
                        </details>
                        <details class="group py-5">
                            <summary class="cursor-pointer font-bold text-[#1c3025] marker:text-[#b37420] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]">
                                How does Cloud sync work across Android, Windows, and the web dashboard?
                            </summary>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                Cloud mode connects supported Android and Windows POS devices to the same workspace. Synced data is available through the web Admin Portal, including online dashboards and reports.
                            </p>
                        </details>
                        <details id="standalone-pro-license" class="group py-5">
                            <summary class="cursor-pointer font-bold text-[#1c3025] marker:text-[#b37420] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]">
                                How do Standalone Pro offline licenses (CAPOS1) differ from Cloud subscriptions?
                            </summary>
                            <p class="mt-3 text-sm leading-6 text-[#657365]">
                                In the app, open Store Backoffice → License &amp; Plan, copy the Store ID, and provide it to your license issuer. Paste the
                                CAPOS1 token you receive into the activation field. The key unlocks Pro features for that store; it is not a Cloud
                                subscription and does not provide Cloud sync or a web portal.
                            </p>
                        </details>
                    </div>
                </div>
            </section>
        </main>
    </MarketingLayout>
</template>
