<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head } from '@inertiajs/vue3';
import { MapPin } from 'lucide-vue-next';

defineProps<{
    destination: string;
    title: string;
}>();

</script>

<template>
    <Head :title="title" />
    <AppLayout :breadcrumbs="[{ title: 'Select store', href: destination }]">
        <main class="mx-auto grid min-h-[55vh] w-full max-w-2xl content-center gap-6 p-4 md:p-8">
            <header class="space-y-2">
                <span class="inline-flex size-12 items-center justify-center rounded-2xl bg-primary/10 text-primary">
                    <MapPin class="size-6" aria-hidden="true" />
                </span>
                <h1 class="text-2xl font-semibold">{{ title }}</h1>
                <p class="text-sm leading-6 text-muted-foreground">
                    Choose an active location from the selector above. Your choice will be remembered as you move between location-based pages.
                </p>
            </header>
            <section class="rounded-xl border border-primary/15 bg-primary/5 p-4 text-sm leading-6 text-foreground/80">
                <p class="font-medium text-foreground">Location-based page</p>
                <p class="mt-1">This page needs a branch to show the right stock and transactions. Business-wide pages do not depend on this selection.</p>
            </section>
        </main>
    </AppLayout>
</template>
