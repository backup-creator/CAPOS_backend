<script setup lang="ts">
import MarketingLayout from '@/layouts/MarketingLayout.vue';
import { Head } from '@inertiajs/vue3';
import { Download, ShieldCheck } from 'lucide-vue-next';

type ReleaseFile = {
    label: string;
    url: string;
    size_bytes: number;
    sha256: string;
};

type Release = {
    id: number;
    name: string;
    version: string;
    release_notes: string | null;
    published_at: string | null;
    files: ReleaseFile[];
};

defineProps<{ releases: Release[] }>();

function formatBytes(bytes: number): string {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;

    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function formatDate(value: string | null): string {
    if (!value) return 'Date unavailable';

    return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium' }).format(new Date(value));
}
</script>

<template>
    <MarketingLayout>
        <Head title="App Downloads" />

        <main class="mx-auto max-w-7xl px-5 py-12 sm:py-16">
            <header class="max-w-3xl">
                <p class="text-xs font-black uppercase tracking-[0.18em] text-[#4f7454]">CA-POS software</p>
                <h1 class="mt-3 text-3xl font-black tracking-tight sm:text-4xl">App downloads</h1>
                <p class="mt-4 text-sm leading-6 text-[#657365] sm:text-base">
                    Download official CA-POS releases and check each file's SHA-256 checksum before installing or sharing it.
                </p>
            </header>

            <section v-if="releases.length" aria-label="Published app releases" class="mt-9 grid gap-5">
                <article v-for="release in releases" :key="release.id" class="rounded-3xl border border-[#ded6c6] bg-white p-6 shadow-sm sm:p-8">
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                        <div>
                            <p class="text-xs font-black uppercase tracking-[0.14em] text-[#657365]">Version {{ release.version }}</p>
                            <h2 class="mt-2 text-2xl font-extrabold">{{ release.name }}</h2>
                        </div>
                        <p class="text-sm text-[#657365]">Published {{ formatDate(release.published_at) }}</p>
                    </div>

                    <p v-if="release.release_notes" class="mt-4 whitespace-pre-line text-sm leading-6 text-[#526354]">
                        {{ release.release_notes }}
                    </p>

                    <div class="mt-6 grid gap-4">
                        <div
                            v-for="file in release.files"
                            :key="file.url"
                            class="rounded-2xl border border-[#e4dac6] bg-[#fffdf7] p-4 sm:flex sm:items-center sm:justify-between sm:gap-5"
                        >
                            <div class="min-w-0">
                                <h3 class="font-bold">{{ file.label }}</h3>
                                <p class="mt-1 text-sm text-[#657365]">{{ formatBytes(file.size_bytes) }}</p>
                                <p class="mt-2 break-all font-mono text-xs leading-5 text-[#657365]">
                                    <span class="font-sans font-semibold">SHA-256: </span>{{ file.sha256 }}
                                </p>
                            </div>
                            <a
                                :href="file.url"
                                class="mt-4 inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl bg-[#153c2c] px-4 text-sm font-bold text-white transition hover:bg-[#21593f] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#b37420] sm:mt-0"
                            >
                                <Download class="size-4" aria-hidden="true" />
                                Download {{ file.label }}
                            </a>
                        </div>
                    </div>
                </article>
            </section>

            <section v-else class="mt-9 rounded-3xl border border-dashed border-[#cfc7b8] bg-white/70 px-6 py-12 text-center">
                <Download class="mx-auto size-8 text-[#657365]" aria-hidden="true" />
                <h2 class="mt-4 text-xl font-extrabold">No downloads are available yet</h2>
                <p class="mx-auto mt-2 max-w-xl text-sm leading-6 text-[#657365]">
                    Official app releases will appear here after they have been uploaded and published by the CA-POS team.
                </p>
            </section>

            <p class="mt-7 flex items-start gap-2 text-xs leading-5 text-[#657365]">
                <ShieldCheck class="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                Only install files from this official page. Android may ask you to allow installation from your browser; review the requested
                permissions before proceeding.
            </p>
        </main>
    </MarketingLayout>
</template>
