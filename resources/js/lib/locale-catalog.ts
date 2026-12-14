export type CatalogData = {
    locale: string;
    direction: 'ltr' | 'rtl';
    version: string;
    messages: Record<string, Record<string, string>>;
    aliases: Record<string, Record<string, string>>;
    languages: {
        locale: string;
        native_name: string;
        direction: 'ltr' | 'rtl';
    }[];
};

// Values stay React text. Replacements are literal data, never HTML or templates.
export function catalogText(
    catalog: CatalogData | undefined,
    namespace: string,
    value: string,
    legacyPortuguese?: string,
): string | undefined {
    const aliases = catalog?.aliases[namespace];
    const values = catalog?.messages[namespace];
    const key =
        (legacyPortuguese
            ? aliases?.[`${value}\u0000${legacyPortuguese}`]
            : undefined) ??
        aliases?.[value] ??
        value;
    return values?.[key];
}

export function replaceVariables(
    text: string,
    values: Record<string, string | number>,
): string {
    return text.replace(
        /(?<![\p{L}\p{N}_]):[a-zA-Z][a-zA-Z0-9_]*|\{[a-zA-Z][a-zA-Z0-9_]*\}/gu,
        (token) => {
            const key = token.startsWith(':')
                ? token.slice(1)
                : token.slice(1, -1);
            return Object.hasOwn(values, key) ? String(values[key]) : token;
        },
    );
}

export function intlLocale(locale: unknown): string {
    if (typeof locale !== 'string') return 'en';
    try {
        return Intl.getCanonicalLocales(locale.replaceAll('_', '-'))[0] ?? 'en';
    } catch {
        return 'en';
    }
}
