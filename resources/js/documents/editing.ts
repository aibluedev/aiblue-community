export function plainPaste(text: string): string {
    return Array.from(text.replace(/\r\n?/g, '\n'))
        .filter((character) => {
            const code = character.codePointAt(0)!;
            return code === 9 || code === 10 || (code >= 32 && code !== 127);
        })
        .join('');
}
export function folderPath(
    folders: { id: string; name: string; parent_id: string | null }[],
    id: string | null,
): string {
    const names: string[] = [],
        seen = new Set<string>();
    while (id && !seen.has(id) && seen.size < 8) {
        seen.add(id);
        const f = folders.find((a) => a.id === id);
        if (!f) break;
        names.unshift(f.name);
        id = f.parent_id;
    }
    return names.join(' / ');
}
export function suggestTitle(content: string, fallback: string): string {
    return (
        content
            .split('\n')
            .find((s) => s.trim())
            ?.replace(/[#*_`[\]]/g, '')
            .trim()
            .slice(0, 80) || fallback
    );
}
export function formatSelection(
    text: string,
    start: number,
    end: number,
    kind: string,
    label = 'text',
    url?: string,
): { text: string; start: number; end: number } {
    const selected = text.slice(start, end);
    let insertion = selected || label;
    if (kind === 'h1' || kind === 'h2')
        insertion = (kind === 'h1' ? '# ' : '## ') + insertion;
    if (kind === 'bold') insertion = `**${insertion}**`;
    if (kind === 'list' || kind === 'numbered')
        insertion = insertion
            .split('\n')
            .map((s, i) => `${kind === 'list' ? '-' : `${i + 1}.`} ${s}`)
            .join('\n');
    if (kind === 'code') {
        const longest = Math.max(
            2,
            ...(insertion.match(/`+/g) ?? []).map((s) => s.length),
        );
        const fence = '`'.repeat(longest + 1);
        insertion = `${fence}text\n${insertion}\n${fence}`;
    }
    if (kind === 'link') {
        if (!url || !/^https?:\/\/[^\s]+$/i.test(url))
            throw new Error('document_link_invalid');
        insertion = `[${insertion.replace(/\]/g, '\\]')}](${url.replace(/\(/g, '%28').replace(/\)/g, '%29')})`;
    }
    return {
        text: text.slice(0, start) + insertion + text.slice(end),
        start,
        end: start + insertion.length,
    };
}
export type Draft = {
    title: string;
    content: string;
    base_version: number;
    updated_at: number;
    writer: string;
};
export function decodeDraft(raw: string | null): Draft | null {
    if (!raw) return null;
    try {
        const d = JSON.parse(raw);
        return typeof d.title === 'string' &&
            typeof d.content === 'string' &&
            d.content.length <= 128000 &&
            Number.isSafeInteger(d.base_version) &&
            typeof d.updated_at === 'number' &&
            typeof d.writer === 'string'
            ? (d as Draft)
            : null;
    } catch {
        return null;
    }
}
export function sameText(
    a: { title: string; content: string },
    b: { title: string; content: string },
): boolean {
    return a.title === b.title && a.content === b.content;
}
