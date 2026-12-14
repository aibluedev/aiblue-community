export type Coverage =
    | 'observed'
    | 'partial'
    | 'unavailable'
    | 'stale'
    | 'suppressed';

export type Provenance = {
    source: string;
    asOf: string;
    coverage: Coverage;
    note?: string;
};

export type AnalyticsViewV1 = {
    version: 1;
    id: string;
    asOf: string;
    range: { from: string; to: string; timezone: string };
};

export type Series = {
    id: string;
    label: string;
    unit: string;
    color: 1 | 2 | 3 | 4 | 5;
    values: (number | null)[];
};

export type BreakdownRow = {
    id: string;
    label: string;
    value: number;
    color: Series['color'];
    description?: string;
};

export type Outcome =
    | 'completed'
    | 'failed'
    | 'cancelled'
    | 'in_progress'
    | 'other';

export type Wallet = {
    scope: 'installation' | 'tenant' | 'workspace';
    balance: number;
    reserved: number;
    available: number;
};

export type PersonalOverviewV1 = AnalyticsViewV1 & {
    id: 'community.personal';
    filters: {
        workspace: string | null;
        days: 7 | 30 | 90;
        group: 'day' | 'week';
    };
    scopes: { id: string; name: string }[];
    wallets: Wallet[];
    funding: {
        scope: Wallet['scope'] | null;
        debit_enabled: boolean;
        effective: boolean;
        free_waiver_effective: boolean;
    } | null;
    activity: {
        requests: number;
        attempts: number;
        credits: number;
        outcomes: Record<Outcome, number>;
        trend: {
            date: string;
            requests: number;
            attempts: number;
            credits: number;
        }[];
        providers: {
            provider: string | null;
            model: string | null;
            count: number;
        }[];
        details: {
            page: number;
            more: boolean;
            rows: {
                id: string;
                at: string;
                provider: string | null;
                model: string | null;
                outcome: Outcome;
                attempts: number;
            }[];
        };
    } | null;
    resources: {
        workspace: string;
        projects: string;
        projectCount: number;
        connectors: { provider: string; project: string; href: string }[];
    } | null;
};
