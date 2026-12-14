import { Cable, Plus, Search } from 'lucide-react';
import { useId, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useT } from '@/platform/i18n';
import ProviderMark from './provider-mark';
import {
    connectionAction,
    connectionState,
    filterCatalog,
    type Account,
    type CatalogEntry,
} from './catalog';

export default function CatalogDialog({
    entries,
    accounts,
    canManage,
    onSelect,
    skillsHref,
}: {
    entries: CatalogEntry[];
    accounts: Account[];
    canManage: boolean;
    onSelect: (entry: CatalogEntry) => void;
    skillsHref?: string;
}) {
    const t = useT();
    const searchId = useId();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [category, setCategory] = useState('all');
    const filtered = filterCatalog(entries, query, category, t);
    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>
                    <Plus aria-hidden="true" />
                    {t('connectors.new')}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90dvh] overflow-y-auto rounded-2xl sm:max-w-6xl">
                <DialogHeader className="pe-8 text-start sm:text-start">
                    <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-wrap items-center gap-2">
                            <DialogTitle className="rounded-full bg-muted px-4 py-2 text-lg">
                                {t('connectors.title')}
                            </DialogTitle>
                            {skillsHref && (
                                <Button variant="ghost" asChild>
                                    <a href={skillsHref}>
                                        {t('connectors.existing_skills')}
                                    </a>
                                </Button>
                            )}
                        </div>
                        <div className="relative w-full sm:max-w-xs">
                            <Search
                                className="absolute start-3 top-3 size-4 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <label className="sr-only" htmlFor={searchId}>
                                {t('connectors.search')}
                            </label>
                            <Input
                                id={searchId}
                                className="rounded-full ps-10"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder={t('connectors.search')}
                            />
                        </div>
                    </div>
                    <DialogDescription dir="auto">
                        {t('connectors.catalog_description')}
                    </DialogDescription>
                </DialogHeader>
                <div
                    role="group"
                    className="flex flex-wrap gap-2"
                    aria-label={t('connectors.categories')}
                >
                    {['all', 'documents', 'development', 'collaboration'].map(
                        (c) => (
                            <Button
                                key={c}
                                className="rounded-full"
                                variant={c === category ? 'secondary' : 'ghost'}
                                aria-pressed={c === category}
                                onClick={() => setCategory(c)}
                            >
                                {t(`connectors.category_${c}`)}
                            </Button>
                        ),
                    )}
                </div>
                <p role="status" className="sr-only">
                    {t('connectors.results', undefined, {
                        count: filtered.length,
                    })}
                </p>
                <div className="grid grid-cols-1 gap-x-5 gap-y-2 md:grid-cols-2">
                    {filtered.map((e) => {
                        const a = accounts.find((v) => v.provider === e.id);
                        const state = connectionState(e, a);
                        const canOpen = canManage && e.can_open !== false;
                        return (
                            <article
                                key={e.id}
                                className="flex min-w-0 items-start gap-3 rounded-xl border border-transparent p-4 transition-colors focus-within:bg-muted/50 hover:bg-muted/50"
                            >
                                <ProviderMark provider={e.id} />
                                <div className="min-w-0 flex-1 space-y-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <h3 className="font-semibold">
                                            <bdi>
                                                {e.nameKey
                                                    ? t(e.nameKey)
                                                    : e.name}
                                            </bdi>
                                        </h3>
                                        <span className="rounded-full border px-2 py-0.5 text-xs">
                                            {t(`connectors.${e.license}`)}
                                        </span>
                                    </div>
                                    <p
                                        className="text-sm text-muted-foreground"
                                        dir="auto"
                                    >
                                        {t(e.description)}
                                    </p>
                                    {e.entitlement && (
                                        <p className="text-xs">
                                            {t(
                                                e.entitlement === 'active'
                                                    ? 'connectors.entitlement_active'
                                                    : 'connectors.entitlement_required',
                                            )}
                                        </p>
                                    )}
                                    {!e.planned && (
                                        <p
                                            className="text-xs text-muted-foreground"
                                            dir="auto"
                                        >
                                            {t(
                                                e.permission ??
                                                    (e.id === 'google_drive'
                                                        ? 'connectors.drive_permission'
                                                        : 'connectors.github_permission'),
                                            )}
                                        </p>
                                    )}
                                    {!e.planned && (
                                        <p className="text-xs" dir="auto">
                                            {t('connectors.account_state')}:{' '}
                                            {t(`connectors.state_${state}`)}
                                        </p>
                                    )}
                                    <div className="sm:hidden">
                                        {!e.planned && canOpen && (
                                            <Button
                                                className="rounded-full"
                                                variant="outline"
                                                size="sm"
                                                aria-label={`${t(connectionAction(e, a))} · ${e.nameKey ? t(e.nameKey) : e.name}`}
                                                onClick={() => {
                                                    setOpen(false);
                                                    onSelect(e);
                                                }}
                                            >
                                                <Cable aria-hidden="true" />
                                                {t(connectionAction(e, a))}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                                {e.planned ? (
                                    <span className="shrink-0 self-center rounded-full bg-muted px-3 py-1 text-xs">
                                        {t('connectors.state_coming_soon')}
                                    </span>
                                ) : (
                                    canOpen && (
                                        <Button
                                            className="hidden shrink-0 self-center rounded-full sm:inline-flex"
                                            variant="secondary"
                                            size="sm"
                                            aria-label={`${t(connectionAction(e, a))} · ${e.nameKey ? t(e.nameKey) : e.name}`}
                                            onClick={() => {
                                                setOpen(false);
                                                onSelect(e);
                                            }}
                                        >
                                            {t(connectionAction(e, a))}
                                        </Button>
                                    )
                                )}
                            </article>
                        );
                    })}
                </div>
                {filtered.length === 0 && (
                    <p
                        className="py-8 text-center text-muted-foreground"
                        dir="auto"
                    >
                        {t('connectors.no_matches')}
                    </p>
                )}
                <p className="text-xs text-muted-foreground" dir="auto">
                    {t('connectors.roadmap_notice')}
                </p>
                <p className="text-xs text-muted-foreground" dir="auto">
                    {t('connectors.service_notice')}
                </p>
                <a
                    className="text-xs underline"
                    href="/brand/connectors/NOTICE.txt"
                    target="_blank"
                    rel="noopener noreferrer"
                    dir="auto"
                >
                    {t('connectors.brand_notices')}
                </a>
            </DialogContent>
        </Dialog>
    );
}
