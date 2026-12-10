<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head } from '@inertiajs/vue3';
</script>

<template>
    <Head title="CA-POS Terms of Service">
        <meta name="description" content="Terms for using CA-POS point-of-sale and inventory software." />
    </Head>
    <MarketingLayout>
        <main class="mx-auto max-w-3xl px-5 py-14">
            <h1 class="text-3xl font-bold">Terms of Service</h1>
            <p class="mt-2 text-sm text-muted-foreground">Effective date: January 1, 2026</p>
            <section class="mt-8 space-y-6 leading-7">
                <div><h2 class="text-xl font-semibold">The service</h2><p class="mt-2">CA-POS provides store operations, catalog, inventory, shift and sales tools. Availability and plan features depend on the subscription shown in your workspace.</p></div>
                <div><h2 class="text-xl font-semibold">Demo and sandbox billing</h2><p class="mt-2">This MVP uses simulated billing only. It does not collect card, e-wallet or bank payments and does not create a real financial charge. Demo accounts and data are fictional.</p></div>
                <div><h2 class="text-xl font-semibold">Your records</h2><p class="mt-2">You are responsible for accurate business records, user access and lawful use of the service. Sales and inventory audit events are retained to preserve operational integrity; do not treat an internal POS receipt as an official BIR invoice.</p></div>
                <div><h2 class="text-xl font-semibold">Plans and limits</h2><p class="mt-2">Plan pricing, usage quotas, trial periods and service levels are controlled by the active plan displayed in the app. A workspace may be restricted when a subscription expires or usage exceeds its plan.</p></div>
                <div><h2 class="text-xl font-semibold">Acceptable use and security</h2><p class="mt-2">Do not attempt to access another workspace, disrupt the service or upload unlawful content. Tell your administrator promptly if you suspect account misuse.</p></div>
                <div><h2 class="text-xl font-semibold">Contact</h2><p class="mt-2">For service or privacy questions, contact the service operator through the contact channel configured for your deployment.</p></div>
            </section>
        </main>
    </MarketingLayout>
</template>
