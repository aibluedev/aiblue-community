import { useContext } from 'react';
import { catalogText } from '../../../lib/locale-catalog';
import { UiLocalizationContext } from '../../../platform/ui-localization';
import {
    semanticLabel,
    type Semantic,
} from '../../../lib/rich-response/semantic';

/** Existing published operator catalog first; portable Rich components keep their explicit locale fallback. */
export function useRichText(locale: string) {
    const { catalog } = useContext(UiLocalizationContext);
    const language = (value: string) =>
        value.replaceAll('_', '-').toLowerCase().split('-')[0];
    return (en: string, pt: string, es: string): string =>
        (catalog && language(catalog.locale) === language(locale)
            ? catalogText(catalog, 'community', en, pt)
            : undefined) ??
        (locale.startsWith('pt') ? pt : locale.startsWith('es') ? es : en);
}

export function useRichSemanticLabel(locale: string) {
    const t = useRichText(locale);
    return (kind: Semantic) =>
        t(
            semanticLabel(kind, 'en'),
            semanticLabel(kind, 'pt'),
            semanticLabel(kind, 'es'),
        );
}
