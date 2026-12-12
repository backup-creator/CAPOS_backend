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
    <aside v-if="visible" class="fixed inset-x-3 bottom-3 z-[100] mx-auto max-w-5xl rounded-2xl border border-[#d9d0bd] bg-[#fffdf7] p-3 text-[#1c3025] shadow-[0_16px_48px_rgba(16,35,25,0.22)]" aria-label="Cookie preferences">
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
            <div class="max-w-2xl">
                <h2 class="sr-only">CA-POS privacy choices</h2>
                <p class="text-xs leading-5 text-[#657365] sm:text-sm">
                    <span class="font-bold text-[#1c3025]">Privacy choices.</span>
                    Essential storage keeps the app secure. No analytics or advertising cookies are active unless you opt in.
                    Read our <a href="/privacy" class="font-semibold underline underline-offset-2">Privacy Notice</a>.
                </p>
            </div>
            <div class="flex shrink-0 gap-2">
                <button class="min-h-10 rounded-xl border border-[#cfc7b8] px-3 text-xs font-bold transition hover:bg-[#f1eadc] sm:text-sm" @click="choose(false)">Essential only</button>
                <button class="min-h-10 rounded-xl bg-[#153c2c] px-3 text-xs font-bold text-white transition hover:bg-[#21593f] sm:text-sm" @click="choose(true)">Allow analytics</button>
            </div>
        </div>
    </aside>
</template>
