import { Link } from '@inertiajs/react';
import { useT } from '@/platform/i18n';
import type {
    ExtensionsNavigation,
    ExtensionsView,
} from '@/extensions/navigation';

export default function ExtensionsHeader({
    view,
    links,
}: {
    view: ExtensionsView;
    links: ExtensionsNavigation;
}) {
    const t = useT();
    const items = [
        {
            view: 'discover',
            href: links.discover,
            label: t('Discover', 'Descobrir'),
        },
        {
            view: 'owned',
            href: links.owned,
            label: t('My extensions', 'Minhas extensões'),
        },
        {
            view: 'access',
            href: links.access,
            label: t('Licenses and access', 'Licenças e acesso'),
        },
    ];
    return (
        <header className="min-w-0 space-y-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0 space-y-1">
                    <h1 className="text-2xl font-semibold">
                        {t('extensions.title')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t('extensions.boundary')}
                    </p>
                </div>
                {links.updates && (
                    <Link
                        className="inline-flex min-h-11 items-center rounded-lg border px-4 py-2 text-sm underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring"
                        href={links.updates}
                    >
                        {t('Update Center', 'Central de atualizações')}
                    </Link>
                )}
            </div>
            <nav
                className="flex flex-wrap gap-2"
                aria-label={t('extensions.views')}
            >
                {items
                    .filter((item) => item.href !== null)
                    .map((item) => (
                        <Link
                            key={item.view}
                            href={item.href!}
                            aria-current={
                                view === item.view ? 'page' : undefined
                            }
                            className={`inline-flex min-h-11 min-w-0 items-center rounded-lg border px-4 py-2 text-sm font-medium break-words focus-visible:ring-2 focus-visible:ring-ring ${view === item.view ? 'border-primary bg-primary text-primary-foreground' : 'bg-background text-foreground hover:bg-accent hover:text-accent-foreground'}`}
                        >
                            {item.label}
                        </Link>
                    ))}
            </nav>
        </header>
    );
}
