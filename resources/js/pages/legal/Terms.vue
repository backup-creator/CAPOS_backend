<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';

type Plan = {
    code: string;
    name: string;
    monthly_price_centavos: number;
    annual_price_centavos: number;
    store_addon_monthly_price_centavos?: number;
    trial_days: number;
    limits?: Record<string, number | null>;
    features?: Record<string, boolean>;
    sla_target: string | null;
    support_tier: string;
};

const props = withDefaults(defineProps<{ plans?: Plan[] | null }>(), {
    plans: () => [],
});
const plans = Array.isArray(props.plans) ? props.plans : [];
const trialDays = computed(() => Math.max(0, ...plans.map((plan) => plan.trial_days)));
const featureKeys = computed(() => [...new Set(plans.flatMap((plan) => Object.keys(plan.features ?? {})))]);

const peso = (centavos: number = 0) =>
    new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(centavos / 100);

function limit(plan: Plan, key: string, suffix = ''): string {
    const value = plan.limits?.[key];
    return value === null || value === undefined ? 'Unlimited' : `${value.toLocaleString()}${suffix}`;
}

function label(key: string): string {
    return key.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}
</script>

<template>
    <Head title="CA-POS Subscription Terms">
        <meta name="description" content="CA-POS subscription terms, plans, sandbox billing, service levels, and data portability." />
    </Head>
    <MarketingLayout>
        <main class="mx-auto max-w-5xl space-y-8 px-5 py-14">
            <header class="space-y-2">
                <h1 class="text-3xl font-bold">Subscription Terms of Service</h1>
                <p class="text-sm text-muted-foreground">Effective date: January 1, 2026</p>
                <p class="leading-7">
                    These terms govern CA-POS cloud subscriptions and use of the point-of-sale and inventory service. By creating a workspace, the
                    tenant administrator accepts these terms on behalf of the organization.
                </p>
            </header>

            <section class="space-y-4">
                <h2 class="text-xl font-semibold">Cloud subscription plans and limits</h2>
                <p class="text-sm leading-6 text-muted-foreground">
                    Cloud subscription prices, usage limits, features, service levels, and trial durations below are loaded from the active CA-POS
                    plan configuration. Standalone Offline Edition licenses are separate and do not include Cloud sync or the web portal.
                </p>
                <div class="overflow-x-auto rounded-xl border">
                    <table class="w-full min-w-[600px] text-left text-sm">
                        <thead class="bg-muted/50 text-muted-foreground">
                            <tr>
                                <th class="p-3">Plan detail</th>
                                <th v-for="plan in plans" :key="plan.code" class="p-3">{{ plan.name }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr>
                                <th scope="row" class="p-3 font-medium">Monthly price</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ peso(plan.monthly_price_centavos) }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Annual price</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ peso(plan.annual_price_centavos) }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Seats</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ limit(plan, 'max_users') }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Store locations included</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ limit(plan, 'max_stores') }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Additional location / month</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">
                                    {{ plan.store_addon_monthly_price_centavos ? peso(plan.store_addon_monthly_price_centavos) : 'Not available' }}
                                </td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Active SKUs</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ limit(plan, 'max_skus') }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">API calls / day</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ limit(plan, 'api_calls_per_day') }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Storage</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ limit(plan, 'storage_mb', ' MB') }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">SLA target</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ plan.sla_target ?? 'No target specified' }}</td>
                            </tr>
                            <tr>
                                <th scope="row" class="p-3 font-medium">Trial</th>
                                <td v-for="plan in plans" :key="plan.code" class="p-3">{{ plan.trial_days ? `${plan.trial_days} days` : 'None' }}</td>
                            </tr>
                            <tr v-for="feature in featureKeys" :key="feature">
                                <th scope="row" class="p-3 font-medium">{{ label(feature) }}</th>
                                <td v-for="plan in plans" :key="`${feature}-${plan.code}`" class="p-3">
                                    {{ plan.features?.[feature] ? 'Included' : 'Not included' }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="space-y-6 leading-7">
                <div>
                    <h2 class="text-xl font-semibold">The service</h2>
                    <p class="mt-2">
                        CA-POS provides store operations, catalog, inventory, shift, sales, and reporting tools. Availability and plan features depend
                        on the subscription shown in the tenant workspace.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Billing cycle and currency</h2>
                    <p class="mt-2">
                        Plan prices are denominated in Philippine pesos (PHP), displayed to two decimal places, and stored as integer centavos.
                        Monthly and annual cycles are available where shown. Cloud Premium includes three store locations across the account's
                        business workspaces; each additional location is PHP 199 per month. Each paid store add-on lasts one month. In this MVP,
                        checkout is simulated, add-ons do not renew automatically, and no card, e-wallet, or bank details or real payments are
                        processed. Any applicable VAT treatment will be stated on the relevant invoice; these plan prices are not tax advice.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">{{ trialDays }}-Day Free Trial</h2>
                    <p class="mt-2">
                        Trial eligibility and duration are determined by the selected plan in the table above. No payment details are requested for a
                        trial. At trial expiry, the subscription lifecycle may return the workspace to the free plan or restrict access as described
                        below.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Upgrades and downgrades</h2>
                    <p class="mt-2">
                        Upgrades take effect after the simulated checkout is fulfilled. Downgrades change plan entitlements; they do not delete
                        historical sales, products, or other tenant records. This Zero Data Hostage policy does not remove any separate statutory
                        retention duties that apply to the tenant.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Payment failure and grace period</h2>
                    <p class="mt-2">
                        A failed simulated payment marks the subscription past due and starts a seven-day grace period. If the balance remains
                        unresolved after that period, the workspace may be suspended until the subscription is restored. Historical data is not
                        deleted by suspension.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Cancellation and refunds</h2>
                    <p class="mt-2">
                        An administrator may schedule cancellation from Billing &amp; Plan. Cancellation takes effect at the end of the current period
                        unless the subscription status says otherwise. Sandbox invoices are simulations and do not represent collected funds; there
                        are no real-payment refunds for those invoices. For any future paid offering, refund terms and applicable consumer rights will
                        be disclosed before payment.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Service level agreement</h2>
                    <p class="mt-2">
                        The applicable target is the SLA shown for the selected plan. SLA calculations exclude scheduled maintenance with reasonable
                        notice, internet or power failures outside the operator's control, third-party infrastructure incidents, force majeure, tenant
                        device failures, and interruptions caused by misuse or security events requiring containment. No uptime target is stated for
                        plans that show no target.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Data ownership and portability</h2>
                    <p class="mt-2">
                        The tenant owns its business records. An authorized tenant administrator can download a JSON export from Billing &amp; Plan;
                        CSV exports are available for supported datasets. Account deletion anonymizes credentials and revokes tokens while historical
                        sales and product records may be retained for operational integrity and applicable legal obligations. Backup retention is
                        determined by the hosting deployment's backup policy.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Acceptable use</h2>
                    <p class="mt-2">
                        Do not attempt to access another tenant's workspace, interfere with service availability, bypass usage controls, or upload
                        unlawful content. Tenant administrators are responsible for account access, staff permissions, and the lawful collection of
                        data entered into their workspace.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Support and maintenance</h2>
                    <p class="mt-2">
                        Support channels and response targets are shown in the applicable plan. The operator may perform maintenance, security
                        updates, and feature changes. Material changes to pricing or plan limits will be communicated before they take effect where
                        required by law.
                    </p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Limitation of liability</h2>
                    <p class="mt-2">
                        To the extent permitted by law, CA-POS is provided without a guarantee that it will be uninterrupted or error-free. The tenant
                        remains responsible for maintaining required business, tax, and accounting records and for reviewing operational reports.
                        Nothing in these terms excludes liability that cannot lawfully be excluded.
                    </p>
                </div>
            </section>

            <p class="border-t pt-5 text-sm text-muted-foreground">
                Read the <a href="/legal/privacy" class="underline underline-offset-2">RA 10173 Privacy Notice</a> or
                <a href="/register" class="underline underline-offset-2">create a workspace</a>.
            </p>
        </main>
    </MarketingLayout>
</template>
