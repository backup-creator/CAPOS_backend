<script setup lang="ts">
import AppContent from '@/components/AppContent.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import PlanStatusBanner from '@/components/PlanStatusBanner.vue';
import type { BreadcrumbItemType } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { ref } from 'vue';

type WorkspaceOption = { uuid: string; name: string; store_mode: string };
const page = usePage<{
    workspaces?: WorkspaceOption[];
    currentWorkspaceUuid?: string;
}>();
const switchingWorkspace = ref(false);
const workspaceSwitchError = ref('');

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
            <p
                role="status"
                class="border-b border-amber-300 bg-amber-100 px-4 py-2 text-center text-xs leading-relaxed text-amber-900 sm:px-6 sm:text-sm dark:border-amber-800 dark:bg-amber-950 dark:text-amber-100"
            >
                Notice: Candera POS is not yet officially launched. This is a preview/demo site only — accounts and data entered here may be reset anytime.
            </p>
            <div v-if="(page.props.workspaces?.length ?? 0) > 0" class="flex flex-wrap items-center justify-between gap-3 border-b border-border/70 px-4 py-3 md:px-6">
                <label v-if="(page.props.workspaces?.length ?? 0) > 1" class="flex items-center gap-3 text-sm font-medium">
                    Business
                    <select
                        :value="page.props.currentWorkspaceUuid"
                        :disabled="switchingWorkspace"
                        class="min-h-10 rounded-md border border-border bg-background px-3"
                        @change="switchWorkspace"
                    >
                        <option v-for="workspace in page.props.workspaces" :key="workspace.uuid" :value="workspace.uuid">
                            {{ workspace.name }}
                        </option>
                    </select>
                </label>
                <span v-else class="text-sm font-medium">{{ page.props.workspaces?.[0]?.name }}</span>
                <Link href="/workspaces" class="text-sm font-medium text-primary underline-offset-4 hover:underline">
                    Manage businesses
                </Link>
            </div>
            <p v-if="workspaceSwitchError" class="border-b border-destructive/30 bg-destructive/5 px-4 py-2 text-sm text-destructive md:px-6" role="alert">
                {{ workspaceSwitchError }}
            </p>
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <PlanStatusBanner />
            <slot />
        </AppContent>
    </AppShell>
</template>
