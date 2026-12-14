<script setup lang="ts">
import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuButton, SidebarMenuItem, useSidebar } from '@/components/ui/sidebar';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { nextTick, ref, watch } from 'vue';

interface NavItem {
    title: string;
    url: string;
    icon: Component;
    nativeTooltip?: boolean;
}

defineProps<{
    sections: Array<{ title: string; items: NavItem[] }>;
}>();

const page = usePage<SharedData>();
const { isMobile, state } = useSidebar();
const activeItemLabel = ref<HTMLElement | null>(null);

function isActive(url: string): boolean {
    const currentPath = page.url.split(/[?#]/, 1)[0];
    const targetPath = url.split(/[?#]/, 1)[0];

    return currentPath === targetPath;
}

function setActiveItemLabel(element: Element | null): void {
    activeItemLabel.value = element instanceof HTMLElement ? element : null;
}

watch(
    () => page.url,
    async () => {
        await nextTick();
        activeItemLabel.value?.scrollIntoView({ block: 'nearest' });
    },
    { immediate: true },
);
</script>

<template>
    <SidebarGroup v-for="section in sections" :key="section.title" class="px-0 py-1">
        <SidebarGroupLabel class="px-3 text-[11px] font-semibold uppercase tracking-[0.12em] text-sidebar-foreground/70">
            {{ section.title }}
        </SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in section.items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="isActive(item.url)"
                    :tooltip="item.nativeTooltip ? undefined : item.title"
                    class="relative h-10 rounded-lg border-l-2 border-transparent px-3 text-sidebar-foreground/80 transition-colors hover:bg-sidebar-accent/70 hover:text-sidebar-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring data-[active=true]:border-sidebar-primary data-[active=true]:bg-sidebar-primary/10 data-[active=true]:font-semibold data-[active=true]:text-sidebar-primary data-[active=true]:shadow-sm"
                >
                    <Link
                        :href="item.url"
                        :title="item.nativeTooltip && state === 'collapsed' && !isMobile ? item.title : undefined"
                        :aria-label="item.nativeTooltip ? item.title : undefined"
                        :aria-current="isActive(item.url) ? 'page' : undefined"
                    >
                        <component :is="item.icon" class="size-4" />
                        <span :ref="isActive(item.url) ? setActiveItemLabel : undefined" class="truncate">{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
