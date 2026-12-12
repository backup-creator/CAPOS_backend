<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Store } from 'lucide-vue-next';
</script>

<template>
    <div class="min-h-screen bg-[#f7f2e8] text-[#1c3025]">
        <header class="relative z-20 border-b border-[#e4dac6] bg-[#fffdf7]">
            <nav class="mx-auto flex max-w-7xl items-center justify-between gap-4 px-5 py-3" aria-label="Main navigation">
                <Link href="/" class="inline-flex items-center gap-2.5 rounded-lg font-extrabold tracking-tight text-[#153c2c] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#b37420]">
                    <span class="grid size-9 place-items-center rounded-xl bg-[#153c2c] text-[#f9c869]"><Store class="size-5" aria-hidden="true" /></span>
                    <span>CA-POS<span class="ml-2 hidden text-[10px] font-bold uppercase tracking-[0.16em] text-[#758174] sm:inline">Tindahan operations</span></span>
                </Link>
                <div class="flex items-center gap-3 text-sm font-semibold text-[#526354] sm:gap-5">
                    <Link href="/#business-types" class="hidden transition hover:text-[#153c2c] sm:inline">Store types</Link>
                    <Link href="/#plans" class="hidden transition hover:text-[#153c2c] sm:inline">Plans</Link>
                    <Link href="/legal/terms" class="hidden transition hover:text-[#153c2c] lg:inline">Terms</Link>
                    <Link href="/login" class="inline-flex min-h-10 items-center rounded-xl bg-[#153c2c] px-4 font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420]">Sign in</Link>
                </div>
            </nav>
        </header>
        <slot />
        <footer class="border-t border-[#e4dac6] bg-[#fffdf7]">
            <div class="mx-auto flex max-w-7xl flex-col gap-3 px-5 py-7 text-sm text-[#657365] sm:flex-row sm:items-center sm:justify-between">
                <span>© {{ new Date().getFullYear() }} CA-POS · Made for Philippine stores, built for real shifts.</span>
                <div class="flex gap-5 font-semibold"><Link href="/legal/terms" class="hover:text-[#153c2c]">Terms</Link><Link href="/legal/privacy" class="hover:text-[#153c2c]">Privacy</Link></div>
            </div>
        </footer>
    </div>
</template>
