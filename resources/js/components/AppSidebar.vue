<script setup lang="ts">
import { computed } from 'vue';
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Archive, Award, ClipboardList, CreditCard, LayoutGrid, Package, PauseCircle, ReceiptText, Settings, ShoppingCart, Users, WalletCards, FileBarChart } from 'lucide-vue-next';
import type { LucideIcon } from 'lucide-vue-next';
import AppLogo from './AppLogo.vue';

const page = usePage<{ auth: { user: { role: string } } }>();
const allNavItems: Array<NavItem & { icon: LucideIcon }> = [
    {
        title: 'Dashboard',
        href: '/dashboard',
        icon: LayoutGrid,
    },
    { title: 'POS Terminal', href: '/pos/terminal', icon: ShoppingCart },
    { title: 'Products & Catalog', href: '/products', icon: Package },
    { title: 'Inventory', href: '/inventory', icon: Archive },
    { title: 'Shifts', href: '/shifts', icon: ClipboardList },
    { title: 'Sales Log', href: '/sales', icon: CreditCard },
    { title: 'Plan & Billing', href: '/billing', icon: WalletCards },
    { title: 'Cafe Loyalty', href: '/loyalty', icon: Award },
    { title: 'EOD Reports', href: '/eod-reports', icon: FileBarChart },
    { title: 'Store Settings', href: '/store-settings', icon: Settings },
    { title: 'Users & Cashiers', href: '/users', icon: Users },
];

const cashierNavItems: Array<NavItem & { icon: LucideIcon }> = [
    { title: 'POS Terminal', href: '/pos/terminal', icon: ShoppingCart },
    { title: 'Held Orders', href: '/pos/terminal#held-orders', icon: PauseCircle },
    { title: 'My Shifts', href: '/shifts', icon: ClipboardList },
    { title: 'Receipts', href: '/sales', icon: ReceiptText },
];
const mainNavItems = computed(() => {
    const items = page.props.auth.user.role === 'tenant_user'
        ? cashierNavItems
        : allNavItems.filter((item) => item.href !== '/dashboard' || page.props.auth.user.role === 'tenant_admin');
    return items.map((item) => ({ title: item.title, url: item.href, icon: item.icon }));
});
const footerNavItems: NavItem[] = [];
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="page.props.auth.user.role === 'tenant_user' ? route('pos.terminal') : route('dashboard')">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavFooter :items="footerNavItems" />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
