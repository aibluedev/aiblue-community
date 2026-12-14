import { useEffect, useRef, useState } from 'react';
import { api, base, type Workspace } from './api';
import { ConversationRequests } from './conversation-requests';
import type { ConversationItem } from './conversation-list';

type Result = {
    conversations: ConversationItem[];
    scope: {
        workspace_id: string;
        project_id: string | null;
        trash: boolean;
        q: string;
        page: number;
        total: number;
        pinned_total: number;
        last_page: number;
    };
};

export function useConversationPage(
    workspace: Workspace,
    project: string | undefined,
    trash: boolean,
    enabled: boolean,
    refreshToken: string = '',
    initialQuery: string = '',
) {
    const [page, setPage] = useState(1);
    const [query, setQuery] = useState(initialQuery);
    const [draft, setDraft] = useState(initialQuery);
    const [revision, setRevision] = useState(0);
    const [result, setResult] = useState<Result | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const requests = useRef(new ConversationRequests());
    const root = base(workspace);
    useEffect(() => {
        const loader = requests.current;
        setResult(null);
        setError('');
        if (!enabled) return () => loader.cancel();
        setLoading(true);
        const params = new URLSearchParams({
            ...(project ? { project_id: project } : { view: 'all' }),
            trash: trash ? '1' : '0',
            q: query,
            page: String(page),
        });
        void loader.load(
            (signal) =>
                api<Result>(
                    `${root}/conversations?${params}`,
                    undefined,
                    undefined,
                    signal,
                ),
            (data) => {
                // Defense against stale/mismatched response caches; authorization remains server-side.
                if (
                    data.scope.workspace_id !== workspace.id ||
                    data.scope.project_id !== (project ?? null) ||
                    data.scope.trash !== trash ||
                    data.scope.q !== query ||
                    data.scope.page !== page
                ) {
                    setError('conversation_scope_changed');
                } else {
                    if (page > data.scope.last_page) {
                        setPage(data.scope.last_page);
                        return;
                    }
                    setResult(data);
                }
                setLoading(false);
            },
            (failure) => {
                setError(
                    failure instanceof Error
                        ? failure.message
                        : 'request_failed',
                );
                setLoading(false);
            },
        );
        return () => loader.cancel();
    }, [
        root,
        workspace.id,
        project,
        trash,
        enabled,
        query,
        page,
        revision,
        refreshToken,
    ]);
    useEffect(() => {
        if (draft.trim() === query) return;
        const timer = setTimeout(() => {
            setPage(1);
            setQuery(draft.trim());
        }, 300);
        return () => clearTimeout(timer);
    }, [draft, query]);
    return {
        items: result?.conversations ?? [],
        total: result?.scope.total ?? 0,
        pinned: result?.scope.pinned_total ?? 0,
        lastPage: result?.scope.last_page ?? 1,
        page,
        loading,
        error,
        draft,
        setDraft,
        clear: () => {
            setDraft('');
            setQuery('');
            setPage(1);
        },
        search: () => {
            setPage(1);
            setQuery(draft.trim());
        },
        previous: () => setPage((value) => Math.max(1, value - 1)),
        next: () => setPage((value) => value + 1),
        refresh: () => setRevision((value) => value + 1),
    };
}
