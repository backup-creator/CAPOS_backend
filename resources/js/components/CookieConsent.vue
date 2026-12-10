<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const visible = ref(false);
const policyVersion = '2026-01';

onMounted(() => {
    visible.value = localStorage.getItem('msme-cookie-consent') === null;
});

function choose(analytics: boolean) {
    localStorage.setItem('msme-cookie-consent', analytics ? 'analytics' : 'essential');
    router.post('/privacy/consent', {
        analytics,
        marketing: false,
        policy_version: policyVersion,
    }, {
        preserveScroll: true,
        onFinish: () => { visible.value = false; },
    });
}
</script>

<template>
    <aside v-if="visible" class="fixed inset-x-4 bottom-4 z-[100] mx-auto max-w-3xl rounded-xl border bg-card p-5 shadow-xl" aria-label="Cookie preferences">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="max-w-xl">
                <h2 class="font-semibold">CA-POS privacy choices</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Essential storage keeps the app secure. No analytics or advertising cookies are active unless you opt in.
                    Read our <a href="/privacy" class="underline">Privacy Notice</a>.
                </p>
            </div>
            <div class="flex shrink-0 gap-2">
                <button class="rounded-md border px-3 py-2 text-sm" @click="choose(false)">Essential only</button>
                <button class="rounded-md bg-primary px-3 py-2 text-sm text-primary-foreground" @click="choose(true)">Allow analytics</button>
            </div>
        </div>
    </aside>
</template>
