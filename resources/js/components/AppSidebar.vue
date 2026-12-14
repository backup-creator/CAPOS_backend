<script setup lang="ts">
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import type { LucideIcon } from 'lucide-vue-next';
import {
    Archive,
    Award,
    Building2,
    ClipboardList,
    FileBarChart,
    KeyRound,
    LayoutGrid,
    Package,
    ReceiptText,
    Settings,
    Users,
    WalletCards,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from './AppLogo.vue';

const page = usePage<{ auth: { user: { role: string } } }>();
type SidebarNavItem = NavItem & { icon: LucideIcon; nativeTooltip?: boolean };
type SidebarSection = { title: string; items: SidebarNavItem[] };

const businessItems: SidebarNavItem[] = [
    { title: 'Loyalty Program', href: '/loyalty', icon: Award },
    { title: 'Cloud HQ Reports', href: '/reports', icon: FileBarChart },
    { title: 'Business Settings', href: '/store-settings', icon: Settings },
    { title: 'Team & Access', href: '/users', icon: Users, nativeTooltip: true },
];
const locationItems: SidebarNavItem[] = [
    { title: 'Dashboard', href: '/dashboard', icon: LayoutGrid },
    { title: 'Inventory', href: '/inventory', icon: Archive },
    { title: 'Shifts', href: '/shifts', icon: ClipboardList },
    { title: 'Sales & Receipts', href: '/sales', icon: ReceiptText },
    { title: 'End-of-day Reports', href: '/eod-reports', icon: FileBarChart },
];
const mainNavSections = computed<SidebarSection[]>(() => {
    const role = page.props.auth.user.role;
    if (role === 'tenant_user') {
        return [
            {
                title: 'My location',
                items: [
                    { title: 'My Shifts', href: '/shifts', icon: ClipboardList },
                    { title: 'Receipts', href: '/sales', icon: ReceiptText },
                ],
            },
        ];
    }

    if (role === 'platform_admin') {
        return [
            {
                title: 'Platform',
                items: [
                    { title: 'Platform Console', href: '/platform/tenants', icon: Building2 },
                    { title: 'Pro Licensing', href: '/platform/licensing', icon: KeyRound },
                ],
            },
        ];
    }

    if (role === 'manager') {
        return [
            {
                title: 'Management',
                items: [
                    { title: 'Cloud HQ Reports', href: '/reports', icon: FileBarChart },
                    { title: 'POS Controls', href: '/store-settings', icon: Settings },
                ],
            },
            {
                title: 'Location operations',
                items: [
                    { title: 'Dashboard', href: '/dashboard', icon: LayoutGrid },
                    { title: 'Shifts', href: '/shifts', icon: ClipboardList },
                    { title: 'Sales & Receipts', href: '/sales', icon: ReceiptText },
                    { title: 'End-of-day Reports', href: '/eod-reports', icon: FileBarChart },
                ],
            },
        ];
    }

    return [
        { title: 'Business-wide', items: businessItems },
        {
            title: 'Shared catalog · location stock',
            items: [{ title: 'Products & Catalog', href: '/products', icon: Package }],
        },
        {
            title: 'Location operations',
            items: locationItems,
        },
    ];
});
const isTenantAdmin = computed(() => page.props.auth.user.role === 'tenant_admin');
const footerNavItems: NavItem[] = [];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset" class="bg-sidebar-background border-r border-sidebar-border/70">
        <SidebarHeader class="border-b border-sidebar-border/70 px-3 py-3">
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        size="lg"
                        as-child
                        tooltip="CA-POS"
                        class="h-12 rounded-xl px-2 transition-colors hover:bg-sidebar-accent/70 focus-visible:ring-2 focus-visible:ring-sidebar-ring"
                    >
                        <Link
                            :href="
                                page.props.auth.user.role === 'tenant_user'
                                    ? route('pos.terminal')
                                    : page.props.auth.user.role === 'platform_admin'
                                      ? '/platform/tenants'
                                      : route('dashboard')
                            "
                        >
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent class="gap-1 px-2 py-4">
            <NavMain
                :sections="
                    mainNavSections.map((section) => ({
                        title: section.title,
                        items: section.items.map((item) => ({
                            title: item.title,
                            url: item.href,
                            icon: item.icon,
                            nativeTooltip: item.nativeTooltip,
                        })),
                    }))
                "
            />
        </SidebarContent>

        <SidebarFooter class="border-t border-sidebar-border/70 p-3">
            <SidebarMenu v-if="isTenantAdmin">
                <SidebarMenuItem>
                    <SidebarMenuButton
                        as-child
                        :is-active="page.url.split(/[?#]/, 1)[0] === '/billing'"
                        tooltip="Plan & Billing"
                        class="relative h-10 rounded-lg border-l-2 border-transparent px-3 text-sidebar-foreground/80 transition-colors hover:bg-sidebar-accent/70 hover:text-sidebar-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring data-[active=true]:border-sidebar-primary data-[active=true]:bg-sidebar-primary/10 data-[active=true]:font-semibold data-[active=true]:text-sidebar-primary data-[active=true]:shadow-sm"
                    >
                        <Link href="/billing" :aria-current="page.url.split(/[?#]/, 1)[0] === '/billing' ? 'page' : undefined">
                            <WalletCards class="size-4" />
                            <span class="truncate">Plan &amp; Billing</span>
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <NavFooter :items="footerNavItems" />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
