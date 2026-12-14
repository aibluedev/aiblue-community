export type LegalRevision = {
    id: string;
    number: number;
    title: string;
    content: string;
    kind: string;
    locale: string;
    requested_locale: string;
    fallback: boolean;
    source_changed: boolean;
    sha256: string;
    url: string;
    change_summary: string;
    effective_at: string;
    source_revision: string | null;
    action: string;
    created_at: string;
    published_at: string | null;
    author_id?: number;
    publisher_id?: number | null;
};
export type TermsPresentation =
    | (LegalRevision & { proof: string; unavailable: false })
    | { unavailable: true }
    | null;
export type PrivacyState = {
    inventory_review_required?: boolean;
    version: string | null;
    banner_enabled: boolean;
    choice_current: boolean;
    choices: Record<string, boolean>;
    purposes: Record<
        string,
        {
            provider: string;
            description: string;
            identifiers: string[];
            duration: string;
        }
    >;
    inventory: {
        identifier: string;
        provider: string;
        purpose: string;
        category: string;
        duration: string;
        party: string;
        consent_required: boolean;
    }[];
    retention_days: number | null;
    last_choice_at: string | null;
};
