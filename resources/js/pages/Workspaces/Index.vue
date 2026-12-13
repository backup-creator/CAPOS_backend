<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';

type Workspace = { uuid: string; name: string; store_mode: string };
const props = defineProps<{
    workspaces: Workspace[];
    currentWorkspaceUuid: string;
    usage: { workspaces: number; stores: number };
    limits: { max_workspaces: number | null; max_stores: number | null };
    storeAddonMonthlyPriceCentavos: number;
}>();

const form = useForm({ name: '', store_mode: 'retail' });
function peso(centavos: number): string {
    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(centavos / 100);
}

function createWorkspace() {
    form.post('/workspaces', {
        onSuccess: () => form.reset('name'),
    });
}
function switchWorkspace(workspaceUuid: string) {
    const returnUrl = new URL(window.location.href);
    returnUrl.searchParams.delete('store_uuid');
    router.post(
        '/workspaces/switch',
        {
            workspace_uuid: workspaceUuid,
            return_to: `${returnUrl.pathname}${returnUrl.search}`,
        },
        {
            preserveState: false,
            preserveScroll: true,
        },
    );
}
</script>

<template>
    <Head title="Business workspaces" />
    <AppLayout :breadcrumbs="[{ title: 'Business workspaces', href: '/workspaces' }]">
        <main class="mx-auto w-full max-w-5xl space-y-6 p-4 md:p-7">
            <header>
                <h1 class="text-2xl font-semibold tracking-tight">Business workspaces</h1>
                <p class="mt-1 text-sm text-muted-foreground">
                    Keep each business's products, settings, staff, and reports separate under one account.
                </p>
            </header>

            <section class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)]">
                <form class="grid content-start gap-4 rounded-xl border border-border bg-card p-5" @submit.prevent="createWorkspace">
                    <h2 class="font-semibold">Add a business</h2>
                    <p class="text-sm text-muted-foreground">This creates a separate workspace and its first store. Branches can be added later.</p>
                    <p class="text-sm text-muted-foreground">
                        Store locations count across your account. Premium includes 3; each additional location is
                        {{ peso(props.storeAddonMonthlyPriceCentavos) }} per month.
                    </p>
                    <label class="grid gap-1 text-sm">
                        Business name
                        <input v-model="form.name" required maxlength="255" class="min-h-11 rounded-md border border-border bg-background px-3" />
                        <span v-if="form.errors.name" class="text-xs text-destructive">{{ form.errors.name }}</span>
                    </label>
                    <label class="grid gap-1 text-sm">
                        Business type
                        <select v-model="form.store_mode" class="min-h-11 rounded-md border border-border bg-background px-3">
                            <option value="retail">Sari-sari / retail</option>
                            <option value="cafe">Coffee shop / cafe</option>
                            <option value="restaurant">Restaurant / eatery</option>
                            <option value="specialty_expiry">Pharmacy / specialty</option>
                            <option value="service">Services</option>
                            <option value="weight_bulk">Weight & bulk</option>
                        </select>
                        <span v-if="form.errors.store_mode" class="text-xs text-destructive">{{ form.errors.store_mode }}</span>
                    </label>
                    <p class="text-xs text-muted-foreground">
                        Workspaces used: {{ props.usage.workspaces }} / {{ props.limits.max_workspaces ?? 'Unlimited' }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Locations used: {{ props.usage.stores }} / {{ props.limits.max_stores ?? 'Unlimited' }}
                    </p>
                    <p v-if="form.errors.max_stores" class="text-sm text-destructive">
                        {{ form.errors.max_stores }}
                    </p>
                    <p v-if="form.errors.max_workspaces" class="text-sm text-destructive">
                        {{ form.errors.max_workspaces }}
                    </p>
                    <button
                        class="min-h-11 rounded-md bg-primary px-4 text-sm font-semibold text-primary-foreground disabled:opacity-50"
                        :disabled="form.processing"
                    >
                        {{ form.processing ? 'Creating…' : 'Create business workspace' }}
                    </button>
                </form>

                <section class="rounded-xl border border-border bg-card p-5">
                    <h2 class="font-semibold">Your businesses</h2>
                    <div class="mt-4 grid gap-3">
                        <article
                            v-for="workspace in props.workspaces"
                            :key="workspace.uuid"
                            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border p-4"
                        >
                            <div>
                                <h3 class="font-medium">{{ workspace.name }}</h3>
                                <p class="text-sm capitalize text-muted-foreground">{{ workspace.store_mode.replaceAll('_', ' ') }}</p>
                            </div>
                            <button
                                v-if="workspace.uuid !== props.currentWorkspaceUuid"
                                type="button"
                                class="min-h-10 rounded-md border border-border px-3 text-sm font-medium hover:bg-muted"
                                @click="switchWorkspace(workspace.uuid)"
                            >
                                Switch to business
                            </button>
                            <span v-else class="rounded-full bg-primary/10 px-3 py-1 text-sm font-medium text-primary">Current business</span>
                        </article>
                    </div>
                </section>
            </section>
        </main>
    </AppLayout>
</template>
