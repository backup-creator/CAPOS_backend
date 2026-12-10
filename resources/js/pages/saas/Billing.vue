<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';

type Plan = {
    id: number;
    slug: string;
    name: string;
    monthly_price: string;
    annual_price: string;
    max_users: number | null;
    max_records_per_month: number;
    max_storage_mb: number;
    max_api_calls_per_day: number;
    reports_level: string;
    support_tier: string;
    uptime_sla: string;
    trial_days: number;
    available_modules: string[];
};
type Preset = { label: string; description: string; icon: string; modules: string[] };
type Subscription = {
    status: string;
    billing_cycle: string;
    current_period_end: string | null;
    trial_ends_at: string | null;
    cancel_at_period_end: boolean;
    plan: Plan;
} | null;
type Invoice = { uuid: string; description: string; amount: string; status: string; created_at: string };

const props = defineProps<{
    tenant: { name: string; status: string };
    subscription: Subscription;
    plans: Plan[];
    presets: Record<string, Preset>;
    usage: { users: number; monthly_sales: number; storage_bytes: number; api_calls_today: number };
    invoices: Invoice[];
}>();

const planForm = useForm({ plan: props.subscription?.plan.slug || 'free', billing_cycle: 'monthly', simulate_result: 'success' });
const deleteForm = useForm({ password: '', confirmation: '' });
const byteFormat = (bytes: number) => {
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
};
const peso = (value: string | number) => new Intl.NumberFormat('en-PH', {
    style: 'currency',
    currency: 'PHP',
    maximumFractionDigits: 0,
}).format(Number(value));
const planTypeLabels = (plan: Plan) => plan.available_modules.map((module) => props.presets[module]?.label ?? module);
function choosePlan(plan: Plan) {
    planForm.plan = plan.slug;
    planForm.post('/billing/plan', { preserveScroll: true });
}
function cancelPlan() {
    router.post('/billing/cancel', {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Plan & Billing" />
    <AppLayout :breadcrumbs="[{ title: 'Plan & Billing', href: '/billing' }]">
        <main class="mx-auto max-w-6xl space-y-6 p-4 md:p-6">
            <header>
                <h1 class="text-2xl font-semibold">Plan & billing</h1>
                <p class="text-sm text-muted-foreground">{{ tenant.name }} · Sandbox billing only; no real payments are collected.</p>
            </header>

            <section class="grid gap-4 md:grid-cols-2">
                <article class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Current plan</p>
                    <h2 class="mt-1 text-2xl font-semibold">{{ subscription?.plan.name || 'No plan' }}</h2>
                    <p class="mt-2 capitalize">{{ subscription?.status || 'not configured' }} · {{ subscription?.billing_cycle || '—' }}</p>
                    <p v-if="subscription?.trial_ends_at" class="mt-1 text-sm text-muted-foreground">Trial ends {{ new Date(subscription.trial_ends_at).toLocaleDateString() }}</p>
                    <p v-else-if="subscription?.current_period_end" class="mt-1 text-sm text-muted-foreground">Current period ends {{ new Date(subscription.current_period_end).toLocaleDateString() }}</p>
                    <p v-if="subscription?.cancel_at_period_end" class="mt-2 text-sm text-amber-700">Cancellation is scheduled at period end.</p>
                    <button v-if="subscription && subscription.plan.slug !== 'free' && !subscription.cancel_at_period_end" class="mt-4 rounded-md border px-3 py-2 text-sm" @click="cancelPlan">Schedule cancellation</button>
                </article>
                <article class="rounded-xl border bg-card p-5">
                    <h2 class="font-semibold">Current usage</h2>
                    <dl class="mt-3 grid grid-cols-2 gap-3 text-sm">
                        <div><dt class="text-muted-foreground">Staff accounts</dt><dd class="font-semibold">{{ usage.users }}</dd></div>
                        <div><dt class="text-muted-foreground">Sales this month</dt><dd class="font-semibold">{{ usage.monthly_sales.toLocaleString() }}</dd></div>
                        <div><dt class="text-muted-foreground">Workspace storage</dt><dd class="font-semibold">{{ byteFormat(usage.storage_bytes) }}</dd></div>
                        <div><dt class="text-muted-foreground">API calls today</dt><dd class="font-semibold">{{ usage.api_calls_today.toLocaleString() }}</dd></div>
                    </dl>
                </article>
            </section>

            <section class="rounded-xl border bg-card p-5">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                    <div><h2 class="text-lg font-semibold">Choose a plan</h2><p class="text-sm text-muted-foreground">Compare usage limits and available business types. Any checkout result is simulated and recorded as a sandbox invoice.</p></div>
                    <div class="grid gap-1 text-sm">
                        <label for="billing-cycle">Billing cycle</label>
                        <select id="billing-cycle" v-model="planForm.billing_cycle" class="rounded-md border bg-background px-3 py-2">
                            <option value="monthly">Monthly</option><option value="annual">Annual</option>
                        </select>
                    </div>
                </div>
                <label class="mt-4 flex items-center gap-2 text-sm">
                    <input v-model="planForm.simulate_result" type="checkbox" true-value="failure" false-value="success">
                    Simulate a failed sandbox payment (3-day grace period)
                </label>
                <div class="mt-5 grid gap-4 lg:grid-cols-3">
                    <article v-for="plan in plans" :key="plan.id" class="flex flex-col rounded-lg border p-4">
                        <h3 class="font-semibold">{{ plan.name }}</h3>
                        <p class="mt-2 text-2xl font-bold">{{ peso(planForm.billing_cycle === 'annual' ? plan.annual_price : plan.monthly_price) }}
                            <span class="text-sm font-normal text-muted-foreground">/ {{ planForm.billing_cycle === 'annual' ? 'year' : 'month' }}</span>
                        </p>
                        <ul class="mt-4 flex-1 space-y-2 text-sm text-muted-foreground">
                            <li>{{ plan.max_users ?? 'Unlimited' }} staff</li>
                            <li>{{ Number(plan.max_records_per_month).toLocaleString() }} sales / month</li>
                            <li>{{ plan.max_storage_mb >= 1024 ? `${(plan.max_storage_mb / 1024).toFixed(0)} GB` : `${plan.max_storage_mb} MB` }} storage</li>
                            <li>{{ Number(plan.max_api_calls_per_day).toLocaleString() }} API calls / day</li>
                            <li>{{ plan.reports_level === 'full' ? 'Full' : 'Basic' }} reports · {{ plan.support_tier }} support</li>
                            <li><span class="font-medium text-foreground">Business types:</span> {{ planTypeLabels(plan).join(', ') || 'None configured' }}</li>
                        </ul>
                        <button class="mt-5 rounded-md border px-3 py-2 text-sm font-medium disabled:opacity-50" :disabled="planForm.processing" @click="choosePlan(plan)">
                            Select {{ plan.name }}
                        </button>
                    </article>
                </div>
            </section>

            <section class="rounded-xl border bg-card p-5">
                <h2 class="text-lg font-semibold">Sandbox invoices</h2>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full min-w-[560px] text-left text-sm">
                        <thead class="border-b text-muted-foreground"><tr><th class="py-2">Date</th><th>Description</th><th>Amount</th><th>Status</th></tr></thead>
                        <tbody class="divide-y">
                            <tr v-for="invoice in invoices" :key="invoice.uuid">
                                <td class="py-3">{{ new Date(invoice.created_at).toLocaleDateString() }}</td><td>{{ invoice.description }}</td>
                                <td>{{ peso(invoice.amount) }}</td><td class="capitalize">{{ invoice.status }}</td>
                            </tr>
                            <tr v-if="!invoices.length"><td colspan="4" class="py-5 text-muted-foreground">No invoices yet.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="rounded-xl border border-rose-200 bg-rose-50/50 p-5">
                <h2 class="font-semibold text-rose-900">Export or delete workspace data</h2>
                <p class="mt-1 text-sm text-muted-foreground">Download operational data, or disable this workspace and queue deletion after a 30-day recovery period.</p>
                <div class="mt-4 flex flex-wrap gap-3">
                    <a href="/account/export?format=json" class="rounded-md border bg-background px-3 py-2 text-sm">Download JSON</a>
                    <a href="/account/export?format=csv" class="rounded-md border bg-background px-3 py-2 text-sm">Download CSV</a>
                </div>
                <form class="mt-5 grid gap-3 sm:grid-cols-3" @submit.prevent="deleteForm.delete('/account')">
                    <label class="grid gap-1 text-sm">Confirm password<input v-model="deleteForm.password" type="password" autocomplete="current-password" required class="rounded-md border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Type DELETE<input v-model="deleteForm.confirmation" required class="rounded-md border bg-background px-3 py-2"></label>
                    <button class="self-end rounded-md bg-rose-700 px-3 py-2 text-sm font-medium text-white" :disabled="deleteForm.processing">Request deletion</button>
                    <p v-if="deleteForm.errors.password" class="text-sm text-rose-800">{{ deleteForm.errors.password }}</p>
                    <p v-if="deleteForm.errors.confirmation" class="text-sm text-rose-800">{{ deleteForm.errors.confirmation }}</p>
                </form>
            </section>
        </main>
    </AppLayout>
</template>
