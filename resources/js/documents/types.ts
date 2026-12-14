import { base, type Workspace } from '@/ai/api';
export type Project = { id: string; name: string };
export type Folder = {
    id: string;
    name: string;
    parent_id: string | null;
    trashed_at?: string | null;
};
export type Revision = {
    id: string;
    number: number;
    title?: string;
    bytes: number;
    format?: string;
    reason?: string;
    created_at?: string;
};
export type DocumentRow = {
    working_copy?: boolean;
    following_run?: boolean;
    origin_run_id?: string | null;
    id: string;
    project_id?: string;
    title: string;
    folder_id: string | null;
    kind: 'editable' | 'upload';
    visibility: 'private' | 'project';
    lock_version: number;
    trashed_at: string | null;
    updated_at?: string;
    revision?: Revision;
    upload?: {
        name: string;
        status: string;
        coverage: import('@/ai/source-coverage').SourceCoverage;
    } | null;
};
export type DocumentView = DocumentRow & {
    revision: Revision;
    selected_revision: Revision;
    content: string | null;
    read_only: boolean;
    location: { id: string; name: string }[];
    versions: Revision[];
    origin: { conversation_id: string; message_id: string | null } | null;
};
export type Listing = {
    documents: DocumentRow[];
    folders: Folder[];
    folder_id: string | null;
    query: string;
    trash: boolean;
    used_bytes: number;
    limits: {
        documents: number;
        folders: number;
        revisions: number;
        text_bytes: number;
        project_bytes: number;
    };
};
export const documentsPath = (w: Workspace, p: Project) =>
    `${base(w)}/projects/${p.id}/documents`;
