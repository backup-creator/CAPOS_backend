<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps<{ status: number; title: string; message: string }>();
</script>

<template>
    <Head :title="`${status} · ${title}`" />
    <MarketingLayout>
        <main class="mx-auto grid min-h-[55vh] max-w-3xl place-items-center px-5 py-16 text-center">
            <div>
                <p class="text-sm font-semibold uppercase tracking-widest text-muted-foreground">{{ status }}</p>
                <h1 class="mt-3 text-3xl font-bold">{{ title }}</h1>
                <p class="mt-3 text-muted-foreground">{{ message }}</p>
                <Link href="/" class="mt-6 inline-block rounded-md bg-primary px-4 py-2 text-primary-foreground">Return home</Link>
            </div>
        </main>
    </MarketingLayout>
</template>
