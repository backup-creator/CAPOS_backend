<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { apiFetch } from '@/lib/api';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

type Plan = {
    code: string;
    name: string;
    monthly_price_centavos: number;
    annual_price_centavos: number;
    store_addon_monthly_price_centavos?: number;
    trial_days: number;
    limits: Record<string, number | null>;
    features: Record<string, boolean>;
    sla_target: string | null;
    support_tier: string;
};
type Subscription = {
    plan_code: string;
    status: string;
    billing_cycle: string;
    trial_ends_at: string | null;
    current_period_end: string | null;
    grace_period_ends_at: string | null;
    cancel_at_period_end: boolean;
    cancelled_at: string | null;
} | null;
type UsageResponse = {
    plan: Plan;
    subscription: Subscription;
    usage: Record<string, number>;
    limits: Record<string, number | null>;
};
type Invoice = {
    id: number;
    invoice_number: string;
    plan_code: string;
    billing_cycle: string;
    amount_centavos: number;
    status: string;
    issued_at: string;
    paid_at: string | null;
    metadata_json: { type?: string; quantity?: number } | null;
};
type ApiError = {
    message?: string;
    error?: { message?: string };
    errors?: Record<string, string[]>;
};

defineProps<{
    tenant: { name: string; status: string };
    sandboxEnabled: boolean;
}>();
const plans = ref<Plan[]>([]);
const usageData = ref<UsageResponse | null>(null);
const invoices = ref<Invoice[]>([]);
const loading = ref(true);
const processing = ref(false);
const pageError = ref('');
const actionError = ref('');
const actionMessage = ref('');
const billingCycle = ref<'monthly' | 'annual'>('monthly');
const storeAddonQuantity = ref(1);
const checkoutOpen = ref(false);
const downgradeOpen = ref(false);
const cancelOpen = ref(false);
const deleteOpen = ref(false);
const selectedPlan = ref<Plan | null>(null);
const checkoutInvoice = ref<Invoice | null>(null);
const deleteConfirmation = ref('');

const subscription = computed(() => usageData.value?.subscription ?? null);
const currentPlanCode = computed(() => usageData.value?.plan.code ?? 'starter_free');
const currentPlanName = computed(() => usageData.value?.plan.name ?? 'Cloud Starter Free');
const activeStoreAddons = computed(() => {
    const included = usageData.value?.plan.limits.max_stores ?? 0;
    const available = usageData.value?.limits.max_stores ?? included;

    return Math.max(0, available - included);
});
const storeAddonPrice = computed(() => plans.value.find((plan) => plan.code === 'cloud_premium')?.store_addon_monthly_price_centavos ?? 0);
const usageRows = computed(() => {
    const usage = usageData.value?.usage ?? {};
    const limits = usageData.value?.limits ?? {};

    return [
        { label: 'Business workspaces', used: usage.workspaces ?? 0, limit: limits.max_workspaces ?? null },
        { label: 'Store locations', used: usage.stores ?? 0, limit: limits.max_stores ?? null },
        { label: 'Users', used: usage.users ?? 0, limit: limits.max_users ?? null },
        { label: 'Active SKUs', used: usage.active_skus ?? 0, limit: limits.max_skus ?? null },
        { label: 'API Calls Today', used: usage.api_calls_today ?? 0, limit: limits.api_calls_per_day ?? null },
    ];
});

function peso(centavos: number): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(centavos / 100);
}

function dateLabel(value: string | null): string {
    return value ? new Date(value).toLocaleString() : '—';
}

function displayLimit(value: number | null): string {
    return value === null ? 'Unlimited' : value.toLocaleString();
}

function progressWidth(used: number, limit: number | null): string {
    return limit === null ? '0%' : `${Math.min(100, Math.round((used / Math.max(limit, 1)) * 100))}%`;
}

function planLabel(code: string): string {
    return plans.value.find((plan) => plan.code === code)?.name ?? code.replaceAll('_', ' ');
}

function invoiceLabel(invoice: Invoice): string {
    return invoice.metadata_json?.type === 'store_addon' ? `Store add-on × ${invoice.metadata_json.quantity ?? 1}` : planLabel(invoice.plan_code);
}

function isDowngrade(plan: Plan): boolean {
    const currentIndex = plans.value.findIndex((item) => item.code === currentPlanCode.value);
    const selectedIndex = plans.value.findIndex((item) => item.code === plan.code);

    return selectedIndex >= 0 && currentIndex >= 0 && selectedIndex < currentIndex;
}

function errorMessage(error: ApiError): string {
    const validationMessage = Object.values(error.errors ?? {}).flat()[0];

    return error.error?.message ?? validationMessage ?? error.message ?? 'The request could not be completed.';
}

async function requestJson<T>(url: string, init: RequestInit = {}): Promise<T> {
    const response = await apiFetch(url, init);
    const body = (await response.json()) as T & ApiError;
    if (!response.ok) {
        throw new Error(errorMessage(body));
    }

    return body;
}

async function loadData(): Promise<void> {
    loading.value = true;
    pageError.value = '';
    try {
        const [planResponse, usageResponse, invoiceResponse] = await Promise.all([
            requestJson<{ plans: Plan[] }>('/api/v1/plans'),
            requestJson<UsageResponse>('/api/v1/tenant/usage'),
            requestJson<{ invoices: Invoice[] }>('/api/v1/billing/invoices'),
        ]);
        if (!Array.isArray(planResponse.plans) || !Array.isArray(invoiceResponse.invoices)) {
            throw new Error('The Cloud plan or invoice catalog response is invalid.');
        }
        plans.value = planResponse.plans;
        usageData.value = usageResponse;
        invoices.value = invoiceResponse.invoices;
    } catch (error) {
        pageError.value = error instanceof Error ? error.message : 'Unable to load billing details.';
    } finally {
        loading.value = false;
    }
}

function openPlanAction(plan: Plan): void {
    if (plan.code === currentPlanCode.value) return;

    selectedPlan.value = plan;
    actionError.value = '';
    actionMessage.value = '';
    if (isDowngrade(plan)) {
        downgradeOpen.value = true;
        return;
    }

    void startCheckout(plan);
}

async function startCheckout(plan: Plan): Promise<void> {
    processing.value = true;
    pageError.value = '';
    actionError.value = '';
    try {
        const result = await requestJson<{ invoice: Invoice }>('/api/v1/billing/checkout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ plan_code: plan.code, billing_cycle: billingCycle.value }),
        });
        checkoutInvoice.value = result.invoice;
        checkoutOpen.value = true;
        await loadData();
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to create a sandbox invoice.';
    } finally {
        processing.value = false;
    }
}

async function startStoreAddonCheckout(): Promise<void> {
    processing.value = true;
    actionError.value = '';
    try {
        const result = await requestJson<{ invoice: Invoice }>('/api/v1/billing/store-addons/checkout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ quantity: storeAddonQuantity.value }),
        });
        checkoutInvoice.value = result.invoice;
        checkoutOpen.value = true;
        await loadData();
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to create a store add-on invoice.';
    } finally {
        processing.value = false;
    }
}

async function simulatePayment(outcome: 'succeeded' | 'failed'): Promise<void> {
    if (!checkoutInvoice.value) return;

    processing.value = true;
    actionError.value = '';
    const isStoreAddon = checkoutInvoice.value.metadata_json?.type === 'store_addon';
    try {
        await requestJson('/api/v1/billing/checkout/simulate', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ invoice_id: checkoutInvoice.value.id, outcome }),
        });
        actionMessage.value = isStoreAddon
            ? outcome === 'succeeded'
                ? 'Sandbox payment succeeded. The additional store locations are active for one month. No real payment was collected.'
                : 'Sandbox payment failed. No additional store locations were added; your base subscription is unchanged.'
            : outcome === 'succeeded'
              ? 'Sandbox payment succeeded. Your plan is now active.'
              : 'Sandbox payment failed. The subscription is past due and its grace period has started.';
        checkoutOpen.value = false;
        checkoutInvoice.value = null;
        await loadData();
        router.reload({ only: ['saasStatus'], preserveScroll: true });
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to simulate this payment outcome.';
    } finally {
        processing.value = false;
    }
}

async function confirmDowngrade(): Promise<void> {
    if (!selectedPlan.value) return;

    processing.value = true;
    actionError.value = '';
    try {
        await requestJson('/api/v1/billing/downgrade', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ plan_code: selectedPlan.value.code }),
        });
        downgradeOpen.value = false;
        actionMessage.value = `Plan changed to ${selectedPlan.value.name}. Historical sales and products remain intact.`;
        await loadData();
        router.reload({ only: ['saasStatus'], preserveScroll: true });
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to change the plan.';
    } finally {
        processing.value = false;
    }
}

async function confirmCancellation(): Promise<void> {
    processing.value = true;
    actionError.value = '';
    try {
        await requestJson('/api/v1/billing/cancel', { method: 'POST' });
        cancelOpen.value = false;
        actionMessage.value = 'Cancellation is scheduled. Historical sales and products remain intact.';
        await loadData();
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to schedule cancellation.';
    } finally {
        processing.value = false;
    }
}

async function deleteTenant(): Promise<void> {
    if (deleteConfirmation.value !== 'DELETE_TENANT') return;

    processing.value = true;
    actionError.value = '';
    try {
        await requestJson('/api/v1/tenant/account', {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ confirm: deleteConfirmation.value }),
        });
        router.post(
            route('logout'),
            {},
            {
                onFinish: () => {
                    window.location.href = '/';
                },
            },
        );
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to delete the tenant account.';
    } finally {
        processing.value = false;
    }
}

onMounted(loadData);
</script>

<template>
    <Head title="Billing & Plan" />
    <AppLayout :breadcrumbs="[{ title: 'Billing & Plan', href: '/billing' }]">
        <main class="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-semibold">Billing &amp; Plan</h1>
                    <p class="text-sm text-muted-foreground">{{ tenant.name }} · Cloud subscription · Test Mode — No Real Payment Processed</p>
                </div>
                <div class="flex flex-wrap gap-3 text-sm">
                    <Link href="/legal/terms" class="underline underline-offset-2">Terms</Link>
                    <Link href="/legal/privacy" class="underline underline-offset-2">Privacy notice</Link>
                </div>
            </header>

            <p v-if="pageError" class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive" role="alert">
                {{ pageError }}
            </p>
            <p
                v-if="actionMessage"
                class="rounded-xl border border-emerald-300 bg-emerald-50 p-4 text-sm text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-100"
                role="status"
            >
                {{ actionMessage }}
            </p>
            <p v-if="actionError" class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive" role="alert">
                {{ actionError }}
            </p>

            <p v-if="loading" class="rounded-xl border p-6 text-sm text-muted-foreground">Loading your plan and usage...</p>
            <template v-else-if="usageData">
                <section class="grid gap-4 lg:grid-cols-[1fr_2fr]">
                    <article class="space-y-4 rounded-xl border bg-card p-5">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <p class="text-sm text-muted-foreground">Current plan</p>
                                <h2 class="mt-1 text-2xl font-semibold">{{ currentPlanName }}</h2>
                            </div>
                            <span class="rounded-full border px-3 py-1 text-sm font-medium capitalize">{{
                                subscription?.status ?? 'not configured'
                            }}</span>
                        </div>
                        <dl class="grid gap-2 text-sm">
                            <div class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Billing cycle</dt>
                                <dd class="capitalize">{{ subscription?.billing_cycle ?? '—' }}</dd>
                            </div>
                            <div v-if="subscription?.trial_ends_at" class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Trial ends</dt>
                                <dd>{{ dateLabel(subscription.trial_ends_at) }}</dd>
                            </div>
                            <div v-else class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Renewal / period end</dt>
                                <dd>{{ dateLabel(subscription?.current_period_end ?? null) }}</dd>
                            </div>
                            <div v-if="subscription?.grace_period_ends_at" class="flex justify-between gap-3">
                                <dt class="text-muted-foreground">Grace period ends</dt>
                                <dd>{{ dateLabel(subscription.grace_period_ends_at) }}</dd>
                            </div>
                            <div
                                v-if="subscription?.cancel_at_period_end"
                                class="rounded-lg bg-amber-50 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-100"
                            >
                                Cancellation is scheduled for the end of the current period.
                            </div>
                        </dl>
                        <button
                            v-if="subscription && currentPlanCode !== 'starter_free' && !subscription.cancel_at_period_end"
                            type="button"
                            class="min-h-11 rounded-md border px-4 py-2 text-sm font-medium"
                            @click="
                                cancelOpen = true;
                                actionError = '';
                            "
                        >
                            Cancel subscription
                        </button>
                    </article>

                    <article class="space-y-4 rounded-xl border bg-card p-5">
                        <div>
                            <h2 class="font-semibold">Live usage</h2>
                            <p class="text-sm text-muted-foreground">Current usage compared with {{ currentPlanName }} limits.</p>
                        </div>
                        <div v-for="row in usageRows" :key="row.label" class="space-y-2">
                            <div class="flex justify-between gap-3 text-sm">
                                <span>{{ row.label }}</span>
                                <strong>{{ row.used.toLocaleString() }} / {{ displayLimit(row.limit) }}</strong>
                            </div>
                            <div class="h-2 overflow-hidden rounded-full bg-muted" :aria-label="`${row.label} usage`">
                                <div
                                    v-if="row.limit !== null"
                                    class="h-full rounded-full bg-primary"
                                    :style="{ width: progressWidth(row.used, row.limit) }"
                                ></div>
                            </div>
                        </div>
                    </article>
                </section>

                <section class="space-y-4 rounded-xl border bg-card p-5">
                    <div class="flex flex-wrap items-end justify-between gap-4">
                        <div>
                            <h2 class="text-lg font-semibold">Choose a Cloud subscription</h2>
                            <p class="text-sm text-muted-foreground">
                                Upgrades are fulfilled through the signed sandbox webhook flow. No card details are requested.
                            </p>
                        </div>
                        <label class="grid gap-1 text-sm">
                            Billing cycle
                            <select v-model="billingCycle" class="min-h-11 rounded-md border bg-background px-3">
                                <option value="monthly">Monthly</option>
                                <option value="annual">Annual</option>
                            </select>
                        </label>
                    </div>
                    <p v-if="!sandboxEnabled" class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" role="status">
                        Sandbox checkout is disabled for this deployment.
                    </p>
                    <div class="grid gap-4 lg:grid-cols-3">
                        <article
                            v-for="plan in plans"
                            :key="plan.code"
                            class="flex flex-col rounded-xl border p-4"
                            :class="plan.code === currentPlanCode ? 'border-primary ring-1 ring-primary' : ''"
                        >
                            <div class="flex items-start justify-between gap-3">
                                <h3 class="font-semibold">{{ plan.name }}</h3>
                                <span
                                    v-if="plan.code === currentPlanCode"
                                    class="rounded-full bg-primary/10 px-2 py-1 text-xs font-medium text-primary"
                                    >Current</span
                                >
                            </div>
                            <p class="mt-3 text-2xl font-bold">
                                {{ peso(billingCycle === 'annual' ? plan.annual_price_centavos : plan.monthly_price_centavos) }}
                                <span class="text-sm font-normal text-muted-foreground">/ {{ billingCycle === 'annual' ? 'year' : 'month' }}</span>
                            </p>
                            <ul class="mt-4 flex-1 space-y-2 text-sm text-muted-foreground">
                                <li>{{ displayLimit(plan.limits.max_users ?? null) }} users</li>
                                <li>{{ displayLimit(plan.limits.max_stores ?? null) }} locations included</li>
                                <li v-if="plan.store_addon_monthly_price_centavos">
                                    Additional location: {{ peso(plan.store_addon_monthly_price_centavos) }} / month
                                </li>
                                <li>{{ displayLimit(plan.limits.max_skus ?? null) }} active SKUs</li>
                                <li>{{ displayLimit(plan.limits.api_calls_per_day ?? null) }} API calls / day</li>
                                <li>{{ displayLimit(plan.limits.storage_mb ?? null) }} storage MB</li>
                                <li>{{ plan.trial_days ? `${plan.trial_days} day trial` : 'No free trial' }}</li>
                                <li>{{ plan.sla_target ?? 'No SLA target' }} · {{ plan.support_tier }}</li>
                                <li v-for="(enabled, feature) in plan.features" :key="feature">
                                    {{ String(feature).replaceAll('_', ' ') }}: {{ enabled ? 'included' : 'not included' }}
                                </li>
                            </ul>
                            <button
                                type="button"
                                class="mt-5 min-h-11 rounded-md border px-4 py-2 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-50"
                                :disabled="processing || plan.code === currentPlanCode || (!sandboxEnabled && plan.code !== 'starter_free')"
                                @click="openPlanAction(plan)"
                            >
                                {{ plan.code === currentPlanCode ? 'Current plan' : isDowngrade(plan) ? 'Change plan' : 'Upgrade / Pay (Sandbox)' }}
                            </button>
                        </article>
                    </div>
                </section>

                <section v-if="currentPlanCode === 'cloud_premium'" class="space-y-4 rounded-xl border bg-card p-5">
                    <div>
                        <h2 class="text-lg font-semibold">Additional store locations</h2>
                        <p class="text-sm text-muted-foreground">
                            Premium includes 3 locations across your business workspaces. Each extra location is
                            {{ peso(storeAddonPrice) }} per month.
                        </p>
                        <p v-if="activeStoreAddons" class="mt-1 text-sm text-muted-foreground">
                            Active paid locations: {{ activeStoreAddons }}. Add-ons last one month and do not renew automatically in Test Mode.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-end gap-3">
                        <label class="grid gap-1 text-sm">
                            Locations to add
                            <input
                                v-model.number="storeAddonQuantity"
                                type="number"
                                min="1"
                                max="1000"
                                step="1"
                                class="min-h-11 w-36 rounded-md border bg-background px-3"
                            />
                        </label>
                        <p class="text-sm text-muted-foreground">Total for one month: {{ peso(storeAddonPrice * storeAddonQuantity) }}</p>
                        <button
                            type="button"
                            class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:cursor-not-allowed disabled:opacity-50"
                            :disabled="
                                processing ||
                                !sandboxEnabled ||
                                !Number.isInteger(storeAddonQuantity) ||
                                storeAddonQuantity < 1 ||
                                storeAddonQuantity > 1000
                            "
                            @click="startStoreAddonCheckout"
                        >
                            Add locations (Test Mode)
                        </button>
                    </div>
                    <p v-if="!sandboxEnabled" class="text-sm text-amber-800 dark:text-amber-200" role="status">
                        Add-on checkout is disabled for this deployment.
                    </p>
                </section>

                <section class="space-y-3 rounded-xl border bg-card p-5">
                    <div>
                        <h2 class="text-lg font-semibold">Invoice &amp; payment history</h2>
                        <p class="text-sm text-muted-foreground">Sandbox invoices only; no real payment method is stored.</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full min-w-[760px] text-left text-sm">
                            <thead class="border-b text-muted-foreground">
                                <tr>
                                    <th class="py-2">Invoice</th>
                                    <th>Plan</th>
                                    <th>Cycle</th>
                                    <th>Amount</th>
                                    <th>Status</th>
                                    <th>Issued</th>
                                    <th>Paid</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="invoice in invoices" :key="invoice.id">
                                    <td class="py-3 font-medium">{{ invoice.invoice_number }}</td>
                                    <td>{{ invoiceLabel(invoice) }}</td>
                                    <td class="capitalize">{{ invoice.billing_cycle }}</td>
                                    <td>{{ peso(invoice.amount_centavos) }}</td>
                                    <td>
                                        <span class="rounded-full border px-2 py-1 capitalize">{{ invoice.status }}</span>
                                    </td>
                                    <td>{{ dateLabel(invoice.issued_at) }}</td>
                                    <td>{{ dateLabel(invoice.paid_at) }}</td>
                                </tr>
                                <tr v-if="!invoices.length">
                                    <td colspan="7" class="py-6 text-center text-muted-foreground">No invoices yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="space-y-4 rounded-xl border border-rose-300 bg-rose-50/50 p-5 dark:border-rose-900 dark:bg-rose-950/30">
                    <div>
                        <h2 class="font-semibold text-rose-900 dark:text-rose-100">Data ownership and account controls</h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Export your records or delete this tenant account. Deletion anonymizes credentials and revokes tokens; historical products
                            and sales are preserved.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <a
                            href="/api/v1/tenant/export-data"
                            class="inline-flex min-h-11 items-center rounded-md border bg-background px-4 py-2 text-sm font-medium"
                            >Download Tenant Data Export (JSON)</a
                        >
                        <button
                            type="button"
                            class="min-h-11 rounded-md border border-rose-700 px-4 py-2 text-sm font-semibold text-rose-800 dark:text-rose-100"
                            @click="
                                deleteOpen = true;
                                actionError = '';
                                deleteConfirmation = '';
                            "
                        >
                            Delete Tenant Account
                        </button>
                    </div>
                </section>
            </template>
            <footer class="flex flex-wrap justify-center gap-4 border-t pt-5 text-sm text-muted-foreground">
                <Link href="/legal/terms" class="underline underline-offset-2">Terms of Service</Link>
                <Link href="/legal/privacy" class="underline underline-offset-2">RA 10173 Privacy Notice</Link>
            </footer>
        </main>

        <div v-if="checkoutOpen && checkoutInvoice" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation">
            <section
                class="w-full max-w-lg space-y-4 rounded-xl border bg-background p-6 shadow-xl"
                role="dialog"
                aria-modal="true"
                aria-labelledby="checkout-title"
            >
                <div>
                    <h2 id="checkout-title" class="text-xl font-semibold">Test Mode — No Real Payment Processed</h2>
                    <p class="mt-2 text-sm text-muted-foreground">
                        Invoice {{ checkoutInvoice.invoice_number }} · {{ invoiceLabel(checkoutInvoice) }} ·
                        {{ peso(checkoutInvoice.amount_centavos) }}
                    </p>
                    <p class="mt-2 text-sm">Choose a simulated outcome. No card or bank information is collected.</p>
                </div>
                <p v-if="actionError" class="text-sm text-destructive" role="alert">{{ actionError }}</p>
                <div class="flex flex-wrap justify-end gap-3">
                    <button type="button" class="min-h-11 rounded-md border px-4 py-2 text-sm" :disabled="processing" @click="checkoutOpen = false">
                        Close
                    </button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md border border-rose-700 px-4 py-2 text-sm font-medium text-rose-800 disabled:opacity-50"
                        :disabled="processing"
                        @click="simulatePayment('failed')"
                    >
                        Simulate Payment Failed
                    </button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-50"
                        :disabled="processing"
                        @click="simulatePayment('succeeded')"
                    >
                        Simulate Payment Succeeded
                    </button>
                </div>
            </section>
        </div>

        <div v-if="downgradeOpen && selectedPlan" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation">
            <section
                class="w-full max-w-lg space-y-4 rounded-xl border bg-background p-6 shadow-xl"
                role="dialog"
                aria-modal="true"
                aria-labelledby="downgrade-title"
            >
                <div>
                    <h2 id="downgrade-title" class="text-xl font-semibold">Change to {{ selectedPlan.name }}?</h2>
                    <p class="mt-2 text-sm leading-6 text-muted-foreground">
                        This changes plan entitlements. Under the Zero Data Hostage policy, historical sales and products are not deleted.
                    </p>
                </div>
                <p v-if="actionError" class="text-sm text-destructive" role="alert">{{ actionError }}</p>
                <div class="flex justify-end gap-3">
                    <button type="button" class="min-h-11 rounded-md border px-4 py-2 text-sm" @click="downgradeOpen = false">
                        Keep current plan
                    </button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-50"
                        :disabled="processing"
                        @click="confirmDowngrade"
                    >
                        Confirm downgrade
                    </button>
                </div>
            </section>
        </div>

        <div v-if="cancelOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation">
            <section
                class="w-full max-w-lg space-y-4 rounded-xl border bg-background p-6 shadow-xl"
                role="dialog"
                aria-modal="true"
                aria-labelledby="cancel-title"
            >
                <div>
                    <h2 id="cancel-title" class="text-xl font-semibold">Cancel subscription?</h2>
                    <p class="mt-2 text-sm leading-6 text-muted-foreground">
                        Cancellation is scheduled for the end of the current period. The Zero Data Hostage policy preserves historical sales and
                        products.
                    </p>
                </div>
                <p v-if="actionError" class="text-sm text-destructive" role="alert">{{ actionError }}</p>
                <div class="flex justify-end gap-3">
                    <button type="button" class="min-h-11 rounded-md border px-4 py-2 text-sm" @click="cancelOpen = false">Keep subscription</button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md bg-rose-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        :disabled="processing"
                        @click="confirmCancellation"
                    >
                        Confirm cancellation
                    </button>
                </div>
            </section>
        </div>

        <div v-if="deleteOpen" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation">
            <section
                class="w-full max-w-lg space-y-4 rounded-xl border bg-background p-6 shadow-xl"
                role="dialog"
                aria-modal="true"
                aria-labelledby="delete-title"
            >
                <div>
                    <h2 id="delete-title" class="text-xl font-semibold text-rose-800 dark:text-rose-100">Delete tenant account</h2>
                    <p class="mt-2 text-sm leading-6 text-muted-foreground">
                        This immediately disables the tenant, anonymizes user credentials, and revokes tokens. Historical sales and products remain
                        preserved. This action cannot be undone.
                    </p>
                </div>
                <label class="grid gap-2 text-sm font-medium">
                    Type DELETE_TENANT to confirm
                    <input v-model="deleteConfirmation" autocomplete="off" class="min-h-11 rounded-md border bg-background px-3" required />
                </label>
                <p v-if="actionError" class="text-sm text-destructive" role="alert">{{ actionError }}</p>
                <div class="flex justify-end gap-3">
                    <button type="button" class="min-h-11 rounded-md border px-4 py-2 text-sm" @click="deleteOpen = false">Cancel</button>
                    <button
                        type="button"
                        class="min-h-11 rounded-md bg-rose-700 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                        :disabled="processing || deleteConfirmation !== 'DELETE_TENANT'"
                        @click="deleteTenant"
                    >
                        Delete tenant
                    </button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
