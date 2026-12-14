import type { SourceCoverage } from './source-preparation';
import type { Workspace } from './api';
export type Model = {
    response_policy_tokens?: number;
    id: string;
    provider?: 'openai' | 'anthropic' | 'gemini' | 'xai';
    selection?: string;
    reasoning?: {
        version: string;
        protocol: string;
        choices: Record<string, Record<string, unknown>>;
        source: string | null;
    };
    search?: { available: boolean; reason: string | null };
    tools: boolean;
    web_search: boolean;
    context_tokens: number;
    max_output_tokens: number;
};
export type SettingsData = {
    goal: string;
    tone: string;
    language: string;
    knowledge: boolean;
    web_search: boolean;
};
export type CoreAutoSelection = {
    provider: string;
    model: string;
    reason: string;
};
export type CrmRecordChoice = {
    id: string;
    label: string;
    kind: string;
    revision: number;
    return_url: string;
};
export type CrmDocumentChoice = { id: string; title: string; revision: string };
export type ProjectProps = {
    nativeWork?: { url: string };
    chatCrm?: {
        openUrl: string;
        locale: string | null;
        preselected: CrmRecordChoice | null;
        unavailable: boolean;
    };
    chatSkills?: { id: string; name: string; number: number }[];
    selectedSkill?: string | null;
    taskPanels?: { title: string; url: string }[];
    regulatoryGovernance?: string;
    consumption?: import('./consumption-notice').ConsumptionStatus;
    projectContextStatus?: {
        enabled: boolean;
        active_version_id: string | null;
    };
    coreApplication?: import('./core-application-notice').CoreApplication;
    coreAuto?: {
        available: boolean;
        reason: string | null;
        interactivePreview?: boolean;
    };
    sourceLimits: import('./source-limits').SourceLimits;
    voice: import('./voice-settings').VoiceAvailability;
    workspace: Workspace;
    project: {
        id: string;
        name: string;
        brand: { title: string; theme: string; mark: string };
        profile_id: string;
        profile_version: number;
        budget_limit: number;
        budget_used: number;
        budget_reserved: number;
    };
    coreStatus:
        | 'community'
        | 'core_evaluation_active'
        | 'core_private_pilot_active'
        | 'core_licensed_active'
        | 'core_unavailable';
    canAdminister: boolean;
    settings: Pick<SettingsData, 'knowledge' | 'web_search'>;
    versions: { id: string; version: number; digest: string }[];
    conversations: {
        id: string;
        title: string;
        project_id: string;
        pinned?: boolean;
    }[];
    conversationId: string | null;
    draftId?: string | null;
    models: Model[];
    defaultModel: string | null;
    reasoningPreferences?: Record<string, string>;
    documentFolders?: { id: string; name: string; parent_id: string | null }[];
    providerReady: boolean;
    canManage: boolean;
    isOperator: boolean;
};
export type Attachment = {
    id: string;
    name: string;
    status: string;
    sent: boolean;
    coverage: import('./source-coverage').SourceCoverage;
};
export type ContextOverview = {
    version: number;
    profile_version: number | null;
    workspace_sections: number;
    project_sections: number;
    memory_by_scope: { personal: number; project: number; workspace: number };
    document_sources: number;
    document_excerpts: number;
    skills: number;
    history_messages: number;
    provider_session_state_transferred: boolean | null;
};
export type Run = {
    chat_skill?: {
        id: string;
        name: string;
        number: number;
        scope: string;
    } | null;
    context_overview?: ContextOverview | null;
    model?: string;
    continuity?: {
        handoff: boolean;
        historical_tools_reexecuted: boolean;
        provider_session_state_transferred: boolean;
    } | null;
    runtime_mode?: 'community' | 'core_assembled' | 'core_bound_unattested';
    governance?: {
        delivery: string;
        codes: string[];
        comprehension_verified: boolean;
    } | null;
    routing?: CoreAutoSelection | null;
    document_intent?: { title: string; source: string } | null;
    cancel_requested?: boolean;
    display_state?: string;
    usage_pending?: boolean;
    id: string;
    state: string;
    output: string;
    error_code?: string;
    native_search_requested?: boolean;
    provider?: string;
    last_sequence: number;
};
export type Citation = {
    native_document?: { id: string; revision: string };
    coverage?: SourceCoverage;
    kind: string;
    chunk_id?: string;
    source_version?: string;
    page?: number;
    url?: string;
    title: string;
    purpose?: string;
};
export type ChatSnapshot = {
    messages: { id: string; role: string; content: string; run_id: string }[];
    runs: Run[];
    citations: Citation[];
    activity?: { run_id: string; tool: string; status: string }[];
    searchUsage?: {
        run_id: string;
        web_search_calls: number | null;
        search_usage?: { unit: string; count: number | null };
    }[];
    searchPresentations?: {
        run_id: string;
        html: string | null;
        expires_at: number | null;
        history_text?: string;
        citations?: { url: string; title: string }[];
    }[];
    attachments: Attachment[];
    coverage: {
        run_id: string;
        documents: {
            name: string;
            extraction?: { page_unit?: string };
            supplied_characters: number;
            supplied_pages: number[];
            strategy: string;
        }[];
    }[];
    budget: { used: number; held: number; limit: number };
};
