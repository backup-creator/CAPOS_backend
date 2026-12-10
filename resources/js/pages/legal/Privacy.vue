<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head } from '@inertiajs/vue3';
</script>

<template>
    <Head title="CA-POS Privacy Notice">
        <meta name="description" content="How CA-POS handles workspace, store, staff and operational data under the Philippine Data Privacy Act." />
    </Head>
    <MarketingLayout>
        <main class="mx-auto max-w-3xl px-5 py-14">
            <h1 class="text-3xl font-bold">Privacy Notice</h1>
            <p class="mt-2 text-sm text-muted-foreground">Effective date: January 1, 2026 · Designed with the Philippine Data Privacy Act of 2012 (RA 10173) in mind.</p>
            <section class="mt-8 space-y-6 leading-7">
                <div><h2 class="text-xl font-semibold">Data we handle</h2><p class="mt-2">Workspace administrators provide store profile details and account information. The POS stores staff profiles, product and inventory records, shift activity, sales, payments and audit history needed to operate the service.</p></div>
                <div><h2 class="text-xl font-semibold">Purpose and access</h2><p class="mt-2">We use this information to provide authentication, offline synchronization, inventory and reporting features, enforce plan limits, prevent misuse and maintain an audit trail. Tenant boundaries restrict each workspace to its own business data.</p></div>
                <div><h2 class="text-xl font-semibold">Cookies and analytics</h2><p class="mt-2">Essential session and security storage is used to operate the app. No third-party analytics or advertising tags are active in this MVP. Optional analytics consent is recorded, but no analytics service is contacted.</p></div>
                <div><h2 class="text-xl font-semibold">Retention and security</h2><p class="mt-2">We apply access controls, tenant isolation, request security headers and audit records. A deletion request disables the workspace immediately; account details are anonymized after a 30-day recovery period. Immutable sales records may be retained when required for operational audit integrity.</p></div>
                <div><h2 class="text-xl font-semibold">Your choices</h2><p class="mt-2">An authorized workspace administrator can download workspace data in JSON or CSV format and request account deletion from the billing page. Requests to access, correct or object to personal data can be raised with the service operator.</p></div>
                <div><h2 class="text-xl font-semibold">Data controller</h2><p class="mt-2">For a self-hosted deployment, the store operator controls the store data and is responsible for publishing a locally appropriate privacy contact and retention policy.</p></div>
            </section>
        </main>
    </MarketingLayout>
</template>
