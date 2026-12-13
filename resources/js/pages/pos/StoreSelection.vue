<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head, router } from '@inertiajs/vue3';

type StoreOption = { store_uuid: string; name: string };

const props = defineProps<{
    stores: StoreOption[];
    destination: string;
    title: string;
}>();

function selectStore(storeUuid: string) {
    router.get(props.destination, { store_uuid: storeUuid }, { preserveScroll: true });
}
</script>

<template>
    <Head :title="title" />
    <AppLayout :breadcrumbs="[{ title: 'Select store', href: destination }]">
        <main class="mx-auto grid min-h-[60vh] w-full max-w-3xl content-center gap-6 p-4 md:p-8">
            <header class="space-y-2">
                <h1 class="text-2xl font-semibold">{{ title }}</h1>
                <p class="text-sm text-muted-foreground">Choose which authorized store you want to work with.</p>
            </header>
            <section class="grid gap-3 sm:grid-cols-2" aria-label="Authorized stores">
                <button
                    v-for="store in stores"
                    :key="store.store_uuid"
                    type="button"
                    class="min-h-16 rounded-xl border bg-card px-5 text-left font-medium shadow-sm transition hover:border-primary hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    @click="selectStore(store.store_uuid)"
                >
                    {{ store.name }}
                </button>
            </section>
        </main>
    </AppLayout>
</template>
