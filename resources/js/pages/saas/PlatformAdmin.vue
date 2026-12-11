<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { apiFetch } from '@/lib/api';
import { Head } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';

type Plan = { code: string; name: string };
type Tenant = {
    id: number;
    name: string;
    slug: string;
    status: 'active' | 'suspended';
    plan_code: string;
    subscription_status: string | null;
    store_count: number;
    user_count: number;
    active_sku_count: number;
    api_calls_today: number;
    mrr_centavos: number;
};
type Summary = {
    total_tenants: number;
    active_tenants: number;
    suspended_tenants: number;
    mrr_centavos: number;
};
type ApiError = {
    message?: string;
    error?: { message?: string };
    errors?: Record<string, string[]>;
};

const plans = ref<Plan[]>([]);
const tenants = ref<Tenant[]>([]);
const summary = ref<Summary | null>(null);
const currentPage = ref(1);
const totalPages = ref(1);
const loading = ref(false);
const pageError = ref('');
const actionError = ref('');
const filters = reactive({ search: '', plan_code: '', status: '' });
const action = ref<'status' | 'plan' | null>(null);
const selectedTenant = ref<Tenant | null>(null);
const selectedStatus = ref<'active' | 'suspended'>('active');
const selectedPlanCode = ref('');
const reason = ref('');
const saving = ref(false);

function peso(centavos: number): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(centavos / 100);
}

function planLabel(code: string): string {
    return plans.value.find((plan) => plan.code === code)?.name ?? code.replaceAll('_', ' ');
}

function errorMessage(error: ApiError): string {
    const validationMessage = Object.values(error.errors ?? {}).flat()[0];

    return error.error?.message ?? validationMessage ?? error.message ?? 'The request could not be completed.';
}

async function loadPlans(): Promise<void> {
    const response = await apiFetch('/api/v1/plans');
    const body = await response.json() as { plans: Plan[] } & ApiError;
    if (!response.ok) throw new Error(errorMessage(body));
    plans.value = body.plans;
}

async function loadTenants(page = 1): Promise<void> {
    loading.value = true;
    pageError.value = '';
    try {
        const query = new URLSearchParams({ page: String(page) });
        if (filters.search.trim()) query.set('search', filters.search.trim());
        if (filters.plan_code) query.set('plan_code', filters.plan_code);
        if (filters.status) query.set('status', filters.status);
        const response = await apiFetch(`/api/v1/platform/tenants?${query}`);
        const body = await response.json() as {
            data: Tenant[];
            meta: { current_page: number; per_page: number; total: number };
            summary: Summary;
        } & ApiError;
        if (!response.ok) throw new Error(errorMessage(body));

        tenants.value = body.data;
        summary.value = body.summary;
        currentPage.value = body.meta.current_page;
        totalPages.value = Math.max(1, Math.ceil(body.meta.total / body.meta.per_page));
    } catch (error) {
        pageError.value = error instanceof Error ? error.message : 'Unable to load tenant records.';
    } finally {
        loading.value = false;
    }
}

function applyFilters(): void {
    void loadTenants(1);
}

function openStatusAction(tenant: Tenant): void {
    selectedTenant.value = tenant;
    selectedStatus.value = tenant.status === 'active' ? 'suspended' : 'active';
    reason.value = '';
    actionError.value = '';
    action.value = 'status';
}

function openPlanAction(tenant: Tenant): void {
    selectedTenant.value = tenant;
    selectedPlanCode.value = tenant.plan_code;
    reason.value = '';
    actionError.value = '';
    action.value = 'plan';
}

async function submitAction(): Promise<void> {
    if (!selectedTenant.value || !action.value || !reason.value.trim()) return;

    saving.value = true;
    actionError.value = '';
    const endpoint = action.value === 'status'
        ? `/api/v1/platform/tenants/${selectedTenant.value.id}/status`
        : `/api/v1/platform/tenants/${selectedTenant.value.id}/plan`;
    const payload = action.value === 'status'
        ? { status: selectedStatus.value, reason: reason.value.trim() }
        : { plan_code: selectedPlanCode.value, reason: reason.value.trim() };

    try {
        const response = await apiFetch(endpoint, {
            method: 'PATCH',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });
        const body = await response.json() as ApiError;
        if (!response.ok) throw new Error(errorMessage(body));

        action.value = null;
        selectedTenant.value = null;
        await loadTenants(currentPage.value);
    } catch (error) {
        actionError.value = error instanceof Error ? error.message : 'Unable to update this tenant.';
    } finally {
        saving.value = false;
    }
}

void Promise.all([loadPlans(), loadTenants()]).catch((error: unknown) => {
    pageError.value = error instanceof Error ? error.message : 'Unable to load the platform console.';
});
</script>

<template>
    <Head title="Platform Tenant Console" />
    <AppLayout :breadcrumbs="[{ title: 'Platform Console', href: '/platform/tenants' }]">
        <main class="mx-auto max-w-7xl space-y-6 p-4 md:p-6">
            <header>
                <p class="text-sm font-medium text-muted-foreground">CA-POS · Platform</p>
                <h1 class="text-2xl font-semibold">Platform Tenant Console</h1>
                <p class="text-sm text-muted-foreground">Review tenant access, plan, usage, and estimated recurring revenue.</p>
            </header>

            <p v-if="pageError" class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm text-destructive" role="alert">{{ pageError }}</p>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Total Tenants</p><p class="mt-2 text-2xl font-semibold">{{ summary?.total_tenants ?? '—' }}</p></article>
                <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Active Tenants</p><p class="mt-2 text-2xl font-semibold">{{ summary?.active_tenants ?? '—' }}</p></article>
                <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Suspended Tenants</p><p class="mt-2 text-2xl font-semibold">{{ summary?.suspended_tenants ?? '—' }}</p></article>
                <article class="rounded-xl border bg-card p-5"><p class="text-sm text-muted-foreground">Estimated Monthly SaaS MRR</p><p class="mt-2 text-2xl font-semibold">{{ summary ? peso(summary.mrr_centavos) : '—' }}</p></article>
            </section>

            <section class="space-y-4 rounded-xl border bg-card p-5">
                <form class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_auto]" @submit.prevent="applyFilters">
                    <label class="grid gap-1 text-sm">
                        Search tenants
                        <input v-model="filters.search" type="search" placeholder="Organization name or slug" class="min-h-11 rounded-md border bg-background px-3">
                    </label>
                    <label class="grid gap-1 text-sm">
                        Plan
                        <select v-model="filters.plan_code" class="min-h-11 rounded-md border bg-background px-3">
                            <option value="">All plans</option>
                            <option v-for="plan in plans" :key="plan.code" :value="plan.code">{{ plan.name }}</option>
                        </select>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Status
                        <select v-model="filters.status" class="min-h-11 rounded-md border bg-background px-3">
                            <option value="">All statuses</option>
                            <option value="active">Active</option>
                            <option value="suspended">Suspended</option>
                        </select>
                    </label>
                    <button class="min-h-11 self-end rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground" :disabled="loading">Search</button>
                </form>

                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1050px] text-left text-sm">
                        <thead class="border-b text-muted-foreground">
                            <tr>
                                <th class="py-3">Organization</th><th>Status</th><th>Plan</th><th>Subscription</th>
                                <th>Stores</th><th>Users</th><th>SKUs</th><th>API today</th><th>MRR</th><th>Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="tenant in tenants" :key="tenant.id">
                                <td class="py-3"><strong>{{ tenant.name }}</strong><div class="text-xs text-muted-foreground">{{ tenant.slug }}</div></td>
                                <td><span class="rounded-full border px-2 py-1 capitalize" :class="tenant.status === 'suspended' ? 'border-rose-300 text-rose-800' : 'border-emerald-300 text-emerald-800'">{{ tenant.status }}</span></td>
                                <td>{{ planLabel(tenant.plan_code) }}</td>
                                <td class="capitalize">{{ tenant.subscription_status ?? '—' }}</td>
                                <td>{{ tenant.store_count.toLocaleString() }}</td>
                                <td>{{ tenant.user_count.toLocaleString() }}</td>
                                <td>{{ tenant.active_sku_count.toLocaleString() }}</td>
                                <td>{{ tenant.api_calls_today.toLocaleString() }}</td>
                                <td>{{ peso(tenant.mrr_centavos) }}</td>
                                <td>
                                    <div class="flex gap-2">
                                        <button type="button" class="min-h-10 rounded-md border px-3 text-xs font-medium" @click="openStatusAction(tenant)">{{ tenant.status === 'active' ? 'Suspend' : 'Reactivate' }}</button>
                                        <button type="button" class="min-h-10 rounded-md border px-3 text-xs font-medium" @click="openPlanAction(tenant)">Change plan</button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="!loading && !tenants.length"><td colspan="10" class="py-8 text-center text-muted-foreground">No tenants match these filters.</td></tr>
                            <tr v-if="loading"><td colspan="10" class="py-8 text-center text-muted-foreground">Loading tenants...</td></tr>
                        </tbody>
                    </table>
                </div>
                <nav class="flex items-center justify-between gap-3 text-sm" aria-label="Tenant pages">
                    <span class="text-muted-foreground">Page {{ currentPage }} of {{ totalPages }}</span>
                    <div class="flex gap-2">
                        <button type="button" class="min-h-10 rounded-md border px-3 disabled:opacity-40" :disabled="loading || currentPage <= 1" @click="loadTenants(currentPage - 1)">Previous</button>
                        <button type="button" class="min-h-10 rounded-md border px-3 disabled:opacity-40" :disabled="loading || currentPage >= totalPages" @click="loadTenants(currentPage + 1)">Next</button>
                    </div>
                </nav>
            </section>
        </main>

        <div v-if="action && selectedTenant" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation">
            <section class="w-full max-w-lg space-y-4 rounded-xl border bg-background p-6 shadow-xl" role="dialog" aria-modal="true" aria-labelledby="tenant-action-title">
                <div>
                    <h2 id="tenant-action-title" class="text-xl font-semibold">
                        {{ action === 'status' ? (selectedStatus === 'suspended' ? 'Suspend tenant' : 'Reactivate tenant') : 'Change tenant plan' }}
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">{{ selectedTenant.name }}</p>
                </div>
                <label v-if="action === 'plan'" class="grid gap-2 text-sm font-medium">
                    New plan
                    <select v-model="selectedPlanCode" class="min-h-11 rounded-md border bg-background px-3">
                        <option v-for="plan in plans" :key="plan.code" :value="plan.code">{{ plan.name }}</option>
                    </select>
                </label>
                <label class="grid gap-2 text-sm font-medium">
                    Reason (required)
                    <textarea v-model="reason" required minlength="3" maxlength="1000" rows="3" class="rounded-md border bg-background px-3 py-2"></textarea>
                </label>
                <p v-if="actionError" class="text-sm text-destructive" role="alert">{{ actionError }}</p>
                <div class="flex justify-end gap-3">
                    <button type="button" class="min-h-11 rounded-md border px-4 py-2 text-sm" :disabled="saving" @click="action = null">Cancel</button>
                    <button type="button" class="min-h-11 rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground disabled:opacity-50" :disabled="saving || reason.trim().length < 3" @click="submitAction">
                        {{ saving ? 'Saving...' : 'Confirm' }}
                    </button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
