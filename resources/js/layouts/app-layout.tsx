import type { ReactNode } from 'react';
import PlatformLayout from '@/platform/layout';
import type { BreadcrumbItem } from '@/types';
export default function AppLayout({
    children,
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}) {
    return <PlatformLayout>{children}</PlatformLayout>;
}
