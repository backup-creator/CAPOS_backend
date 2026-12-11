<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
</script>

<template>
    <div class="min-h-screen bg-background text-foreground">
        <header class="border-b">
            <nav class="mx-auto flex max-w-7xl items-center justify-between px-5 py-4" aria-label="Main navigation">
                <Link href="/" class="text-lg font-bold tracking-tight">CA-POS</Link>
                <div class="flex items-center gap-4 text-sm">
                    <Link href="/#plans" class="hidden sm:inline">Plans</Link>
                    <Link href="/legal/terms" class="hidden sm:inline">Terms</Link>
                    <Link href="/legal/privacy" class="hidden sm:inline">Privacy</Link>
                    <Link href="/login" class="rounded-md border px-3 py-2">Sign in</Link>
                </div>
            </nav>
        </header>
        <slot />
        <footer class="border-t">
            <div class="mx-auto flex max-w-7xl flex-col gap-2 px-5 py-6 text-sm text-muted-foreground sm:flex-row sm:justify-between">
                <span>© {{ new Date().getFullYear() }} CA-POS · Built for Philippine MSMEs across six business types.</span>
                <div class="flex gap-4"><Link href="/legal/terms">Terms</Link><Link href="/legal/privacy">Privacy</Link></div>
            </div>
        </footer>
    </div>
</template>
