<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import PlanStatusBanner from '@/components/PlanStatusBanner.vue';
import type { BreadcrumbItemType } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { Building2, MapPin, X } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';

type WorkspaceOption = { uuid: string; name: string; store_mode: string };
type StoreOption = { store_uuid: string; name: string };
const page = usePage<{
    workspaces?: WorkspaceOption[];
    currentWorkspaceUuid?: string;
    activeStoreContext?: { stores: StoreOption[]; selectedStoreUuid: string | null };
}>();
const switchingWorkspace = ref(false);
const workspaceSwitchError = ref('');
const switchingStore = ref(false);
const storeSwitchError = ref('');
const showPreviewNotice = ref(true);
const previewNoticeDismissalKey = 'candera-preview-notice-dismissed';
const isPosTerminalPage = computed(() => page.url.split(/[?#]/, 1)[0] === '/pos/terminal');
const selectedLocationName = computed(() => {
    const context = page.props.activeStoreContext;
    return context?.stores.find((store) => store.store_uuid === context.selectedStoreUuid)?.name
        ?? (context?.stores.length === 1 ? context.stores[0].name : null);
});

onMounted(() => {
    showPreviewNotice.value = window.localStorage.getItem(previewNoticeDismissalKey) !== 'true';
});

function dismissPreviewNotice() {
    showPreviewNotice.value = false;
    window.localStorage.setItem(previewNoticeDismissalKey, 'true');
}

function switchWorkspace(event: Event) {
    const workspaceUuid = (event.target as HTMLSelectElement).value;
    if (!workspaceUuid || workspaceUuid === page.props.currentWorkspaceUuid || switchingWorkspace.value) {
        return;
    }

    const returnUrl = new URL(page.url, window.location.origin);
    returnUrl.searchParams.delete('store_uuid');
    switchingWorkspace.value = true;
    workspaceSwitchError.value = '';
    router.post(
        '/workspaces/switch',
        {
            workspace_uuid: workspaceUuid,
            return_to: `${returnUrl.pathname}${returnUrl.search}`,
        },
        {
            preserveState: false,
            preserveScroll: true,
            onError: (errors) => {
                workspaceSwitchError.value = errors.workspace_uuid ?? 'Unable to switch businesses.';
            },
            onFinish: () => {
                switchingWorkspace.value = false;
            },
        },
    );
}

function switchStore(event: Event) {
    const storeUuid = (event.target as HTMLSelectElement).value;
    if (
        !storeUuid
        || storeUuid === page.props.activeStoreContext?.selectedStoreUuid
        || switchingStore.value
    ) {
        return;
    }

    const returnUrl = new URL(page.url, window.location.origin);
    returnUrl.searchParams.delete('store_uuid');
    switchingStore.value = true;
    storeSwitchError.value = '';
    router.post(
        '/active-store',
        {
            store_uuid: storeUuid,
            return_to: `${returnUrl.pathname}${returnUrl.search}`,
        },
        {
            preserveState: false,
            preserveScroll: true,
            onError: (errors) => {
                storeSwitchError.value = errors.store_uuid ?? 'Unable to switch locations.';
            },
            onFinish: () => {
                switchingStore.value = false;
            },
        },
    );
}

interface Props {
    breadcrumbs?: BreadcrumbItemType[];
}

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0">
            <div
                v-if="showPreviewNotice"
                role="status"
                class="relative border-b border-amber-300 bg-amber-100 px-11 py-2 text-center text-xs leading-relaxed text-amber-900 sm:px-12 sm:text-sm dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
            >
                <span>
                    Notice: Candera POS is not yet officially launched. This is a preview/demo site only — accounts and data entered here may be reset anytime.
                </span>
                <button
                    type="button"
                    class="absolute right-3 top-1/2 grid size-8 -translate-y-1/2 place-items-center rounded-lg text-amber-900 transition hover:bg-amber-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 dark:text-amber-100 dark:hover:bg-amber-900"
                    aria-label="Dismiss preview notice"
                    @click="dismissPreviewNotice"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <div
                v-if="(page.props.workspaces?.length ?? 0) > 0 || (page.props.activeStoreContext?.stores.length ?? 0) > 0"
                class="border-b border-border/70 bg-background/80 px-4 py-3 md:px-6"
            >
                <div class="mx-auto flex max-w-[1800px] flex-wrap items-center justify-between gap-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <label v-if="(page.props.workspaces?.length ?? 0) > 1" class="flex min-h-10 items-center gap-2 rounded-lg border border-border/70 bg-card px-3 text-sm">
                            <Building2 class="size-4 text-muted-foreground" aria-hidden="true" />
                            <span class="font-medium">Business</span>
                            <select
                                :value="page.props.currentWorkspaceUuid"
                                :disabled="switchingWorkspace"
                                aria-label="Active business"
                                class="min-h-9 min-w-36 bg-transparent pr-2 font-medium outline-none disabled:opacity-60"
                                @change="switchWorkspace"
                            >
                                <option v-for="workspace in page.props.workspaces" :key="workspace.uuid" :value="workspace.uuid">
                                    {{ workspace.name }}
                                </option>
                            </select>
                        </label>
                        <span v-else-if="page.props.workspaces?.[0]" class="inline-flex min-h-10 items-center gap-2 rounded-lg border border-border/70 bg-card px-3 text-sm font-medium">
                            <Building2 class="size-4 text-muted-foreground" aria-hidden="true" />
                            {{ page.props.workspaces[0].name }}
                        </span>
                        <label
                            v-if="(page.props.activeStoreContext?.stores.length ?? 0) > 1 && !isPosTerminalPage"
                            class="flex min-h-10 items-center gap-2 rounded-lg border border-primary/20 bg-primary/5 px-3 text-sm"
                        >
                            <MapPin class="size-4 shrink-0 text-primary" aria-hidden="true" />
                            <span class="font-medium">Location</span>
                            <select
                                :value="page.props.activeStoreContext?.selectedStoreUuid ?? ''"
                                :disabled="switchingStore"
                                aria-label="Active location"
                                class="min-h-9 min-w-36 max-w-[60vw] bg-transparent pr-2 font-semibold outline-none disabled:opacity-60 md:max-w-xs"
                                @change="switchStore"
                            >
                                <option value="" disabled>Choose location</option>
                                <option
                                    v-for="store in page.props.activeStoreContext?.stores"
                                    :key="store.store_uuid"
                                    :value="store.store_uuid"
                                >
                                    {{ store.name }}
                                </option>
                            </select>
                        </label>
                        <span
                            v-else-if="selectedLocationName"
                            class="inline-flex min-h-10 items-center gap-2 rounded-lg border border-primary/20 bg-primary/5 px-3 text-sm"
                        >
                            <MapPin class="size-4 text-primary" aria-hidden="true" />
                            <span class="text-muted-foreground">{{ isPosTerminalPage ? 'POS location' : 'Location' }}</span>
                            <span class="max-w-[45vw] truncate font-semibold">{{ selectedLocationName }}</span>
                        </span>
                        <span v-if="(page.props.activeStoreContext?.stores.length ?? 0) > 1" class="hidden text-xs text-muted-foreground lg:inline">
                            Applies to location-based pages
                        </span>
                    </div>
                    <Link
                        v-if="(page.props.workspaces?.length ?? 0) > 0"
                        href="/workspaces"
                        class="min-h-9 inline-flex items-center text-sm font-medium text-primary underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                    >
                        Manage businesses
                    </Link>
                </div>
            </div>
            <p v-if="workspaceSwitchError || storeSwitchError" class="border-b border-destructive/30 bg-destructive/5 px-4 py-2 text-sm text-destructive md:px-6" role="alert">
                {{ workspaceSwitchError || storeSwitchError }}
            </p>
            <PlanStatusBanner />
            <slot />
        </AppContent>
    </AppShell>
</template>
