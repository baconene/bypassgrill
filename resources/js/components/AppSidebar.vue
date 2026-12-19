<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    LayoutGrid,
    ShoppingCart,
    ChefHat,
    Package,
    BarChart3,
    Settings,
    UtensilsCrossed,
    Users,
    DollarSign,
    CalendarClock,
    IdCard,
    CalendarDays,
    Archive,
    PieChart,
    Database,
    BookOpen,
    Map,
} from 'lucide-vue-next';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarTrigger,
} from '@/components/ui/sidebar';
import type { NavItem } from '@/types';
import type { Auth } from '@/types/auth';
import { dashboard } from '@/routes';

const page = usePage<{ auth: Auth & { roles: string[]; hasEmployeeProfile?: boolean } }>();
const roles = computed<string[]>(() => page.props.auth?.roles ?? []);

const hasRole = (...r: string[]) =>
    r.some((role) => roles.value.includes(role));

const mainNavItems = computed<NavItem[]>(() => {
    const items: NavItem[] = [
        { title: 'Dashboard', href: dashboard().url, icon: LayoutGrid },
    ];

    if (hasRole('cashier', 'admin')) {
        items.push({
            title: 'Point of Sale',
            href: '/pos',
            icon: ShoppingCart,
        });
    }

    if (hasRole('cashier', 'admin', 'auditor')) {
        items.push({
            title: 'Deposit Control',
            href: '/deposit-control',
            icon: DollarSign,
        });
    }

    if (hasRole('cashier', 'kitchen', 'auditor', 'admin')) {
        items.push({ title: 'Parcels', href: '/parcels', icon: Archive });
    }

    if (hasRole('kitchen', 'admin', 'staff')) {
        items.push({
            title: 'Kitchen Monitor',
            href: '/kitchen',
            icon: ChefHat,
        });
    }

    // Staff are view-only: sales and reports, but not inventory or the ledger
    if (hasRole('staff') && !hasRole('auditor', 'admin')) {
        items.push({ title: 'Reports', href: '/reports', icon: BarChart3 });
    }

    items.push({ title: 'Scheduler', href: '/schedule', icon: CalendarClock });

    // Staff always get it (the page tells them to ask an admin if their login isn't linked yet)
    if (hasRole('staff') || page.props.auth?.hasEmployeeProfile) {
        items.push({ title: 'My Payroll', href: '/my-pay', icon: IdCard });
    }

    if (hasRole('auditor', 'admin')) {
        items.push({ title: 'Inventory', href: '/inventory', icon: Package });
        items.push({
            title: 'Financial',
            href: '/financial',
            icon: DollarSign,
        });
        items.push({ title: 'Bills', href: '/bills', icon: CalendarDays });
        items.push({ title: 'Reports', href: '/reports', icon: BarChart3 });
    }

    if (hasRole('admin')) {
        items.push({ title: 'Reservations', href: '/reservations', icon: CalendarDays });
        items.push({
            title: 'Products',
            href: '/products',
            icon: UtensilsCrossed,
        });
        items.push({ title: 'HRIS', href: '/hris', icon: Users });
        items.push({
            title: 'Profit Sharing',
            href: '/distribution',
            icon: PieChart,
        });
        items.push({ title: 'Stall Mapping', href: '/mapping', icon: Map });
        items.push({ title: 'Tools', href: '/tools', icon: Database });
        items.push({
            title: 'Documentation',
            href: '/documentation',
            icon: BookOpen,
        });
        items.push({
            title: 'Settings',
            href: '/settings/profile',
            icon: Settings,
        });
    }

    items.push({ title: 'User Guide', href: '/demo/functionality', icon: BookOpen });

    return items;
});

const footerNavItems: NavItem[] = [];
const managementPaths = [
    '/products',
    '/hris',
    '/distribution',
    '/mapping',
    '/tools',
    '/documentation',
    '/settings/profile',
];
const workspaceItems = computed(() =>
    mainNavItems.value.filter(
        (item) => !managementPaths.includes(String(item.href)),
    ),
);
const managementItems = computed(() =>
    mainNavItems.value.filter((item) =>
        managementPaths.includes(String(item.href)),
    ),
);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset" class="grill-sidebar">
        <SidebarHeader class="grill-sidebar-header">
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton
                        size="lg"
                        as-child
                        class="grill-brand-link"
                    >
                        <Link :href="dashboard().url">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <SidebarTrigger
                class="grill-mobile-close md:hidden"
                aria-label="Close navigation"
            />
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="workspaceItems" label="Workspace" />
            <NavMain
                v-if="managementItems.length"
                :items="managementItems"
                label="Management"
            />
        </SidebarContent>

        <SidebarFooter class="grill-sidebar-footer">
            <NavFooter :items="footerNavItems" />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>

<style src="../../css/grill-navigation.css"></style>
