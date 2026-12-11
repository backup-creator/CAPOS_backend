<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

export type UpgradeViolation = {
    code: string;
    message: string;
    upgrade_required: boolean;
    limit_key: string;
    current_usage: number | boolean;
    limit_value: number | boolean | null;
    recommended_plan: string;
    upgrade_url: string;
};

defineProps<{ violation: UpgradeViolation | null }>();

function planLabel(code: string): string {
    return code.replaceAll('_', ' ').replace(/\b\w/g, (letter) => letter.toUpperCase());
}

function limitLabel(value: number | boolean | null): string {
    if (value === null) return 'Unlimited';
    if (typeof value === 'boolean') return value ? 'Included' : 'Not included';

    return value.toLocaleString();
}
</script>

<template>
    <section
        v-if="violation?.upgrade_required"
        class="flex flex-col gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-amber-950 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-100 sm:flex-row sm:items-center sm:justify-between"
        role="alert"
    >
        <div class="space-y-1">
            <p class="font-semibold">{{ violation.message }}</p>
            <p v-if="typeof violation.current_usage === 'number'" class="text-sm">
                {{ violation.limit_key.replaceAll('_', ' ') }}: {{ limitLabel(violation.current_usage) }}
                / {{ limitLabel(violation.limit_value) }}
            </p>
            <p v-else class="text-sm">
                {{ violation.limit_key.replaceAll('_', ' ') }} is not included in this plan.
            </p>
            <p class="text-sm">Recommended plan: <strong>{{ planLabel(violation.recommended_plan) }}</strong></p>
        </div>
        <Link href="/billing" class="inline-flex min-h-11 shrink-0 items-center justify-center rounded-md bg-amber-900 px-4 py-2 text-sm font-semibold text-white dark:bg-amber-100 dark:text-amber-950">
            Upgrade Plan
        </Link>
    </section>
</template>
