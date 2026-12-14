export function operatingModeLabel(mode: string): string {
    return (
        (
            {
                byok: 'Community / self-hosted BYOK',
                licensed_hosted: 'Licensed aiBlue-operated commercial policy',
                custom_hosted: 'Explicit custom hosted policy',
            } as Record<string, string>
        )[mode] ?? 'Unknown'
    );
}
export function creditStatusLabel(status: string): string {
    return (
        (
            {
                reserved: 'Reserved',
                settled: 'Settled',
                unresolved: 'Unresolved accounting',
                unpriced_byok: 'BYOK · cost unknown',
            } as Record<string, string>
        )[status] ?? 'Unknown'
    );
}
