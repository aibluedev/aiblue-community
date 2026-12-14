export function documentTitle(content: string, requested: string): string {
    const heading = content.match(/^#{1,3}\s+(.+)$/m)?.[1];
    return (
        (heading ?? requested)
            .replace(/[*_`<>]/g, '')
            .trim()
            .slice(0, 160) || 'Document'
    );
}
