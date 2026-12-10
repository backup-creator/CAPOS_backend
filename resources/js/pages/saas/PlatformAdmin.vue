<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { reactive } from 'vue';

type Plan = {
    id: number; slug: string; name: string; monthly_price: string; annual_price: string;
    max_users: number | null; max_records_per_month: number; max_storage_mb: number;
    max_api_calls_per_day: number; reports_level: string; support_tier: string; uptime_sla: string;
};
type Tenant = {
    id: number; name: string; slug: string; status: string; store_mode: string; storage_used_bytes: number;
    subscriptions: Array<{ status: string; plan: Plan }>;
    usage_summary: { users: number; monthly_sales: number; storage_bytes: number; api_calls_today: number };
};
type Page<T> = { data: T[]; links: Array<{ url: string | null; label: string; active: boolean }> };
type PlanFields = {
    name: string;
    monthly_price: number;
    annual_price: number;
    max_users: number | null;
    max_records_per_month: number;
    max_storage_mb: number;
    max_api_calls_per_day: number;
    reports_level: string;
    support_tier: string;
    uptime_sla: string;
};
const props = defineProps<{
    tenants: Page<Tenant>;
    plans: Plan[];
    metrics: { active_tenants: number; monthly_recurring_revenue: number; storage_bytes: number; api_calls_today: number };
}>();

const planForms = reactive<Record<number, PlanFields>>(Object.fromEntries(props.plans.map((plan) => [plan.id, {
    name: plan.name,
    monthly_price: Number(plan.monthly_price),
    annual_price: Number(plan.annual_price),
    max_users: plan.max_users,
    max_records_per_month: plan.max_records_per_month,
    max_storage_mb: plan.max_storage_mb,
    max_api_calls_per_day: plan.max_api_calls_per_day,
    reports_level: plan.reports_level,
    support_tier: plan.support_tier,
    uptime_sla: plan.uptime_sla,
}])));
const peso = (value: number) => new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 0 }).format(value);
function savePlan(plan: Plan) {
    router.put(`/platform/plans/${plan.id}`, planForms[plan.id], { preserveScroll: true });
}
function toggleTenant(tenant: Tenant) {
    router.post(`/platform/tenants/${tenant.id}/toggle-status`, {}, { preserveScroll: true });
}
</script>

<template>
    <Head title="Platform control center" />
    <main class="mx-auto max-w-7xl space-y-8 px-5 py-8">
        <header class="flex flex-wrap items-center justify-between gap-4 border-b pb-5">
            <div><p class="text-sm font-medium text-muted-foreground">CA-POS · Platform</p><h1 class="text-3xl font-bold">Control center</h1></div>
            <button class="rounded-md border px-3 py-2 text-sm" @click="router.post('/logout')">Sign out</button>
        </header>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article v-for="metric in [
                { label: 'Active workspaces', value: metrics.active_tenants },
                { label: 'Estimated MRR', value: peso(metrics.monthly_recurring_revenue) },
                { label: 'Tenant storage', value: `${(metrics.storage_bytes / (1024 * 1024)).toFixed(1)} MB` },
                { label: 'API calls today', value: metrics.api_calls_today.toLocaleString() },
            ]" :key="metric.label" class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">{{ metric.label }}</p><p class="mt-2 text-2xl font-semibold">{{ metric.value }}</p></article>
        </section>

        <section class="space-y-4">
            <div><h2 class="text-xl font-semibold">Plans and entitlements</h2><p class="text-sm text-muted-foreground">Plan prices and limits are stored centrally here. Billing simulation never contacts a payment provider.</p></div>
            <article v-for="plan in plans" :key="plan.id" class="rounded-xl border bg-card p-5">
                <form class="grid gap-3 md:grid-cols-4" @submit.prevent="savePlan(plan)">
                    <label class="grid gap-1 text-sm">Plan name<input v-model="planForms[plan.id].name" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Monthly price (₱)<input v-model.number="planForms[plan.id].monthly_price" type="number" min="0" step="0.01" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Annual price (₱)<input v-model.number="planForms[plan.id].annual_price" type="number" min="0" step="0.01" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Max users (empty = unlimited)<input v-model.number="planForms[plan.id].max_users" type="number" min="1" class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Sales / month<input v-model.number="planForms[plan.id].max_records_per_month" type="number" min="0" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Storage (MB)<input v-model.number="planForms[plan.id].max_storage_mb" type="number" min="1" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">API calls / day<input v-model.number="planForms[plan.id].max_api_calls_per_day" type="number" min="0" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Reports<select v-model="planForms[plan.id].reports_level" class="rounded border bg-background px-3 py-2"><option value="basic">Basic</option><option value="full">Full</option></select></label>
                    <label class="grid gap-1 text-sm">Support tier<input v-model="planForms[plan.id].support_tier" required class="rounded border bg-background px-3 py-2"></label>
                    <label class="grid gap-1 text-sm">Uptime SLA<input v-model="planForms[plan.id].uptime_sla" required class="rounded border bg-background px-3 py-2"></label>
                    <button class="self-end rounded-md bg-primary px-4 py-2 text-sm text-primary-foreground md:col-span-4">Save {{ plan.slug }} plan</button>
                </form>
            </article>
        </section>

        <section class="space-y-4">
            <div><h2 class="text-xl font-semibold">Tenants</h2><p class="text-sm text-muted-foreground">Plan, usage and access state for each workspace.</p></div>
            <div class="overflow-x-auto rounded-xl border bg-card p-4">
                <table class="w-full min-w-[900px] text-left text-sm">
                    <thead class="border-b text-muted-foreground"><tr><th class="py-2">Workspace</th><th>Plan / status</th><th>Usage</th><th>Access</th></tr></thead>
                    <tbody class="divide-y">
                        <tr v-for="tenant in tenants.data" :key="tenant.id">
                            <td class="py-3"><strong>{{ tenant.name }}</strong><div class="text-xs text-muted-foreground">{{ tenant.slug }} · {{ tenant.store_mode }}</div></td>
                            <td>{{ tenant.subscriptions[0]?.plan.name || 'No plan' }}<div class="capitalize text-xs text-muted-foreground">{{ tenant.subscriptions[0]?.status || '—' }}</div></td>
                            <td>{{ tenant.usage_summary.users }} users · {{ tenant.usage_summary.monthly_sales }} sales · {{ (tenant.usage_summary.storage_bytes / 1048576).toFixed(1) }} MB · {{ tenant.usage_summary.api_calls_today }} API</td>
                            <td><button class="rounded border px-3 py-1.5 text-xs" @click="toggleTenant(tenant)">{{ tenant.status === 'active' ? 'Suspend' : 'Reactivate' }}</button></td>
                        </tr>
                    </tbody>
                </table>
                <nav class="mt-4 flex gap-2"><button v-for="link in tenants.links" :key="link.label" :disabled="!link.url" class="rounded border px-3 py-1 text-sm disabled:opacity-40" @click="link.url && router.get(link.url)">{{ link.label.replace('&laquo;', '‹').replace('&raquo;', '›') }}</button></nav>
            </div>
        </section>
    </main>
</template>
