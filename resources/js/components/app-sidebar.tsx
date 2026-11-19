import { Link, usePage } from '@inertiajs/react';
import { LayoutDashboard, Package, Settings, ShoppingCart } from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as productsIndex } from '@/routes/products';
import { edit } from '@/routes/profile';
import { create } from '@/routes/sales';
import type { NavItem } from '@/types';

export function AppSidebar() {
    const { auth, adminUrl, lowStockCount } = usePage().props;
    const mainNavItems: NavItem[] = [
        {
            title: 'New Sale',
            href: create(),
            icon: ShoppingCart,
            prefetch: false,
        },
        {
            title: 'Products',
            href: productsIndex(),
            icon: Package,
        },
        {
            title: 'Settings',
            href: edit(),
            icon: Settings,
        },
    ];

    if (auth.user?.is_owner && adminUrl) {
        mainNavItems.push({
            title: 'Admin panel',
            href: adminUrl,
            icon: LayoutDashboard,
            external: true,
            badge:
                lowStockCount && lowStockCount > 0 ? lowStockCount : undefined,
        });
    }

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()}>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
