<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
</script>

<template>
    <Head title="CA-POS RA 10173 Privacy Notice">
        <meta name="description" content="CA-POS privacy notice for tenant and store data under the Philippine Data Privacy Act of 2012." />
    </Head>
    <MarketingLayout>
        <main class="mx-auto max-w-3xl space-y-8 px-5 py-14 leading-7">
            <header class="space-y-2">
                <h1 class="text-3xl font-bold">Privacy Notice</h1>
                <p class="text-sm text-muted-foreground">Effective date: January 1, 2026 · Philippine Data Privacy Act of 2012 (Republic Act No. 10173)</p>
            </header>

            <section class="space-y-6">
                <div>
                    <h2 class="text-xl font-semibold">Who is responsible for personal data?</h2>
                    <p class="mt-2">The organization that creates a CA-POS tenant is the Personal Information Controller (PIC) for its customers', staff members', and business records. The CA-POS cloud operator acts as a Personal Information Processor (PIP), processing tenant data only to provide, secure, and support the service under the tenant's instructions and applicable law. Self-hosted operators control their own deployments.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Information collected and purposes</h2>
                    <p class="mt-2">The service collects organization and store names, account names and email addresses, authentication credentials, product and inventory records, sales, shift and payment-method records, support details, security logs, and subscription usage. This information is used for authentication, offline synchronization, POS operations, reporting, tenant isolation, billing simulation, support, fraud prevention, and service security. The service does not collect real card numbers for sandbox billing.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">PINs and security safeguards</h2>
                    <p class="mt-2">Raw POS PINs are not stored. PIN verification data is held as derived credentials rather than readable PIN values. Access is scoped by tenant, administrator and staff roles are separated, credentials are protected, and security-relevant activity is audited. No security measure can guarantee absolute security; tenant administrators should use strong passwords and promptly remove access that is no longer needed.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Retention and deletion timelines</h2>
                    <p class="mt-2">When an authorized tenant administrator confirms account deletion, the service immediately revokes API tokens, disables user accounts, anonymizes user credentials, and marks the tenant deleted. Historical sales, products, and related operational records are preserved rather than erased by this action. Their retention is governed by the tenant's legal and accounting obligations and the operator's retention policy. Backup copies follow the applicable hosting deployment's backup schedule; the application does not define a universal backup-erasure period.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Data subject rights</h2>
                    <p class="mt-2">Subject to the conditions and exceptions in RA 10173, data subjects may request access, correction, erasure or blocking, object to processing, seek damages, obtain data portability, or lodge a complaint with the National Privacy Commission. Individuals should first contact the tenant organization that controls the data. The tenant administrator can use the self-service tools below to respond to appropriate requests.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Cookies and service providers</h2>
                    <p class="mt-2">Essential session, security, and preference storage is used to operate the application. CA-POS does not currently use analytics or advertising tracking. The application records your essential-storage choice and policy version. Hosting, email, and infrastructure providers may process information on the operator's behalf subject to the applicable deployment arrangements.</p>
                </div>
                <div>
                    <h2 class="text-xl font-semibold">Contact and self-service</h2>
                    <p class="mt-2">For a data access, correction, objection, or privacy concern, contact the tenant administrator or the service operator through the contact channel configured for the deployment. Tenant administrators can download the tenant JSON export or request account deletion from the authenticated Billing &amp; Plan page.</p>
                    <div class="mt-4 flex flex-wrap gap-3">
                        <Link href="/billing" class="rounded-md border px-4 py-2 text-sm font-medium">Open Billing &amp; Plan</Link>
                        <Link href="/legal/terms" class="rounded-md border px-4 py-2 text-sm font-medium">Subscription Terms</Link>
                    </div>
                </div>
            </section>
        </main>
    </MarketingLayout>
</template>
