import { CookieBanner, LegalFooter } from '@/privacy/public-controls';
import { usePage } from '@inertiajs/react';
import { useMemo, type ReactNode } from 'react';
import { UiLocalizationContext } from './ui-localization';
import type { CatalogData } from '@/lib/locale-catalog';

export default function LocalizationBoundary({
    children,
}: {
    children: ReactNode;
}) {
    const { locale, localization } = usePage().props;
    const value = useMemo(
        () => ({
            locale: typeof locale === 'string' ? locale : 'en',
            catalog: localization as CatalogData | undefined,
        }),
        [locale, localization],
    );
    return (
        <UiLocalizationContext.Provider value={value}>
            {children}
            <LegalFooter />
            <CookieBanner />
        </UiLocalizationContext.Provider>
    );
}
