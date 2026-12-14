<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';

const visible = ref(false);
const policyVersion = '2026-01';

onMounted(() => {
    visible.value = localStorage.getItem('msme-cookie-consent') === null;
});

function chooseEssential() {
    localStorage.setItem('msme-cookie-consent', 'essential');
    router.post(
        '/privacy/consent',
        {
            analytics: false,
            marketing: false,
            policy_version: policyVersion,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                visible.value = false;
            },
        },
    );
}
</script>

<template>
    <aside
        v-if="visible"
        class="fixed inset-x-3 bottom-3 z-[100] mx-auto max-w-5xl rounded-2xl border border-[#d9d0bd] bg-[#fffdf7] p-3 text-[#1c3025] shadow-[0_16px_48px_rgba(16,35,25,0.22)]"
        aria-label="Cookie preferences"
    >
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
            <div class="max-w-2xl">
                <h2 class="sr-only">CA-POS privacy choices</h2>
                <p class="text-xs leading-5 text-[#657365] sm:text-sm">
                    <span class="font-bold text-[#1c3025]">Privacy choices.</span>
                    Essential storage keeps the app secure. Optional analytics and advertising tracking are not enabled. Read our
                    <a href="/privacy" class="font-semibold underline underline-offset-2">Privacy Notice</a>.
                </p>
            </div>
            <div class="flex shrink-0 gap-2">
                <button
                    class="min-h-10 rounded-xl bg-[#153c2c] px-3 text-xs font-bold text-white transition hover:bg-[#21593f] sm:text-sm"
                    @click="chooseEssential"
                >
                    Continue with essential storage
                </button>
            </div>
        </div>
    </aside>
</template>
