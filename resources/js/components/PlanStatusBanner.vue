<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

type StatusProps = {
    auth: { user: { role: string } | null };
    saasStatus: {
        tenant_status: string | null;
        subscription_status: string | null;
        grace_period_ends_at: string | null;
    } | null;
};

const page = usePage<StatusProps>();
const status = computed(() => page.props.saasStatus);
const isSuspended = computed(() => status.value?.tenant_status === 'suspended'
    || status.value?.subscription_status === 'suspended');
const isPastDue = computed(() => status.value?.subscription_status === 'past_due');
const graceEnd = computed(() => status.value?.grace_period_ends_at
    ? new Date(status.value.grace_period_ends_at).toLocaleString()
    : null);
</script>

<template>
    <aside
        v-if="isSuspended || isPastDue"
        class="border-b px-4 py-3 text-sm"
        :class="isSuspended
            ? 'border-rose-300 bg-rose-50 text-rose-950 dark:border-rose-900 dark:bg-rose-950 dark:text-rose-100'
            : 'border-amber-300 bg-amber-50 text-amber-950 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100'"
        role="alert"
    >
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-between gap-3">
            <p v-if="isSuspended"><strong>Workspace suspended.</strong> Contact your platform administrator to restore access.</p>
            <p v-else>
                <strong>Payment past due.</strong>
                <span v-if="graceEnd"> Workspace access is available through {{ graceEnd }}.</span>
                <span v-else> Review the subscription status to restore uninterrupted service.</span>
            </p>
            <Link
                v-if="page.props.auth.user?.role === 'tenant_admin'"
                href="/billing"
                class="font-semibold underline underline-offset-2"
            >
                Review billing
            </Link>
            <span v-else class="font-medium">Ask your tenant administrator to review billing.</span>
        </div>
    </aside>
</template>
