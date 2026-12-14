export type StarterReadiness = {
    state: 'ready' | 'not_configured' | 'unavailable';
    reason: string | null;
    checks: {
        operator: boolean;
        project: boolean;
        provider: boolean;
        metering: boolean;
        funding: boolean;
    };
    models: { provider: string; id: string }[];
    blocked_models?: { provider: string; id: string; reason: string }[];
    landing: string | null;
};
export function validStarterCredits(value: string): boolean {
    return (
        /^\d{1,10}$/.test(value) &&
        Number(value) >= 1 &&
        Number(value) <= 1_000_000_000
    );
}
export function starterProjectPath(selection: string): string | null {
    const id = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
    const parts = new RegExp(`^(${id})/(${id})/(${id})$`).exec(selection);
    return parts
        ? `/tenants/${parts[1]}/workspaces/${parts[2]}/projects/${parts[3]}`
        : null;
}
