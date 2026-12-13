<script setup lang="ts">
import { SidebarGroup, SidebarGroupLabel, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import type { Component } from 'vue';

interface NavItem {
    title: string;
    url: string;
    icon: Component;
}

defineProps<{
    sections: Array<{ title: string; items: NavItem[] }>;
}>();

const page = usePage<SharedData>();

function isActive(url: string): boolean {
    const currentPath = page.url.split(/[?#]/, 1)[0];
    const targetPath = url.split(/[?#]/, 1)[0];

    return currentPath === targetPath;
}
</script>

<template>
    <SidebarGroup v-for="section in sections" :key="section.title" class="px-0 py-1">
        <SidebarGroupLabel class="px-3 text-[10px] font-semibold uppercase tracking-[0.14em] text-sidebar-foreground/55">
            {{ section.title }}
        </SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in section.items" :key="item.title">
                <SidebarMenuButton
                    as-child
                    :is-active="isActive(item.url)"
                    :tooltip="item.title"
                    class="h-10 rounded-lg px-3 text-sidebar-foreground/80 transition-colors hover:bg-sidebar-accent/70 hover:text-sidebar-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring data-[active=true]:bg-sidebar-primary/10 data-[active=true]:font-semibold data-[active=true]:text-sidebar-primary data-[active=true]:shadow-sm"
                >
                    <Link :href="item.url" :aria-current="isActive(item.url) ? 'page' : undefined">
                        <component :is="item.icon" class="size-4" />
                        <span class="truncate">{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
