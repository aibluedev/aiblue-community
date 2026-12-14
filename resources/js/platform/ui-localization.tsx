import { createContext, useCallback, useContext } from 'react';
import {
    catalogText,
    intlLocale,
    replaceVariables,
    type CatalogData,
} from '@/lib/locale-catalog';

// Portable components (Markdown/code/Spinner) also render outside an Inertia page.
// Their safe source fallback must not require a signed-in account or page context.
export const UiLocalizationContext = createContext<{
    locale: string;
    catalog?: CatalogData;
}>({ locale: 'en' });

export function useUiText(namespace = 'community') {
    const { locale, catalog } = useContext(UiLocalizationContext);
    return useCallback(
        (
            value: string,
            portuguese?: string,
            variables?: Record<string, string | number>,
        ) => {
            const text =
                catalogText(catalog, namespace, value, portuguese) ??
                (locale === 'pt_BR' ? (portuguese ?? value) : value);
            return variables ? replaceVariables(text, variables) : text;
        },
        [locale, catalog, namespace],
    );
}

export function useUiLocale() {
    return intlLocale(useContext(UiLocalizationContext).locale);
}
