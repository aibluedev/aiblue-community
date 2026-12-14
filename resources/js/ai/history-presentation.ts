import type { ConversationItem } from './conversation-list';

export function historyPreferenceKey(
    actor: number,
    tenant: string,
    workspace: string,
    project: string,
): string {
    return `aiblue:history-open:${actor}:${tenant}:${workspace}:${project}`;
}

export function recentConversations(
    items: ConversationItem[],
    active?: ConversationItem,
): ConversationItem[] {
    const recent = items.slice(0, 6);
    if (active && !recent.some((item) => item.id === active.id))
        recent.push(active);
    return recent;
}

export function historyIsOpen(preference: boolean, search: string): boolean {
    return preference || search.trim() !== '';
}
