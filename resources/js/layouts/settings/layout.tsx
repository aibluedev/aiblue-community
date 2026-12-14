import { useT } from '@/platform/i18n';
import { Link, usePage } from '@inertiajs/react';
import type { PropsWithChildren } from 'react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn, toUrl } from '@/lib/utils';
import { edit as editAppearance } from '@/routes/appearance';
import { edit } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import type { NavItem } from '@/types';

const sidebarNavItems: NavItem[] = [
    { title: 'Privacy and preferences', href: '/settings/privacy', icon: null },
    { title: 'Memory', href: '/settings/memory', icon: null },
    { title: 'Usage and credits', href: '/settings/usage', icon: null },
    {
        title: 'Connected accounts',
        href: '/settings/connected-accounts',
        icon: null,
    },
    {
        title: 'Profile',
        href: edit(),
        icon: null,
    },
    {
        title: 'Security',
        href: editSecurity(),
        icon: null,
    },
    {
        title: 'Appearance',
        href: editAppearance(),
        icon: null,
    },
];

export default function SettingsLayout({ children }: PropsWithChildren) {
    const translateUi = useT();
    const t = useT();
    const { isCurrentOrParentUrl } = useCurrentUrl();
    const { auth } = usePage<{ auth: { user: { is_operator: boolean } } }>()
        .props;
    const items = auth.user.is_operator
        ? [
              ...sidebarNavItems,
              { title: 'Updates', href: '/settings/updates', icon: null },
          ]
        : sidebarNavItems;

    return (
        <div className="space-y-8">
            <Heading
                title={translateUi('Settings')}
                description={t(
                    'Manage your profile and account settings',
                    'Gerencie seu perfil e as configurações da conta',
                )}
            />

            <div className="flex flex-col gap-8 lg:flex-row lg:gap-10">
                <aside className="w-full max-w-xl lg:w-48">
                    <nav
                        className="flex flex-row flex-wrap gap-1 lg:flex-col"
                        aria-label={t('Settings')}
                    >
                        {items.map((item, index) => (
                            <Button
                                key={`${toUrl(item.href)}-${index}`}
                                size="sm"
                                variant="ghost"
                                asChild
                                className={cn('justify-start lg:w-full', {
                                    'bg-muted': isCurrentOrParentUrl(item.href),
                                })}
                            >
                                <Link
                                    href={item.href}
                                    aria-current={
                                        isCurrentOrParentUrl(item.href)
                                            ? 'page'
                                            : undefined
                                    }
                                >
                                    {item.icon && (
                                        <item.icon className="h-4 w-4" />
                                    )}
                                    {item.href === '/settings/updates'
                                        ? t('Updates', 'Atualizações')
                                        : t(item.title)}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                </aside>

                <Separator className="lg:hidden" />

                <div className="min-w-0 flex-1">
                    <section className="max-w-xl space-y-12">
                        {children}
                    </section>
                </div>
            </div>
        </div>
    );
}
