import { sourceReferenceLabel } from '@/ai/source-preparation';
import { useLocale, useT } from '@/platform/i18n';
import CopyMessage from '@/ai/copy-message';
import StreamedMarkdown from '@/ai/streamed-markdown';
import { greetingName } from '@/ai/chat-presentation';
import SourceCoverageDetails from '@/ai/source-coverage';
import { pdfPreparationProblem } from '@/ai/source-preparation';
import CoreApplicationNotice from '@/ai/core-application-notice';
import ConsumptionNotice from '@/ai/consumption-notice';
import ShareConversation from '@/ai/share-conversation';
import { sourceFileLimit, sourceLimitsText } from '@/ai/source-limits';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowUp,
    Cable,
    BookOpen,
    FileText,
    Globe,
    Paperclip,
    Plus,
    Square,
    Users,
    X,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { api, ApiError, base, humanError, humanRunError } from '@/ai/api';
import {
    AutoExecutionSummary,
    followAuto,
    type AutoExecution,
    type AutoTask,
} from '@/ai/core-auto-execution';
import { ComposerSkillChip, ComposerSkills } from '@/ai/composer-skills';
import { ComposerSources } from '@/ai/composer-sources';
import { ComposerCrm, CrmComposerChip } from '@/ai/composer-crm';
import { shouldSendOnEnter } from '@/ai/composer-behavior';
import {
    COMPOSER_LIMIT,
    needsPasteAttachment,
    pastedTextFile,
} from '@/ai/large-paste';
import ReasoningControl from '@/ai/reasoning-control';
import { modelReasoningPreference } from '@/ai/reasoning-selection';
import { useChatTypography } from '@/hooks/use-chat-typography';
import SafeMarkdown from '@/ai/markdown';
import SearchPresentation from '@/ai/search-presentation';
import RunSearchStatus from '@/ai/run-search-status';
import VoiceDictation from '@/ai/voice-dictation';
import { appendDictation } from '@/ai/voice-behavior';
import {
    chatMessages,
    isGenerating,
    isInterrupted,
    isStopped,
} from '@/ai/chat-run-behavior';
import ProjectSettings from '@/ai/project-settings';
import ChatPreferences from '@/ai/chat-preferences';
import { ProjectTaskPanels } from '@/ai/project-task-panels';
import type {
    Attachment,
    ChatSnapshot,
    Citation,
    CrmDocumentChoice,
    CrmRecordChoice,
    ProjectProps,
} from '@/ai/types';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuTrigger,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuCheckboxItem,
} from '@/components/ui/dropdown-menu';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import PlatformLayout from '@/platform/layout';
import CanvasDock from '@/documents/dock';
import { NativeWorkPanel, useNativeWork } from '@/ai/native-work';
import ResponseActions from '@/documents/response-actions';
import type { DocumentView } from '@/documents/types';

const activeStates = ['queued', 'running', 'cancelling'];
export default function Project(props: ProjectProps) {
    const uiLocale = useLocale();
    const translateUi = useT();
    const { style: chatTypographyStyle } = useChatTypography();
    const { project, workspace, models, providerReady, canManage } = props;
    const page = usePage();
    const pt = page.props.locale === 'pt_BR';
    const name = greetingName(page.props.auth.user.name);
    const [autoCanvas, setAutoCanvas] = useState(() => {
        try {
            return (
                typeof window !== 'undefined' &&
                localStorage.getItem('aiblue-canvas-auto') !== 'off'
            );
        } catch {
            return false;
        }
    });
    const [canvasDismissed, setCanvasDismissed] = useState('');
    const t = translateUi;
    const root = base(workspace),
        path = `${root}/projects/${project.id}`;
    const [conversation, setConversation] = useState(
        props.conversationId ?? '',
    );
    const conversationRef = useRef(conversation);
    const [snapshot, setSnapshot] = useState<ChatSnapshot | null>(null);
    const [input, setInput] = useState('');
    const [crmSelection, setCrmSelection] = useState<{
        project: string;
        record: CrmRecordChoice | null;
        documents: CrmDocumentChoice[];
    }>({
        project: project.id,
        record: props.chatCrm?.preselected ?? null,
        documents: [],
    });
    const crmRecord =
        props.chatCrm && crmSelection.project === project.id
            ? crmSelection.record
            : null;
    const crmDocuments = crmRecord ? crmSelection.documents : [];
    const crmEntry = props.chatCrm?.preselected;
    useEffect(() => {
        setCrmSelection((current) =>
            current.project !== project.id || crmEntry
                ? {
                      project: project.id,
                      record: crmEntry ?? null,
                      documents: [],
                  }
                : current,
        );
        if (crmEntry) setRoutingMode('manual');
    }, [project.id, crmEntry]);
    const [sourceSelection, setSourceSelection] = useState<{
        project: string;
        versions: string[];
    } | null>(null);
    const sourceVersions =
        sourceSelection?.project === project.id
            ? sourceSelection.versions
            : null;
    const [skillVersion, setSkillVersion] = useState(props.selectedSkill ?? '');
    const skillChoice = props.chatSkills?.find(
        (skill) => skill.id === skillVersion,
    );
    const [model, setModel] = useState(
        models.find((m) => m.selection === props.defaultModel)?.selection ??
            models[0]?.selection ??
            '',
    );
    const [routingMode, setRoutingMode] = useState<'manual' | 'core_auto'>(
        'manual',
    );
    const [autoTask, setAutoTask] = useState<AutoTask>('direct');
    const [autoExecution, setAutoExecution] = useState<AutoExecution | null>(
        null,
    );
    const [autoRun, setAutoRun] = useState<{
        conversation: string;
        url: string;
    } | null>(null);
    const autoUrl = autoRun?.conversation === conversation ? autoRun.url : '';
    const autoBusy = Boolean(
        autoUrl &&
        (!autoExecution ||
            ['queued', 'running', 'completed', 'settled', 'planned'].includes(
                autoExecution.trace.state,
            )),
    );
    const interactiveAuto =
        routingMode === 'core_auto' &&
        props.coreAuto?.interactivePreview === true;
    const [routingDecision, setRoutingDecision] = useState<{
        provider: string;
        model: string;
        reason: string;
        decision: string;
        request: string;
    } | null>(null);
    const [reasoning, setReasoning] = useState(
        modelReasoningPreference(
            props.reasoningPreferences?.[
                props.defaultModel ?? models[0]?.selection ?? ''
            ],
            models.find(
                (m) =>
                    m.selection ===
                    (props.defaultModel ?? models[0]?.selection),
            )?.reasoning?.choices,
        ),
    );
    const [reasoningNotice, setReasoningNotice] = useState('');
    const [web, setWeb] = useState(false);
    const [outputOverride, setOutputOverride] = useState('');
    const selectedOutputPolicy =
        models.find((m) => m.selection === model)?.response_policy_tokens ??
        models.find((m) => m.selection === model)?.max_output_tokens ??
        0;
    const outputInvalid =
        outputOverride !== '' &&
        (!Number.isInteger(Number(outputOverride)) ||
            Number(outputOverride) < 16 ||
            Number(outputOverride) > selectedOutputPolicy);
    const [voiceBusy, setVoiceBusy] = useState(false);
    const [submitting, setSubmitting] = useState(false),
        [stopBusy, setStopBusy] = useState(false),
        [stoppedLocally, setStoppedLocally] = useState(false);
    const stopIntent = useRef(false),
        stopGuard = useRef(false),
        pendingSubmission = useRef<{
            conversation: string;
            key: string;
            run: string;
        } | null>(null),
        stopScroll = useRef<number | null>(null);
    const [trashed, setTrashed] = useState(false);
    const [testVersion, setTestVersion] = useState('');
    const [busy, setBusy] = useState(false),
        [uploading, setUploading] = useState(false);
    const uploadGuard = useRef(false);
    const [pastes, setPastes] = useState<
        { file: File; text: string; uncertain: boolean }[]
    >([]);
    const pasteBusy = useRef(false);
    useEffect(() => {
        if (!pastes.length) return;
        const warn = (event: BeforeUnloadEvent) => {
            event.preventDefault();
            event.returnValue = '';
        };
        window.addEventListener('beforeunload', warn);
        const off = router.on('before', (event) => {
            // Creating the attachment's conversation preserves this component and draft.
            if (
                event.detail.visit.url.pathname ===
                    `${path}/chat/${conversationRef.current}` &&
                event.detail.visit.preserveState
            )
                return;
            if (
                !window.confirm(
                    t(
                        'Pasted text is not uploaded yet. Save a copy before leaving. Leave anyway?',
                        'O texto colado ainda não foi enviado. Salve uma cópia antes de sair. Sair mesmo assim?',
                    ),
                )
            )
                event.preventDefault();
        });
        return () => {
            window.removeEventListener('beforeunload', warn);
            off();
        };
    }, [pastes.length, path, t]);
    const [error, setError] = useState(''),
        [connection, setConnection] = useState('');
    const [uncertainKey, setUncertainKey] = useState('');
    const [detail, setDetail] = useState<Attachment | null>(null),
        [citation, setCitation] = useState('');
    const [dragging, setDragging] = useState(false);
    const submitGuard = useRef(false),
        createPromise = useRef<Promise<string> | null>(null);
    const fileInput = useRef<HTMLInputElement>(null),
        composer = useRef<HTMLTextAreaElement>(null),
        transcript = useRef<HTMLDivElement>(null);
    const detailTrigger = useRef<HTMLElement | null>(null);
    const requestKey = useRef({ hash: '', key: '' });
    const loadedConversation = useRef('');
    const draftKey = useCallback(
        (id: string) =>
            `aiblue-draft:${project.id}:${id || `new:${props.draftId ?? 'default'}`}`,
        [project.id, props.draftId],
    );
    const [canvas, setCanvas] = useState<DocumentView | null>(null);
    const nativeUrl = props.nativeWork?.url;
    const {
        state: native,
        unavailable: nativeUnavailable,
        refresh: refreshNative,
    } = useNativeWork(nativeUrl);
    const [nativeMode, setNativeMode] = useState(true);
    const [nativePlan, setNativePlan] = useState('');
    const [nativeReady, setNativeReady] = useState(false);
    const [canvasDirty, setCanvasDirty] = useState(false);
    const [canvasGeneration, setCanvasGeneration] = useState('');
    const [openedNativeRevision, setOpenedNativeRevision] = useState<
        string | null
    >(null);
    const [dismissedNative, setDismissedNative] = useState<string | null>(null);
    const nativeRequest = useRef<{ payload: string; key: string } | null>(null);
    const nativeRevision = native?.document?.revision;
    const nativeDocument = native?.document?.id;
    const nativeGenerated = native?.generated ?? '';
    const formal =
        !!nativeUrl &&
        nativeMode &&
        (native?.phase === 'ready' || native === null);
    useEffect(() => {
        if (!nativeUrl) return;
        if (!nativeDocument) {
            if (nativeUnavailable) setCanvas(null);
            return;
        }
        if (dismissedNative === nativeGenerated || canvasDirty) return;
        let active = true;
        void api<DocumentView>(`${path}/documents/${nativeDocument}`)
            .then((doc) => {
                if (!active) return;
                // A generated revision remounts the editor together with its actual document.
                setCanvas(doc);
                setCanvasGeneration(nativeGenerated);
                setOpenedNativeRevision(doc.revision.id);
            })
            .catch(() => {
                if (active) setCanvas(null);
            });
        return () => {
            active = false;
        };
    }, [
        nativeUrl,
        nativeDocument,
        nativeRevision,
        nativeGenerated,
        dismissedNative,
        canvasDirty,
        nativeUnavailable,
        path,
    ]);
    const canvasKey = `aiblue-open-canvas:${page.props.auth.user.id}:${project.id}:${conversation}`;
    useEffect(() => {
        setCanvas(null);
        setCanvasDismissed('');
        setDismissedNative(null);
        if (nativeUrl) return;
        const id = sessionStorage.getItem(canvasKey);
        if (!id) return;
        let active = true;
        void api<DocumentView>(`${path}/documents/${id}`)
            .then((doc) => {
                if (active) setCanvas(doc);
            })
            .catch(() => {
                sessionStorage.removeItem(canvasKey);
            });
        return () => {
            active = false;
        };
    }, [canvasKey, path, nativeUrl]);
    const canvasTrigger = useRef<HTMLElement | null>(null);
    const current = snapshot?.runs.at(-1);
    const displaySnapshot = snapshot && {
        ...snapshot,
        messages: chatMessages(snapshot.messages, snapshot.runs),
    };
    const live = isGenerating(current);
    const canvasRun = snapshot?.runs.find(
        (run) => run.id === canvas?.origin_run_id,
    );
    const closedCanvas =
        !!current &&
        (canvasDismissed === current.id ||
            sessionStorage.getItem(`${canvasKey}:dismissed:${current.id}`) ===
                '1');
    const automaticCanvasRun = useRef('');
    useEffect(() => {
        if (
            !autoCanvas ||
            closedCanvas ||
            canvas ||
            !current?.document_intent ||
            !live ||
            (current.provider === 'gemini' &&
                current.native_search_requested) ||
            automaticCanvasRun.current === current.id
        )
            return;
        const runId = current.id;
        automaticCanvasRun.current = runId;
        let active = true;
        void api<DocumentView>(
            `${path}/documents/from-run`,
            { run_id: runId },
            `canvas-run-${runId}`,
        )
            .then((doc) => {
                if (active) {
                    sessionStorage.setItem(canvasKey, doc.id);
                    setCanvas(doc);
                }
            })
            .catch(() => {
                /* Manual opening remains available after completion, with actionable feedback. */
            });
        return () => {
            active = false;
        };
    }, [
        autoCanvas,
        closedCanvas,
        canvasKey,
        current?.id,
        current?.document_intent?.source,
        live,
        path,
    ]);
    const attachments = snapshot?.attachments ?? [];
    const formalEnabled =
        !!native?.plans.some((plan) => plan.id === nativePlan) &&
        nativeReady &&
        input.trim().length >= 3 &&
        !busy &&
        !live &&
        !attachments.length &&
        !pastes.length &&
        !uploading;
    const ready =
        !uploading &&
        pastes.length === 0 &&
        attachments.every((a) => a.status === 'ready');
    const disabled =
        outputInvalid ||
        voiceBusy ||
        (!!conversation && !snapshot) ||
        busy ||
        autoBusy ||
        trashed ||
        !!live ||
        !!uncertainKey ||
        !providerReady ||
        (!!skillVersion && !skillChoice) ||
        props.coreStatus === 'core_unavailable' ||
        !model ||
        (interactiveAuto && autoTask === 'evidence_comparison'
            ? attachments.length !== 1
            : !input.trim()) ||
        !ready;

    useEffect(() => {
        const id = props.conversationId ?? '';
        if (id !== conversationRef.current) {
            conversationRef.current = id;
            setConversation(id);
            setSnapshot(null);
            setTrashed(false);
            setError('');
            setUncertainKey('');
            stopScroll.current = null;
            setStoppedLocally(false);
        }
        setInput(sessionStorage.getItem(draftKey(id)) ?? '');
        if (!submitGuard.current)
            setUncertainKey(
                sessionStorage.getItem(`aiblue-pending:${project.id}:${id}`) ??
                    '',
            );
    }, [props.conversationId, project.id, draftKey]);
    useEffect(() => {
        if (composer.current) {
            composer.current.style.height = 'auto';
            composer.current.style.height = `${Math.min(composer.current.scrollHeight, 180)}px`;
        }
    }, [input]);
    useEffect(() => {
        const node = transcript.current;
        if (!node || !snapshot) return;
        if (stopScroll.current !== null) {
            node.scrollTop = stopScroll.current;
            return;
        }
        if (
            loadedConversation.current !== conversation ||
            node.scrollHeight - node.scrollTop - node.clientHeight < 220
        )
            node.scrollTop = node.scrollHeight;
        loadedConversation.current = conversation;
    }, [snapshot, conversation]);
    const updateDraft = (value: string) => {
        setInput(value);
        sessionStorage.setItem(draftKey(conversationRef.current), value);
    };
    const failure = (e: unknown) =>
        setError(
            translateUi(
                humanError(
                    e instanceof Error ? e.message : 'request_failed',
                    false,
                ),
                humanError(
                    e instanceof Error ? e.message : 'request_failed',
                    true,
                ),
            ) +
                (e instanceof ApiError && e.retryAfter
                    ? t(
                          ` Try again in ${e.retryAfter}s.`,
                          ` Tente novamente em ${e.retryAfter}s.`,
                      )
                    : '') +
                (e instanceof ApiError && e.requestId
                    ? ` ${t('Request reference', 'Referência da solicitação')}: ${e.requestId}`
                    : ''),
        );
    const refresh = useCallback(
        async (id: string, signal?: AbortSignal) => {
            const data = await api<ChatSnapshot>(
                `${root}/conversations/${id}`,
                undefined,
                undefined,
                signal,
            );
            // An aborted or incomplete response must not replace the last usable chat.
            signal?.throwIfAborted();
            if (
                !data ||
                !Array.isArray(data.messages) ||
                !Array.isArray(data.runs) ||
                !Array.isArray(data.citations) ||
                !Array.isArray(data.attachments) ||
                !Array.isArray(data.coverage)
            )
                throw new Error('request_failed');
            if (conversationRef.current === id) setSnapshot(data);
            return data;
        },
        [root],
    );
    useEffect(() => {
        if (!conversation) return;
        let stopped = false,
            timer: ReturnType<typeof setTimeout>,
            delay = 1500,
            previous = '';
        const abort = new AbortController();
        const poll = async () => {
            try {
                const data = await refresh(conversation, abort.signal);
                if (stopped) return;
                setConnection('');
                const state = data.runs.at(-1)?.state;
                const preparing = data.attachments.some((a) =>
                    ['quarantined', 'processing'].includes(a.status),
                );
                if (!preparing && !activeStates.includes(state ?? '')) return;
                const version = JSON.stringify([
                    data.runs.at(-1)?.last_sequence,
                    data.attachments.map((a) => a.status),
                ]);
                delay =
                    version === previous ? Math.min(delay * 1.3, 8000) : 1500;
                previous = version;
            } catch (e) {
                if (stopped || abort.signal.aborted) return;
                if (e instanceof ApiError && e.status === 410) {
                    setTrashed(true);
                    setSnapshot(null);
                    setConnection(
                        t(
                            'This conversation is in trash. Restore it from Conversation trash in the sidebar. No message will be resent.',
                            'Esta conversa está na lixeira. Restaure na Lixeira de conversas da barra lateral. Nenhuma mensagem será reenviada.',
                        ),
                    );
                    return;
                }
                if (
                    e instanceof ApiError &&
                    [401, 403, 404, 419].includes(e.status)
                ) {
                    setConnection(
                        t(
                            'Access expired. Sign in again to recover the saved conversation.',
                            'O acesso expirou. Entre novamente para recuperar a conversa salva.',
                        ),
                    );
                    return;
                }
                delay =
                    e instanceof ApiError && e.retryAfter
                        ? Math.max(e.retryAfter * 1000, 5000)
                        : Math.min(delay * 2, 30000);
                setConnection(
                    t(
                        'Recovering saved progress. No message will be resent.',
                        'Recuperando o progresso salvo. Nenhuma mensagem será reenviada.',
                    ),
                );
            }
            timer = setTimeout(() => void poll(), delay);
        };
        void poll();
        return () => {
            stopped = true;
            abort.abort();
            clearTimeout(timer);
        };
    }, [conversation, refresh, busy, uploading, pt]);
    useEffect(() => {
        if (
            !current ||
            current.state !== 'failed' ||
            isStopped(current) ||
            isInterrupted(current)
        )
            return;
        if (sessionStorage.getItem(draftKey(conversation))) return;
        const original = snapshot?.messages.find(
            (m) => m.run_id === current.id && m.role === 'user',
        );
        if (original) {
            sessionStorage.setItem(draftKey(conversation), original.content);
            setInput(original.content);
        }
    }, [current, snapshot, conversation, draftKey]);
    const selectSources = (versions: string[] | null) => {
        setSourceSelection(
            versions === null ? null : { project: project.id, versions },
        );
        if (versions !== null && interactiveAuto) setRoutingMode('manual');
        setRoutingDecision(null);
    };
    const selectCrm = (record: CrmRecordChoice | null) => {
        setCrmSelection({ project: project.id, record, documents: [] });
        setRoutingMode('manual');
        setRoutingDecision(null);
        const url = new URL(window.location.href);
        if (url.searchParams.has('crm_record')) {
            url.searchParams.delete('crm_record');
            url.searchParams.delete('crm_locale');
            window.history.replaceState(window.history.state, '', url);
        }
    };
    const selectSkill = (version: string) => {
        setSkillVersion(version);
        setRoutingMode('manual');
        setRoutingDecision(null);
    };
    const ensureConversation = async () => {
        if (conversationRef.current) return conversationRef.current;
        if (!createPromise.current)
            createPromise.current = api<{ id: string }>(
                `${path}/conversations`,
                { title: t('New chat', 'Nova conversa') },
            )
                .then((r) => {
                    const value = composer.current?.value ?? input;
                    sessionStorage.setItem(draftKey(r.id), value);
                    sessionStorage.removeItem(draftKey(''));
                    conversationRef.current = r.id;
                    setConversation(r.id);
                    router.visit(`${path}/chat/${r.id}`, {
                        replace: true,
                        preserveState: true,
                        preserveScroll: true,
                    });
                    return r.id;
                })
                .finally(() => {
                    createPromise.current = null;
                });
        return createPromise.current;
    };
    const attach = async (
        file: File,
        acknowledged?: () => void,
    ): Promise<'deferred' | 'rejected' | 'uncertain' | 'accepted'> => {
        if (uploadGuard.current || submitGuard.current || live || trashed)
            return 'deferred';

        if (
            !/\.(pdf|doc|docx|csv|xls|xlsx|txt|md|jpg|jpeg|png|webp)$/i.test(
                file.name,
            ) ||
            file.size > sourceFileLimit(file.name, props.sourceLimits)
        ) {
            setError(
                sourceLimitsText(
                    props.sourceLimits,
                    pt,
                    translateUi,
                    uiLocale,
                ) +
                    t(
                        ' Chat also accepts UTF-8 CSV, XLS and XLSX within the text file limit. Spreadsheet cells are bounded; formulas are never calculated.',
                        ' O Chat também aceita CSV UTF-8, XLS e XLSX no limite de arquivo de texto. As células são limitadas; fórmulas nunca são calculadas.',
                    ),
            );
            return 'rejected';
        }
        uploadGuard.current = true;
        setUploading(true);
        setError('');
        let dispatched = false;
        let stored = false;
        try {
            const id = await ensureConversation();
            const data = new FormData();
            data.append('file', file);
            dispatched = true;
            const upload = await api<{ id: string }>(
                `${path}/conversations/${id}/attachments`,
                data,
            );
            if (!upload.id) throw new Error('request_failed');
            stored = true;
            const latest = await refresh(id);
            if (
                acknowledged &&
                !latest.attachments.some((a) => a.id === upload.id)
            ) {
                throw new Error('request_failed');
            }
            acknowledged?.();
            return 'accepted';
        } catch (e) {
            failure(e);
            if (stored) return 'uncertain';
            return !dispatched ||
                (e instanceof ApiError &&
                    e.status >= 400 &&
                    e.status < 500 &&
                    e.status !== 408)
                ? 'rejected'
                : 'uncertain';
        } finally {
            uploadGuard.current = false;
            setUploading(false);
            if (fileInput.current) fileInput.current.value = '';
            composer.current?.focus();
        }
    };
    const uploadPaste = async (paste: {
        file: File;
        text: string;
        uncertain: boolean;
    }) => {
        if (
            uploadGuard.current ||
            pasteBusy.current ||
            submitGuard.current ||
            live ||
            trashed
        )
            return;
        pasteBusy.current = true;
        try {
            if (paste.uncertain) {
                // Read before any explicit retry: the upload may have succeeded even if its response was lost.
                if (conversationRef.current) {
                    const latest = await refresh(conversationRef.current);
                    if (
                        latest.attachments.some(
                            (a) => a.name === paste.file.name,
                        )
                    ) {
                        setPastes((items) =>
                            items.filter((item) => item.file !== paste.file),
                        );
                        return;
                    }
                }
                // An ambiguous upload is never silently replayed. Keep the exact local copy available.
                setError(
                    t(
                        'Upload not confirmed. Save the pasted file and check the conversation before attaching it again.',
                        'Envio não confirmado. Salve o arquivo colado e confira a conversa antes de anexá-lo novamente.',
                    ),
                );
                return;
            }
            const result = await attach(paste.file, () =>
                setPastes((items) =>
                    items.filter((item) => item.file !== paste.file),
                ),
            );
            if (result === 'uncertain') {
                setPastes((items) =>
                    items.map((item) =>
                        item.file === paste.file
                            ? { ...item, uncertain: true }
                            : item,
                    ),
                );
            }
        } catch (e) {
            failure(e);
        } finally {
            pasteBusy.current = false;
        }
    };
    const recover = async () => {
        if (!uncertainKey) return;
        setBusy(true);
        try {
            const r = await api<{
                run: { conversation_id: string } | null;
                request_status?: string;
                rejection?: { reason: string; request_id: string } | null;
            }>(`${root}/runs/recover?key=${encodeURIComponent(uncertainKey)}`);
            if (r.run) {
                await refresh(r.run.conversation_id);
                setUncertainKey('');
                sessionStorage.removeItem(
                    `aiblue-pending:${project.id}:${conversationRef.current}`,
                );
                setError('');
            } else if (
                r.request_status === 'rejected_before_generation' &&
                r.rejection
            ) {
                setUncertainKey('');
                sessionStorage.removeItem(
                    `aiblue-pending:${project.id}:${conversationRef.current}`,
                );
                setError(
                    translateUi(
                        humanError(r.rejection.reason, false),
                        humanError(r.rejection.reason, true),
                    ) +
                        ` ${t('Request reference', 'Referência da solicitação')}: ${r.rejection.request_id}`,
                );
            } else
                setError(
                    t(
                        'No accepted run found yet. Wait and check again. Nothing will be automatically resent; contact the administrator if this persists.',
                        'Nenhuma execução aceita encontrada ainda. Aguarde e confira novamente. Nada será reenviado automaticamente; contate o administrador se persistir.',
                    ),
                );
        } catch (e) {
            failure(e);
        } finally {
            setBusy(false);
        }
    };
    const send = async () => {
        if (formal) {
            if (!nativeUrl || !native || !formalEnabled || submitGuard.current)
                return;
            const request = {
                action: 'start',
                dossier: native.digest,
                instruction: input.trim(),
                approved: true,
                plan: nativePlan,
            };
            const payload = JSON.stringify(request);
            if (nativeRequest.current?.payload !== payload)
                nativeRequest.current = { payload, key: crypto.randomUUID() };
            submitGuard.current = true;
            setBusy(true);
            setError('');
            try {
                await api(nativeUrl, {
                    ...request,
                    key: nativeRequest.current.key,
                });
                updateDraft('');
                setNativeReady(false);
                refreshNative();
            } catch (e) {
                failure(e);
                refreshNative();
            } finally {
                submitGuard.current = false;
                setBusy(false);
            }
            return;
        }
        if (
            submitGuard.current ||
            uploadGuard.current ||
            pasteBusy.current ||
            disabled
        )
            return;
        submitGuard.current = true;
        setBusy(true);
        setSubmitting(true);
        setStoppedLocally(false);
        stopIntent.current = false;
        stopScroll.current = null;
        setError('');
        const submittedText = input.trim();
        let id = conversationRef.current,
            key = '';
        try {
            id = await ensureConversation();
            if (stopIntent.current) {
                setStoppedLocally(true);
                if (!composer.current?.value) updateDraft(submittedText);
                return;
            }
            let payload: Record<string, unknown> = {
                conversation_id: id,
                input: submittedText,
                model: models.find((m) => m.selection === model)?.id ?? '',
                provider:
                    models.find((m) => m.selection === model)?.provider ??
                    'openai',
                reasoning,
                web_search: skillChoice ? false : web,
                ...(skillChoice ? { skill_version: skillChoice.id } : {}),
                ...(sourceVersions !== null
                    ? { knowledge_source_versions: sourceVersions }
                    : {}),
                ...(crmRecord
                    ? {
                          crm_record: {
                              id: crmRecord.id,
                              revision: crmRecord.revision,
                          },
                          crm_documents: crmDocuments.map(
                              ({ id, revision }) => ({ id, revision }),
                          ),
                      }
                    : {}),
                document_mode: 'analyze',
                ...(outputOverride !== ''
                    ? { max_response_tokens: Number(outputOverride) }
                    : {}),
                ...(testVersion ? { test_profile_id: testVersion } : {}),
            };
            if (
                interactiveAuto &&
                !skillChoice &&
                !crmRecord &&
                sourceVersions === null
            ) {
                const body = {
                    conversation_id: id,
                    task: autoTask,
                    ...(autoTask === 'direct' ? { input: submittedText } : {}),
                };
                const hash = JSON.stringify(body);
                if (requestKey.current.hash !== hash)
                    requestKey.current = { hash, key: crypto.randomUUID() };
                const { id: execution } = await api<{ id: string }>(
                    `${path}/core-auto/executions`,
                    body,
                    requestKey.current.key,
                );
                requestKey.current = { hash: '', key: '' };
                updateDraft('');
                setAutoExecution(null);
                setAutoRun({
                    conversation: id,
                    url: `${path}/core-auto/executions/${execution}`,
                });
                return;
            }
            if (routingMode === 'core_auto' && !skillChoice && !crmRecord) {
                const request = JSON.stringify(payload);
                if (!routingDecision || routingDecision.request !== request) {
                    const choice = await api<{
                        provider: string;
                        model: string;
                        reason: string;
                        decision: string;
                    }>(`${path}/core-auto/preview`, payload);
                    if (!stopIntent.current)
                        setRoutingDecision({ ...choice, request });
                    return;
                }
                payload = {
                    ...payload,
                    routing_mode: 'core_auto',
                    routing_decision: routingDecision.decision,
                };
            }
            const hash = JSON.stringify(payload);
            if (requestKey.current.hash !== hash)
                requestKey.current = { hash, key: crypto.randomUUID() };
            key = requestKey.current.key;
            pendingSubmission.current = { conversation: id, key, run: '' };
            sessionStorage.setItem(`aiblue-pending:${project.id}:${id}`, key);
            updateDraft('');
            const accepted = await api<{ id: string; state: string }>(
                `${path}/runs`,
                payload,
                key,
            );
            if (pendingSubmission.current)
                pendingSubmission.current.run = accepted.id;
            if (stopIntent.current)
                await api(`${path}/runs/${accepted.id}/cancel`, {});
            requestKey.current = { hash: '', key: '' };
            sessionStorage.removeItem(`aiblue-pending:${project.id}:${id}`);
            setUncertainKey('');
            setTestVersion('');
            setSourceSelection(null);
            await refresh(id);
            router.reload({ only: ['conversations', 'activeConversation'] });
        } catch (e) {
            setRoutingDecision(null);
            failure(e);
            if (!composer.current?.value) updateDraft(submittedText);
            if (!(e instanceof ApiError) || e.status >= 500) {
                setUncertainKey(key);
            } else
                sessionStorage.removeItem(`aiblue-pending:${project.id}:${id}`);
        } finally {
            submitGuard.current = false;
            setBusy(false);
            setSubmitting(false);
            pendingSubmission.current = null;
            composer.current?.focus();
        }
    };
    useEffect(() => {
        if (!autoUrl) return;
        const controller = new AbortController();
        void followAuto(autoUrl, setAutoExecution, controller.signal).catch(
            () => {
                if (!controller.signal.aborted)
                    setError('Core Auto status is temporarily unavailable.');
            },
        );
        return () => controller.abort();
    }, [autoUrl]);
    const stopGenerating = async () => {
        if (stopGuard.current) return;
        stopGuard.current = true;
        stopIntent.current = true;
        setStopBusy(true);
        stopScroll.current = transcript.current?.scrollTop ?? 0;
        try {
            const pending = pendingSubmission.current;
            let result: { requested: boolean } | null = null;
            if (pending?.run)
                result = await api(`${path}/runs/${pending.run}/cancel`, {});
            else if (pending?.key)
                result = await api(`${path}/stop-pending`, {
                    conversation_id: pending.conversation,
                    key: pending.key,
                });
            else if (current && isGenerating(current))
                result = await api(`${path}/runs/${current.id}/cancel`, {});
            setStoppedLocally(result?.requested ?? submitting);
            if (conversationRef.current) await refresh(conversationRef.current);
        } catch (e) {
            failure(e);
        } finally {
            stopGuard.current = false;
            setStopBusy(false);
        }
    };
    const remove = async (a: Attachment) => {
        setBusy(true);
        try {
            await api(
                `${path}/conversations/${conversation}/attachments/${a.id}/remove`,
                {},
            );
            await refresh(conversation);
        } catch (e) {
            failure(e);
        } finally {
            setBusy(false);
            composer.current?.focus();
        }
    };
    const openCitation = async (c: Citation, trigger: HTMLElement) => {
        if (c.native_document) {
            router.visit(
                `${path}/documents/${encodeURIComponent(c.native_document.id)}?revision=${encodeURIComponent(c.native_document.revision)}`,
            );
            return;
        }
        detailTrigger.current = trigger;
        try {
            const r = await api<{
                name: string;
                page: number;
                text: string;
                coverage?: import('@/ai/source-preparation').SourceCoverage;
            }>(
                `${root}/citations/${c.chunk_id}?conversation_id=${conversation}`,
            );
            setCitation(
                `${r.name} · ${sourceReferenceLabel(r.coverage, r.page, t)}\n\n${r.text}`,
            );
        } catch (e) {
            failure(e);
        }
    };
    return (
        <PlatformLayout chatMode>
            <Head title={project.brand.title}>
                <meta name="robots" content="noindex,nofollow" />
                <link rel="icon" href={`/brand/${project.brand.mark}.svg`} />
            </Head>
            <div className="flex min-h-0 flex-1">
                <div
                    className="chat-workspace min-w-0 flex-1"
                    data-project-theme={project.brand.theme}
                    onDragOver={(e) => {
                        if (e.dataTransfer.types.includes('Files')) {
                            e.preventDefault();
                            setDragging(true);
                        }
                    }}
                    onDragLeave={(e) => {
                        if (!e.currentTarget.contains(e.relatedTarget as Node))
                            setDragging(false);
                    }}
                    onDrop={(e) => {
                        e.preventDefault();
                        setDragging(false);
                        if (e.dataTransfer.files.length !== 1) {
                            setError(
                                t(
                                    'Attach one file at a time.',
                                    'Anexe um arquivo por vez.',
                                ),
                            );
                            return;
                        }
                        const f = e.dataTransfer.files[0];
                        if (f) void attach(f);
                    }}
                >
                    <header className="mx-auto flex w-full max-w-[52rem] shrink-0 flex-wrap items-center gap-2 px-4 py-2">
                        <span className="mr-auto min-w-0 truncate text-sm text-muted-foreground">
                            {project.brand.title}
                        </span>
                        <span
                            className="text-xs text-muted-foreground"
                            role={
                                props.coreStatus === 'core_unavailable'
                                    ? 'status'
                                    : undefined
                            }
                        >
                            {current?.runtime_mode === 'community'
                                ? 'Community'
                                : current?.runtime_mode === 'core_assembled'
                                  ? t(
                                        'Core-assembled · checks in diagnostic',
                                        'Core montado · verificações no diagnóstico',
                                    )
                                  : current?.runtime_mode ===
                                      'core_bound_unattested'
                                    ? t(
                                          'Core-bound · historical assembly unattested',
                                          'Core vinculado · montagem histórica sem atestado',
                                      )
                                    : props.coreStatus ===
                                        'core_private_pilot_active'
                                      ? t(
                                            'Core applied to project · licensed',
                                            'Core aplicado ao projeto · licenciado',
                                        )
                                      : props.coreStatus ===
                                          'core_evaluation_active'
                                        ? t(
                                              'Core configured · evaluation',
                                              'Core configurado · avaliação',
                                          )
                                        : props.coreStatus ===
                                            'core_unavailable'
                                          ? t(
                                                'Core unavailable · contact an administrator',
                                                'Core indisponível · contate um administrador',
                                            )
                                          : 'Community'}
                        </span>
                        <label className="sr-only" htmlFor="chat-model">
                            {t('Model', 'Modelo')}
                        </label>
                        <select
                            id="chat-model"
                            className="max-w-[13rem] rounded-lg border-0 bg-background px-2 py-2 text-sm"
                            value={
                                routingMode === 'core_auto'
                                    ? '__core_auto__'
                                    : model
                            }
                            onChange={(e) => {
                                const next = e.target.value;
                                setRoutingDecision(null);
                                if (next === '__core_auto__') {
                                    setRoutingMode('core_auto');
                                    return;
                                }
                                setRoutingMode('manual');
                                const supported = models.find(
                                    (m) => m.selection === next,
                                )?.reasoning?.choices ?? { default: {} };
                                const saved =
                                    props.reasoningPreferences?.[next];
                                const choice = modelReasoningPreference(
                                    saved,
                                    supported,
                                );
                                setReasoningNotice(
                                    reasoning !== choice ||
                                        (!!saved && saved !== choice)
                                        ? t(
                                              'Reasoning changed to the saved setting or model default for this model.',
                                              'O raciocínio mudou para a preferência salva ou padrão deste modelo.',
                                          )
                                        : '',
                                );
                                setReasoning(choice);
                                setOutputOverride('');
                                setModel(next);
                                setWeb(false);
                            }}
                            disabled={!!live || busy}
                        >
                            <option
                                value="__core_auto__"
                                disabled={
                                    !!crmRecord ||
                                    !props.coreAuto?.available ||
                                    (sourceVersions !== null &&
                                        props.coreAuto.interactivePreview)
                                }
                            >
                                {props.coreAuto?.available
                                    ? 'Core Auto'
                                    : t(
                                          'Core Auto · unavailable',
                                          'Core Auto · indisponível',
                                      )}
                            </option>
                            {models.length ? (
                                models.map((m) => (
                                    <option
                                        key={m.selection}
                                        value={m.selection}
                                    >
                                        {
                                            {
                                                openai: 'OpenAI',
                                                anthropic: 'Claude',
                                                gemini: 'Gemini',
                                                xai: 'Grok',
                                            }[m.provider ?? 'openai']
                                        }{' '}
                                        · {m.id}
                                    </option>
                                ))
                            ) : (
                                <option value="">
                                    {t(
                                        'No enabled model',
                                        'Nenhum modelo habilitado',
                                    )}
                                </option>
                            )}
                        </select>
                        {interactiveAuto && (
                            <label className="flex w-full flex-wrap items-center gap-2 text-xs">
                                {t('Core Auto task', 'Tarefa do Core Auto')}
                                <select
                                    aria-label={t(
                                        'Core Auto task',
                                        'Tarefa do Core Auto',
                                    )}
                                    value={autoTask}
                                    onChange={(event) =>
                                        setAutoTask(
                                            event.target.value as AutoTask,
                                        )
                                    }
                                >
                                    <option value="direct">
                                        {t(
                                            'Direct question',
                                            'Pergunta direta',
                                        )}{' '}
                                        · CD1
                                    </option>
                                    <option value="evidence_comparison">
                                        {t(
                                            'Compare notice periods',
                                            'Comparar prazos de aviso',
                                        )}{' '}
                                        · CD4
                                    </option>
                                </select>
                                <span>
                                    {t(
                                        'Simulation · Use a new conversation.',
                                        'Simulação · Use uma nova conversa.',
                                    )}
                                </span>
                            </label>
                        )}
                        {routingMode === 'core_auto' && !interactiveAuto && (
                            <p
                                role="status"
                                className="w-full text-xs text-muted-foreground"
                            >
                                {routingDecision
                                    ? `${routingDecision.provider} · ${routingDecision.model} — ${t('Fits the task and workspace policy. Press Send to confirm; or choose a model manually.', 'Compatível com a tarefa e a política do workspace. Pressione Enviar para confirmar ou escolha um modelo manualmente.')}`
                                    : t(
                                          'Core Auto will propose a permitted model before you confirm sending. No classification model call.',
                                          'Core Auto proporá um modelo permitido antes de você confirmar o envio. Sem chamada de IA para classificação.',
                                      )}
                            </p>
                        )}
                        {current?.routing && (
                            <p className="w-full text-xs text-muted-foreground">
                                {t(
                                    'Last Core Auto response',
                                    'Última resposta Core Auto',
                                )}
                                : {current.routing.provider} ·{' '}
                                {current.routing.model}
                            </p>
                        )}
                        {current?.model &&
                            `${current.provider}:${current.model}` !==
                                model && (
                                <p
                                    role="status"
                                    className="w-full text-xs text-muted-foreground"
                                >
                                    {t(
                                        'Model switch: authorized project context, approved memory and conversation history are reused. Private provider reasoning and native tool sessions are not transferred. Restricted artifacts may block sending.',
                                        'Troca de modelo: contexto autorizado do projeto, memória aprovada e histórico são reutilizados. Raciocínio privado e sessões nativas de ferramentas não são transferidos. Artefatos restritos podem bloquear o envio.',
                                    )}
                                </p>
                            )}
                        {reasoningNotice && (
                            <p
                                role="status"
                                className="w-full text-xs text-muted-foreground"
                            >
                                {reasoningNotice}
                            </p>
                        )}
                        <ReasoningControl
                            model={models.find((m) => m.selection === model)}
                            value={reasoning}
                            outputPolicy={selectedOutputPolicy}
                            outputOverride={outputOverride}
                            onOutputOverride={setOutputOverride}
                            disabled={!!live || busy}
                            notice={reasoningNotice}
                            onChange={async (value) => {
                                const selected = models.find(
                                    (m) => m.selection === model,
                                );
                                if (!selected) return;
                                setBusy(true);
                                try {
                                    await api(`${path}/reasoning`, {
                                        provider: selected.provider ?? 'openai',
                                        model: selected.id,
                                        selection: value,
                                    });
                                    setReasoning(value);
                                    setReasoningNotice(
                                        t(
                                            'Reasoning preference saved for this project and model.',
                                            'Preferência de raciocínio salva para este projeto e modelo.',
                                        ),
                                    );
                                    router.reload({
                                        only: ['reasoningPreferences'],
                                    });
                                } finally {
                                    setBusy(false);
                                }
                            }}
                        />
                        {current?.chat_skill && (
                            <span className="rounded-md bg-muted px-2 py-1 text-xs">
                                {t('Used Skill', 'Skill usada')}:{' '}
                                {current.chat_skill.name} · v
                                {current.chat_skill.number}
                            </span>
                        )}
                        <ProjectTaskPanels
                            key={path}
                            panels={props.taskPanels ?? []}
                            closeLabel={t('Close', 'Fechar')}
                        />
                        <ChatPreferences
                            key={path}
                            path={path}
                            pt={pt}
                            projectContextEnabled={
                                !!props.projectContextStatus?.enabled
                            }
                            contextOverview={current?.context_overview}
                            autoCanvas={autoCanvas}
                            onAutoCanvasChange={(enabled) => {
                                setAutoCanvas(enabled);
                                try {
                                    localStorage.setItem(
                                        'aiblue-canvas-auto',
                                        enabled ? 'on' : 'off',
                                    );
                                } catch {
                                    setConnection(
                                        t(
                                            'Canvas preference applies to this visit; browser storage is unavailable.',
                                            'A preferência do Canvas vale nesta visita; o armazenamento do navegador está indisponível.',
                                        ),
                                    );
                                }
                            }}
                        />
                        {conversation && (
                            <ShareConversation
                                key={conversation}
                                endpoint={`${base(workspace)}/conversations/${conversation}/shares`}
                                pt={pt}
                            />
                        )}
                        <Button variant="ghost" size="icon" asChild>
                            <Link
                                href={`${path}/participants`}
                                aria-label={t(
                                    'Project participants',
                                    'Participantes do projeto',
                                )}
                                title={t(
                                    'Project participants',
                                    'Participantes do projeto',
                                )}
                            >
                                <Users aria-hidden="true" />
                            </Link>
                        </Button>
                        {canManage && (
                            <ProjectSettings
                                props={props}
                                selection={model}
                                onTest={setTestVersion}
                            />
                        )}
                    </header>
                    <div
                        ref={transcript}
                        onScroll={(e) => {
                            if (stopScroll.current !== null)
                                stopScroll.current = e.currentTarget.scrollTop;
                        }}
                        className="min-h-0 flex-1 overflow-y-auto overscroll-contain"
                        aria-label={t('Conversation', 'Conversa')}
                        tabIndex={0}
                    >
                        <div className="mx-auto w-full max-w-[52rem] space-y-7 px-5 pt-5 pb-10 sm:px-7">
                            {nativeUrl && (
                                <NativeWorkPanel
                                    url={nativeUrl}
                                    state={native}
                                    dirty={canvasDirty}
                                    revisionSynced={
                                        !!nativeRevision &&
                                        openedNativeRevision === nativeRevision
                                    }
                                    refresh={refreshNative}
                                    unavailable={nativeUnavailable}
                                    openCanvas={
                                        nativeDocument && !canvas
                                            ? () => setDismissedNative(null)
                                            : undefined
                                    }
                                />
                            )}
                            <CoreApplicationNotice
                                value={props.coreApplication}
                                pt={pt}
                            />
                            {!nativeUrl && !snapshot?.messages.length && (
                                <div className="flex min-h-[35dvh] flex-col items-center justify-center text-center">
                                    <h1 className="text-2xl font-medium tracking-tight">
                                        {trashed
                                            ? t(
                                                  'Conversation in trash',
                                                  'Conversa na lixeira',
                                              )
                                            : conversation && !snapshot
                                              ? t(
                                                    'Loading conversation…',
                                                    'Carregando conversa…',
                                                )
                                              : t(
                                                    name
                                                        ? `How can I help, ${name}?`
                                                        : 'How can I help?',
                                                    name
                                                        ? `Como posso ajudar, ${name}?`
                                                        : 'Como posso ajudar?',
                                                )}
                                    </h1>
                                    <p className="mt-3 max-w-sm text-sm leading-6 text-muted-foreground">
                                        {trashed
                                            ? t(
                                                  'Restore this conversation from Conversation trash in the sidebar. Content is retained and requests will not be resent.',
                                                  'Restaure na Lixeira de conversas da barra lateral. O conteúdo está preservado e as solicitações não serão reenviadas.',
                                              )
                                            : t(
                                                  'Ask a question or attach a document. Files stay in this conversation.',
                                                  'Faça uma pergunta ou anexe um documento. Os arquivos ficam nesta conversa.',
                                              )}
                                    </p>
                                </div>
                            )}
                            {displaySnapshot?.messages.map((m) => (
                                <article
                                    key={m.id}
                                    style={chatTypographyStyle}
                                    id={`response-${m.id}`}
                                    aria-label={
                                        m.role === 'user'
                                            ? t('Your message', 'Sua mensagem')
                                            : t(
                                                  'Assistant response',
                                                  'Resposta do assistente',
                                              )
                                    }
                                    className={
                                        m.role === 'user'
                                            ? 'ml-auto w-fit max-w-[88%] rounded-2xl bg-muted px-4 py-2.5 text-sm leading-7 whitespace-pre-wrap'
                                            : 'min-w-0 text-[0.95rem] leading-7'
                                    }
                                >
                                    {m.role === 'assistant' &&
                                        displaySnapshot.runs.find(
                                            (r) => r.id === m.run_id,
                                        )?.model && (
                                            <p
                                                className="mb-1 text-xs text-muted-foreground"
                                                aria-label={t(
                                                    'Originating model',
                                                    'Modelo de origem',
                                                )}
                                            >
                                                {
                                                    displaySnapshot.runs.find(
                                                        (r) =>
                                                            r.id === m.run_id,
                                                    )?.provider
                                                }{' '}
                                                ·{' '}
                                                {
                                                    displaySnapshot.runs.find(
                                                        (r) =>
                                                            r.id === m.run_id,
                                                    )?.model
                                                }
                                            </p>
                                        )}
                                    {m.partial && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'Partial response',
                                                'Resposta parcial',
                                            )}
                                        </p>
                                    )}
                                    {m.role === 'user' ? (
                                        <>
                                            <span>{m.content}</span>
                                            <CopyMessage
                                                content={m.content}
                                                pt={pt}
                                                user
                                            />
                                        </>
                                    ) : displaySnapshot.searchPresentations?.some(
                                          (p) => p.run_id === m.run_id,
                                      ) ? (
                                        displaySnapshot.searchPresentations
                                            .filter(
                                                (p) => p.run_id === m.run_id,
                                            )
                                            .map((p) => (
                                                <SearchPresentation
                                                    key={p.run_id}
                                                    html={p.html}
                                                    citations={p.citations}
                                                    historyText={p.history_text}
                                                    expiresAt={p.expires_at}
                                                    pending={displaySnapshot.runs.some(
                                                        (r) =>
                                                            r.id === p.run_id &&
                                                            activeStates.includes(
                                                                r.state,
                                                            ),
                                                    )}
                                                    pt={pt}
                                                >
                                                    <SafeMarkdown
                                                        assistant={
                                                            m.role ===
                                                            'assistant'
                                                        }
                                                    >
                                                        {m.content}
                                                    </SafeMarkdown>
                                                </SearchPresentation>
                                            ))
                                    ) : (
                                        <SafeMarkdown
                                            assistant={m.role === 'assistant'}
                                        >
                                            {m.content}
                                        </SafeMarkdown>
                                    )}
                                    {m.role === 'assistant' &&
                                        displaySnapshot.runs.some(
                                            (r) =>
                                                r.id === m.run_id &&
                                                r.state === 'completed',
                                        ) && (
                                            <ResponseActions
                                                workspace={workspace}
                                                project={project}
                                                conversation={conversation}
                                                message={m}
                                                onReuseQuestion={() => {
                                                    const question =
                                                        displaySnapshot.messages.find(
                                                            (q) =>
                                                                q.run_id ===
                                                                    m.run_id &&
                                                                q.role ===
                                                                    'user',
                                                        );
                                                    if (!question) return;
                                                    if (input.trim()) {
                                                        setError(
                                                            t(
                                                                'Your current draft was kept. Save or clear it before reusing another question.',
                                                                'Seu rascunho foi mantido. Salve ou limpe antes de reutilizar outra pergunta.',
                                                            ),
                                                        );
                                                        return;
                                                    }
                                                    requestKey.current = {
                                                        hash: '',
                                                        key: '',
                                                    };
                                                    updateDraft(
                                                        question.content,
                                                    );
                                                    setConnection(
                                                        t(
                                                            'Review the question and current settings before sending. A new request may consume tokens; the previous response is preserved. Nothing was resent.',
                                                            'Revise a pergunta e as configurações antes de enviar. Uma nova solicitação pode consumir tokens; a resposta anterior foi preservada. Nada foi reenviado.',
                                                        ),
                                                    );
                                                    composer.current?.focus();
                                                }}
                                                autoOpen={
                                                    autoCanvas &&
                                                    !closedCanvas &&
                                                    m.run_id === current?.id &&
                                                    !!current.document_intent &&
                                                    !canvas
                                                }
                                                documentIntent={
                                                    displaySnapshot.runs.find(
                                                        (r) =>
                                                            r.id === m.run_id,
                                                    )?.document_intent
                                                }
                                                folders={
                                                    props.documentFolders ?? []
                                                }
                                                pt={pt}
                                                restricted={displaySnapshot.runs.some(
                                                    (r) =>
                                                        r.id === m.run_id &&
                                                        r.provider ===
                                                            'gemini' &&
                                                        r.native_search_requested,
                                                )}
                                                onCanvas={(doc) => {
                                                    canvasTrigger.current =
                                                        document.activeElement as HTMLElement;
                                                    sessionStorage.setItem(
                                                        canvasKey,
                                                        doc.id,
                                                    );
                                                    setCanvas(doc);
                                                }}
                                            />
                                        )}
                                    {m.role === 'assistant' && (
                                        <RunSearchStatus
                                            id={m.run_id}
                                            snapshot={displaySnapshot}
                                            pt={pt}
                                        />
                                    )}
                                </article>
                            ))}
                            {current &&
                                !displaySnapshot?.messages.some(
                                    (m) =>
                                        m.run_id === current.id &&
                                        m.role === 'assistant',
                                ) && (
                                    <article
                                        aria-label={t(
                                            'Assistant response',
                                            'Resposta do assistente',
                                        )}
                                    >
                                        {snapshot?.searchPresentations?.some(
                                            (p) => p.run_id === current.id,
                                        ) ? (
                                            snapshot.searchPresentations
                                                .filter(
                                                    (p) =>
                                                        p.run_id === current.id,
                                                )
                                                .map((p) => (
                                                    <SearchPresentation
                                                        key={p.run_id}
                                                        html={p.html}
                                                        citations={p.citations}
                                                        historyText={
                                                            p.history_text
                                                        }
                                                        expiresAt={p.expires_at}
                                                        pending={live}
                                                        pt={pt}
                                                    >
                                                        <StreamedMarkdown
                                                            key={current.id}
                                                            text={
                                                                current.output
                                                            }
                                                            active={live}
                                                        />
                                                    </SearchPresentation>
                                                ))
                                        ) : (
                                            <StreamedMarkdown
                                                key={current.id}
                                                text={current.output}
                                                active={live}
                                            />
                                        )}
                                        {snapshot && (
                                            <RunSearchStatus
                                                id={current.id}
                                                snapshot={snapshot}
                                                pt={pt}
                                            />
                                        )}
                                    </article>
                                )}
                            {live && (
                                <p
                                    role="status"
                                    className="flex items-center gap-2 text-sm text-muted-foreground"
                                >
                                    <Spinner />
                                    {current?.state === 'queued'
                                        ? t(
                                              'Waiting to start…',
                                              'Aguardando início…',
                                          )
                                        : current?.state === 'cancelling'
                                          ? t('Stopping…', 'Interrompendo…')
                                          : t('Responding…', 'Respondendo…')}
                                </p>
                            )}
                            {(stoppedLocally || isStopped(current)) && (
                                <p
                                    role="status"
                                    className="text-sm text-muted-foreground"
                                >
                                    {t('Stopped.', 'Interrompida.')}
                                    {current?.usage_pending &&
                                        t(
                                            ' Accepted processing may still be charged. Usage is awaiting reconciliation.',
                                            ' O processamento aceito ainda pode ser cobrado. O uso aguarda conciliação.',
                                        )}
                                </p>
                            )}
                            {current && isInterrupted(current) && (
                                <p
                                    role="status"
                                    className="text-sm text-muted-foreground"
                                >
                                    {current.output
                                        ? t(
                                              'The response was interrupted. You can continue in this conversation.',
                                              'A resposta foi interrompida. Você pode continuar nesta conversa.',
                                          )
                                        : t(
                                              'The response did not arrive. You can continue in this conversation.',
                                              'A resposta não chegou. Você pode continuar nesta conversa.',
                                          )}
                                </p>
                            )}
                            {current?.error_code &&
                                !isInterrupted(current) &&
                                !isStopped(current) && (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {humanRunError(
                                            current.error_code,
                                            current.state,
                                            pt,
                                            translateUi,
                                        )}
                                    </p>
                                )}
                            {!!snapshot?.citations.length && (
                                <details className="text-xs text-muted-foreground">
                                    <summary className="cursor-pointer py-2">
                                        {t(
                                            'Sources supplied and web citations',
                                            'Fontes fornecidas e citações da web',
                                        )}
                                    </summary>
                                    <p className="my-2 leading-5">
                                        {t(
                                            'Supplied text is context, not proof that the model reviewed every page. Knowledge entries are selected excerpts.',
                                            'O texto fornecido é contexto, não prova de revisão de todas as páginas pelo modelo. Os itens de conhecimento são trechos selecionados.',
                                        )}
                                    </p>
                                    <ul className="flex flex-wrap gap-2">
                                        {snapshot.citations
                                            .filter(
                                                (c, i, all) =>
                                                    all.findIndex(
                                                        (a) =>
                                                            (a.chunk_id ??
                                                                a.url) ===
                                                            (c.chunk_id ??
                                                                c.url),
                                                    ) === i,
                                            )
                                            .map((c, i) => (
                                                <li key={i}>
                                                    {c.kind === 'web' &&
                                                    c.url &&
                                                    /^https?:\/\//i.test(
                                                        c.url,
                                                    ) ? (
                                                        <a
                                                            className="inline-flex rounded-md border px-2 py-1 underline"
                                                            href={c.url}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                        >
                                                            {c.title}
                                                        </a>
                                                    ) : (
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            className="h-auto py-1 text-xs"
                                                            onClick={(e) =>
                                                                void openCitation(
                                                                    c,
                                                                    e.currentTarget,
                                                                )
                                                            }
                                                        >
                                                            {c.title}
                                                            {!c.native_document &&
                                                                ` · ${sourceReferenceLabel(c.coverage, c.page, t)}`}
                                                        </Button>
                                                    )}
                                                </li>
                                            ))}
                                    </ul>
                                </details>
                            )}
                            {!!snapshot?.coverage.some(
                                (c) => c.documents.length,
                            ) && (
                                <details className="text-xs text-muted-foreground">
                                    <summary className="cursor-pointer py-2">
                                        {t(
                                            'Document coverage supplied',
                                            'Cobertura documental fornecida',
                                        )}
                                    </summary>
                                    {snapshot.coverage.map((c, i) => (
                                        <div key={c.run_id} className="my-2">
                                            <span>
                                                {t('Message', 'Mensagem')}{' '}
                                                {i + 1}
                                            </span>
                                            {c.documents.map((d, j) => (
                                                <p className="mt-1" key={j}>
                                                    {d.name}:{' '}
                                                    {d.supplied_pages.length}{' '}
                                                    {[
                                                        'logical_text_segment',
                                                        'word_text_segment',
                                                        'spreadsheet_row_range',
                                                    ].includes(
                                                        d.extraction
                                                            ?.page_unit ?? '',
                                                    )
                                                        ? d.extraction
                                                              ?.page_unit ===
                                                          'spreadsheet_row_range'
                                                            ? t(
                                                                  'sheet/row ranges',
                                                                  'intervalos de abas/linhas',
                                                              )
                                                            : t(
                                                                  'text segments',
                                                                  'segmentos de texto',
                                                              )
                                                        : t('pages', 'páginas')}
                                                    ,{' '}
                                                    {d.supplied_characters.toLocaleString(
                                                        uiLocale,
                                                    )}{' '}
                                                    {t(
                                                        'characters supplied. Analysis quality must be checked in the answer.',
                                                        'caracteres fornecidos. A qualidade da análise deve ser conferida na resposta.',
                                                    )}
                                                </p>
                                            ))}
                                        </div>
                                    ))}
                                </details>
                            )}
                        </div>
                    </div>
                    <div className="mx-auto w-full max-w-[52rem] shrink-0 px-3 pb-3 sm:px-6 sm:pb-4">
                        {!providerReady && !formal && (
                            <p className="mb-3 rounded-xl border p-3 text-sm">
                                {t(
                                    'An administrator must connect a provider and authorize spending.',
                                    'Um administrador deve conectar um provedor e autorizar gastos.',
                                )}{' '}
                                {props.isOperator && (
                                    <Link
                                        className="underline"
                                        href={`${root}/integrations`}
                                    >
                                        {t(
                                            'API Integrations',
                                            'Integrações de API',
                                        )}
                                    </Link>
                                )}
                            </p>
                        )}
                        {(error || connection) && (
                            <p
                                role={error ? 'alert' : 'status'}
                                className="mb-2 rounded-lg border p-3 text-sm break-words text-destructive"
                            >
                                {error || connection}
                            </p>
                        )}
                        {uncertainKey && (
                            <Button
                                className="mb-2"
                                variant="outline"
                                disabled={busy}
                                onClick={() => void recover()}
                            >
                                {t(
                                    'Check accepted request (does not resend)',
                                    'Verificar solicitação aceita (sem reenviar)',
                                )}
                            </Button>
                        )}
                        {testVersion && (
                            <p
                                role="status"
                                className="mb-2 text-xs text-muted-foreground"
                            >
                                {t(
                                    'Testing selected draft on the next message',
                                    'Testando o rascunho selecionado na próxima mensagem',
                                )}{' '}
                                <button
                                    className="underline"
                                    onClick={() => setTestVersion('')}
                                >
                                    {t('Cancel test', 'Cancelar teste')}
                                </button>
                            </p>
                        )}
                        <p id="chat-file-limits" className="sr-only">
                            {sourceLimitsText(
                                props.sourceLimits,
                                pt,
                                translateUi,
                                uiLocale,
                            )}
                        </p>
                        {autoUrl && autoExecution && (
                            <AutoExecutionSummary execution={autoExecution} />
                        )}
                        {providerReady && (
                            <ConsumptionNotice status={props.consumption} />
                        )}
                        <form
                            className={`rounded-2xl border bg-card p-2 shadow-sm focus-within:ring-2 focus-within:ring-ring/40 ${dragging ? 'ring-2 ring-ring' : ''}`}
                            onSubmit={(e) => {
                                e.preventDefault();
                                void send();
                            }}
                            aria-busy={busy}
                        >
                            {native?.phase === 'ready' &&
                                native.plans.length > 0 && (
                                    <div className="grid gap-2 p-2 text-sm">
                                        <label className="flex items-center gap-2">
                                            <input
                                                type="checkbox"
                                                checked={nativeMode}
                                                onChange={(e) =>
                                                    setNativeMode(
                                                        e.target.checked,
                                                    )
                                                }
                                            />
                                            {t(
                                                'Institutional request',
                                                'Pedido institucional',
                                            )}
                                        </label>
                                        {formal && (
                                            <>
                                                <label className="grid gap-1">
                                                    {t(
                                                        'Authorized plan',
                                                        'Plano autorizado',
                                                    )}
                                                    <select
                                                        value={nativePlan}
                                                        onChange={(e) =>
                                                            setNativePlan(
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="rounded-md border bg-background p-2"
                                                    >
                                                        <option value="">
                                                            {t(
                                                                'Select an authorized plan',
                                                                'Selecione',
                                                            )}
                                                        </option>
                                                        {native.plans.map(
                                                            (plan) => (
                                                                <option
                                                                    key={
                                                                        plan.id
                                                                    }
                                                                    value={
                                                                        plan.id
                                                                    }
                                                                >
                                                                    {
                                                                        plan.producer
                                                                    }{' '}
                                                                    ·{' '}
                                                                    {
                                                                        plan.critic
                                                                    }{' '}
                                                                    ·{' '}
                                                                    {plan.core
                                                                        ? t(
                                                                              'With Core',
                                                                              'Com Core',
                                                                          )
                                                                        : t(
                                                                              'Without Core',
                                                                              'Sem Core',
                                                                          )}{' '}
                                                                    {t(
                                                                        '· limit',
                                                                        '· limite',
                                                                    )}{' '}
                                                                    {plan.limit}
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </label>
                                                <label className="flex items-center gap-2">
                                                    <input
                                                        type="checkbox"
                                                        checked={nativeReady}
                                                        onChange={(e) =>
                                                            setNativeReady(
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                    />
                                                    {t(
                                                        'READY FOR AI · I authorize a bounded RUN and two professional reviews',
                                                        'PRONTO PARA IA · autorizo um RUN delimitado e duas revisões profissionais',
                                                    )}
                                                </label>
                                            </>
                                        )}
                                    </div>
                                )}

                            {pastes.map((paste) => (
                                <div
                                    key={paste.file.name}
                                    className="m-1 rounded-xl border p-2 text-sm"
                                >
                                    <details>
                                        <summary className="cursor-pointer truncate">
                                            {t(
                                                'Pasted text · local copy',
                                                'Texto colado · cópia local',
                                            )}{' '}
                                            ·{' '}
                                            {paste.file.size.toLocaleString(
                                                uiLocale,
                                            )}{' '}
                                            bytes
                                        </summary>
                                        <pre
                                            dir="auto"
                                            className="mt-2 max-h-40 overflow-auto text-xs break-words whitespace-pre-wrap"
                                        >
                                            {paste.text}
                                        </pre>
                                    </details>
                                    <p className="text-xs text-muted-foreground">
                                        {t(
                                            'Keep this page open until the attachment is confirmed, or save a copy.',
                                            'Mantenha esta página aberta até confirmar o anexo ou salve uma cópia.',
                                        )}
                                    </p>
                                    <div className="mt-1 flex flex-wrap gap-3">
                                        <button
                                            type="button"
                                            className="underline"
                                            disabled={uploading}
                                            onClick={() =>
                                                void uploadPaste(paste)
                                            }
                                        >
                                            {paste.uncertain
                                                ? t(
                                                      'Check upload',
                                                      'Conferir envio',
                                                  )
                                                : t(
                                                      'Upload attachment',
                                                      'Enviar anexo',
                                                  )}
                                        </button>
                                        <button
                                            type="button"
                                            className="underline"
                                            onClick={() => {
                                                const url = URL.createObjectURL(
                                                    paste.file,
                                                );
                                                const link =
                                                    document.createElement('a');
                                                link.href = url;
                                                link.download = paste.file.name;
                                                link.click();
                                                setTimeout(
                                                    () =>
                                                        URL.revokeObjectURL(
                                                            url,
                                                        ),
                                                    1000,
                                                );
                                            }}
                                        >
                                            {t('Save copy', 'Salvar cópia')}
                                        </button>
                                        <button
                                            type="button"
                                            className="underline"
                                            disabled={uploading}
                                            onClick={() =>
                                                setPastes((items) =>
                                                    items.filter(
                                                        (item) =>
                                                            item.file !==
                                                            paste.file,
                                                    ),
                                                )
                                            }
                                        >
                                            {t('Remove', 'Remover')}
                                        </button>
                                    </div>
                                </div>
                            ))}
                            {(attachments.length > 0 || uploading) && (
                                <ul
                                    className="flex flex-wrap gap-2 px-1 pb-2"
                                    aria-label={t(
                                        'Conversation attachments',
                                        'Anexos da conversa',
                                    )}
                                >
                                    {attachments.map((a) => (
                                        <li
                                            key={a.id}
                                            className="flex max-w-full items-center gap-1 rounded-xl border bg-background p-1"
                                        >
                                            <button
                                                type="button"
                                                className="flex min-w-0 items-center gap-2 rounded-lg px-2 py-1 text-left"
                                                onClick={(e) => {
                                                    detailTrigger.current =
                                                        e.currentTarget;
                                                    setDetail(a);
                                                }}
                                            >
                                                {a.status === 'ready' &&
                                                /\.(jpg|jpeg|png|webp)$/i.test(
                                                    a.name,
                                                ) ? (
                                                    <img
                                                        src={`${path}/sources/${a.id}/thumbnail?conversation_id=${conversation}`}
                                                        alt={a.name}
                                                        className="size-10 rounded object-contain"
                                                    />
                                                ) : (
                                                    <FileText className="size-4 shrink-0" />
                                                )}
                                                <span className="min-w-0">
                                                    <span className="block max-w-52 truncate text-xs font-medium">
                                                        {a.name}
                                                    </span>
                                                    <span
                                                        className={`block text-[11px] ${['failed', 'partial'].includes(a.status) ? 'text-destructive' : 'text-muted-foreground'}`}
                                                    >
                                                        {a.status === 'ready'
                                                            ? t(
                                                                  a.sent
                                                                      ? 'Available for follow-up'
                                                                      : 'Prepared · not yet analyzed',
                                                                  a.sent
                                                                      ? 'Disponível para perguntas seguintes'
                                                                      : 'Preparado · ainda não analisado',
                                                              )
                                                            : a.status ===
                                                                'failed'
                                                              ? t(
                                                                    'Failed · remove or replace',
                                                                    'Falhou · remova ou substitua',
                                                                )
                                                              : a.status ===
                                                                  'partial'
                                                                ? t(
                                                                      'Incomplete text · see details',
                                                                      'Texto incompleto · ver detalhes',
                                                                  )
                                                                : t(
                                                                      'Preparing…',
                                                                      'Preparando…',
                                                                  )}
                                                    </span>
                                                </span>
                                            </button>
                                            {!a.sent && (
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    className="size-7 shrink-0"
                                                    aria-label={t(
                                                        `Remove ${a.name}`,
                                                        `Remover ${a.name}`,
                                                    )}
                                                    disabled={busy || !!live}
                                                    onClick={() =>
                                                        void remove(a)
                                                    }
                                                >
                                                    <X className="size-3" />
                                                </Button>
                                            )}
                                        </li>
                                    ))}
                                    {uploading && (
                                        <li
                                            role="status"
                                            className="flex items-center gap-2 px-2 text-xs"
                                        >
                                            <Spinner />
                                            {t(
                                                'Preparing attachment…',
                                                'Preparando anexo…',
                                            )}
                                        </li>
                                    )}
                                </ul>
                            )}
                            {attachments.some((a) =>
                                /\.(jpg|jpeg|png|webp|pdf)$/i.test(a.name),
                            ) && (
                                <p className="px-3 text-xs text-muted-foreground">
                                    {t(
                                        'OCR supplies extracted text only; the model does not inspect these images. Recognition may miss words or diagrams. Review extraction details.',
                                        'OCR fornece apenas texto extraído; o modelo não inspeciona estas imagens. Palavras e diagramas podem não ser reconhecidos. Confira os detalhes da extração.',
                                    )}
                                </p>
                            )}
                            {skillVersion && (
                                <ComposerSkillChip
                                    version={skillChoice}
                                    disabled={busy || !!live}
                                    t={t}
                                    clear={() => {
                                        selectSkill('');
                                        composer.current?.focus();
                                    }}
                                />
                            )}
                            <label htmlFor="chat-input" className="sr-only">
                                {t('Message', 'Mensagem')}
                            </label>
                            <textarea
                                ref={composer}
                                id="chat-input"
                                dir="auto"
                                className="block max-h-44 min-h-12 w-full resize-none border-0 bg-transparent px-3 py-2.5 text-[0.95rem] leading-6 outline-none focus-visible:ring-0"
                                rows={1}
                                maxLength={COMPOSER_LIMIT}
                                value={input}
                                onPaste={(e) => {
                                    const text =
                                        e.clipboardData.getData('text/plain');
                                    if (
                                        text &&
                                        needsPasteAttachment(
                                            text,
                                            e.currentTarget.value,
                                            e.currentTarget.selectionStart,
                                            e.currentTarget.selectionEnd,
                                        )
                                    ) {
                                        e.preventDefault();
                                        const paste = {
                                            file: pastedTextFile(
                                                text,
                                                crypto.randomUUID(),
                                            ),
                                            text,
                                            uncertain: false,
                                        };
                                        setPastes((items) => [...items, paste]);
                                        void uploadPaste(paste);
                                        return;
                                    }
                                    const files = Array.from(
                                        e.clipboardData.files,
                                    );
                                    if (files.length) {
                                        e.preventDefault();
                                        if (files.length === 1)
                                            void attach(files[0]);
                                        else
                                            setError(
                                                t(
                                                    'Paste one image at a time.',
                                                    'Cole uma imagem de cada vez.',
                                                ),
                                            );
                                    }
                                }}
                                onChange={(e) => updateDraft(e.target.value)}
                                placeholder={
                                    formal
                                        ? 'Escreva a instrução delimitada…'
                                        : t(
                                              'Write a message…',
                                              'Escreva uma mensagem…',
                                          )
                                }
                                onKeyDown={(e) => {
                                    if (
                                        shouldSendOnEnter(
                                            {
                                                key: e.key,
                                                shiftKey: e.shiftKey,
                                                isComposing:
                                                    e.nativeEvent.isComposing,
                                                keyCode: e.keyCode,
                                            },
                                            window.matchMedia(
                                                '(min-width: 768px)',
                                            ).matches,
                                            !!document.querySelector(
                                                '[role="menu"][data-state="open"], [role="listbox"], [role="dialog"]',
                                            ),
                                        )
                                    ) {
                                        e.preventDefault();
                                        void send();
                                    }
                                }}
                            />
                            <div className="flex items-center gap-1 px-1">
                                <input
                                    ref={fileInput}
                                    type="file"
                                    className="sr-only"
                                    tabIndex={-1}
                                    accept=".pdf,.doc,.docx,.csv,.xls,.xlsx,.txt,.md,.jpg,.jpeg,.png,.webp"
                                    title={t(
                                        'Choose a document, CSV, XLS or XLSX attachment',
                                        'Escolha um documento ou anexo CSV, XLS ou XLSX',
                                    )}
                                    aria-label={t(
                                        'Choose attachment',
                                        'Escolher anexo',
                                    )}
                                    onChange={(e) => {
                                        const f = e.target.files?.[0];
                                        if (f) void attach(f);
                                    }}
                                />
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('composer.tools')}
                                            title={t('composer.tools')}
                                        >
                                            <Plus aria-hidden="true" />
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="start"
                                        side="top"
                                        className="max-h-[var(--radix-dropdown-menu-content-available-height)] w-72 max-w-[calc(100vw-2rem)] overflow-y-auto"
                                    >
                                        <DropdownMenuLabel>
                                            {t('composer.next_message')}
                                        </DropdownMenuLabel>
                                        <DropdownMenuItem
                                            disabled={
                                                uploading ||
                                                busy ||
                                                !!live ||
                                                trashed
                                            }
                                            aria-describedby="chat-file-limits"
                                            onSelect={() =>
                                                fileInput.current?.click()
                                            }
                                        >
                                            <Paperclip aria-hidden="true" />
                                            {t('composer.attach')}
                                        </DropdownMenuItem>
                                        <DropdownMenuCheckboxItem
                                            checked={web}
                                            onCheckedChange={setWeb}
                                            aria-describedby="chat-search-availability"
                                            disabled={
                                                !!live ||
                                                busy ||
                                                !models.find(
                                                    (m) =>
                                                        m.selection === model,
                                                )?.search?.available
                                            }
                                        >
                                            <Globe aria-hidden="true" />
                                            {t('Search', 'Pesquisar')}
                                        </DropdownMenuCheckboxItem>
                                        <span
                                            id="chat-search-availability"
                                            className="block px-2 py-1.5 text-xs text-muted-foreground"
                                        >
                                            {!providerReady
                                                ? t(
                                                      'An administrator must enable an integration and spending.',
                                                      'Um administrador precisa habilitar integração e gastos.',
                                                  )
                                                : !props.settings.web_search
                                                  ? t(
                                                        'Disabled for this project.',
                                                        'Desativada neste projeto.',
                                                    )
                                                  : !models.find(
                                                          (m) =>
                                                              m.selection ===
                                                              model,
                                                      )?.search?.available
                                                    ? t(
                                                          'Unavailable for this model.',
                                                          'Indisponível para este modelo.',
                                                      )
                                                    : web
                                                      ? t(
                                                            'Enabled for the next message.',
                                                            'Habilitada para a próxima mensagem.',
                                                        )
                                                      : ''}
                                        </span>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>
                                            {t('composer.project_tools')}
                                        </DropdownMenuLabel>
                                        <DropdownMenuItem asChild>
                                            <Link href={`${path}/connectors`}>
                                                <Cable aria-hidden="true" />
                                                {t('composer.connectors')}
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <Link href={`${path}/documents`}>
                                                <FileText aria-hidden="true" />
                                                {t('composer.canvas')}
                                            </Link>
                                        </DropdownMenuItem>
                                        <DropdownMenuItem asChild>
                                            <Link href={`${path}/knowledge`}>
                                                <BookOpen aria-hidden="true" />
                                                {t(
                                                    'Project knowledge',
                                                    'Conhecimento do projeto',
                                                )}
                                            </Link>
                                        </DropdownMenuItem>
                                        <p className="px-2 py-1.5 text-xs text-muted-foreground">
                                            {t('composer.scope_notice')}
                                        </p>
                                        {props.settings.knowledge && (
                                            <ComposerSources
                                                key={path}
                                                path={path}
                                                selected={sourceVersions}
                                                disabled={
                                                    busy || !!live || trashed
                                                }
                                                t={t}
                                                select={selectSources}
                                            />
                                        )}
                                        {props.chatSkills && (
                                            <ComposerSkills
                                                choices={props.chatSkills}
                                                selected={skillVersion}
                                                library={`${root}/skills`}
                                                disabled={
                                                    busy || !!live || trashed
                                                }
                                                t={t}
                                                select={selectSkill}
                                            />
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                                {sourceVersions !== null && (
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        disabled={busy || !!live || trashed}
                                        onClick={() => selectSources(null)}
                                        aria-label={t(
                                            'Restore automatic sources',
                                            'Restaurar fontes automáticas',
                                        )}
                                    >
                                        {sourceVersions.length
                                            ? `${t('Sources', 'Fontes')} · ${sourceVersions.length}`
                                            : t(
                                                  'Project knowledge off',
                                                  'Conhecimento do projeto desativado',
                                              )}
                                        <X
                                            aria-hidden="true"
                                            className="size-3"
                                        />
                                    </Button>
                                )}
                                {props.chatCrm && (
                                    <ComposerCrm
                                        key={project.id}
                                        path={path}
                                        openUrl={props.chatCrm.openUrl}
                                        locale={props.chatCrm.locale}
                                        record={crmRecord}
                                        selected={crmDocuments}
                                        disabled={busy || !!live || trashed}
                                        t={t}
                                        select={selectCrm}
                                        add={(document) => {
                                            setCrmSelection((current) =>
                                                current.project ===
                                                    project.id &&
                                                current.record?.id ===
                                                    crmRecord?.id &&
                                                current.documents.length < 4 &&
                                                !current.documents.some(
                                                    (doc) =>
                                                        doc.id === document.id,
                                                )
                                                    ? {
                                                          ...current,
                                                          documents: [
                                                              ...current.documents,
                                                              document,
                                                          ],
                                                      }
                                                    : current,
                                            );
                                        }}
                                    />
                                )}
                                {crmRecord && (
                                    <CrmComposerChip
                                        label={`CRM · ${crmRecord.label}`}
                                        removeLabel={t(
                                            'Remove CRM record',
                                            'Remover registro do CRM',
                                        )}
                                        href={crmRecord.return_url}
                                        disabled={busy || !!live || trashed}
                                        remove={() => selectCrm(null)}
                                    />
                                )}
                                {crmDocuments.map((document) => (
                                    <CrmComposerChip
                                        key={document.id}
                                        label={`${t('Source', 'Fonte')} · ${document.title}`}
                                        removeLabel={`${t('Remove source', 'Remover fonte')}: ${document.title}`}
                                        disabled={busy || !!live || trashed}
                                        remove={() =>
                                            setCrmSelection((current) => ({
                                                ...current,
                                                documents:
                                                    current.documents.filter(
                                                        (doc) =>
                                                            doc.id !==
                                                            document.id,
                                                    ),
                                            }))
                                        }
                                    />
                                ))}
                                {props.chatCrm?.unavailable && !crmRecord && (
                                    <span
                                        role="status"
                                        className="text-xs text-muted-foreground"
                                    >
                                        {t(
                                            'This CRM record is unavailable in this project.',
                                            'Este registro do CRM está indisponível neste projeto.',
                                        )}
                                    </span>
                                )}
                                {web && (
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        disabled={!!live || busy}
                                        aria-label={t(
                                            'composer.disable_search',
                                        )}
                                        onClick={() => setWeb(false)}
                                    >
                                        <Globe
                                            aria-hidden="true"
                                            className="size-4"
                                        />
                                        {t('Search', 'Pesquisar')}
                                        <X
                                            aria-hidden="true"
                                            className="size-3"
                                        />
                                    </Button>
                                )}
                                <div className="ms-auto flex items-center gap-1">
                                    <VoiceDictation
                                        key={`${project.id}:${conversation || 'draft'}`}
                                        initial={props.voice}
                                        path={path}
                                        conversation={conversation}
                                        pt={pt}
                                        blocked={busy || !!live || trashed}
                                        canConfigure={props.isOperator}
                                        onBusy={setVoiceBusy}
                                        onTranscript={(text) => {
                                            const combined = appendDictation(
                                                composer.current?.value ??
                                                    input,
                                                text,
                                            );
                                            if (combined === null) return false;
                                            updateDraft(combined);
                                            composer.current?.focus();
                                            return true;
                                        }}
                                    />

                                    {(submitting || live) && !stoppedLocally ? (
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="icon"
                                            aria-label={t(
                                                'Stop generating',
                                                'Interromper geração',
                                            )}
                                            title={t(
                                                'Stop generating',
                                                'Interromper geração',
                                            )}
                                            disabled={stopBusy}
                                            onClick={() =>
                                                void stopGenerating()
                                            }
                                        >
                                            <Square className="size-4" />
                                        </Button>
                                    ) : (
                                        <Button
                                            type="submit"
                                            size="icon"
                                            aria-label={
                                                formal
                                                    ? 'Enviar pedido institucional'
                                                    : t(
                                                          'Send message',
                                                          'Enviar mensagem',
                                                      )
                                            }
                                            disabled={
                                                formal
                                                    ? !formalEnabled
                                                    : disabled
                                            }
                                        >
                                            {busy ? <Spinner /> : <ArrowUp />}
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </form>
                        <CoreApplicationNotice
                            value={props.coreApplication}
                            pt={pt}
                            placement="footer"
                        />
                        <p className="mt-2 text-center text-[11px] leading-4 text-muted-foreground">
                            {t(
                                'AI can make mistakes. Attachments stay in this chat.',
                                'A IA pode cometer erros. Os anexos ficam nesta conversa.',
                            )}
                        </p>
                    </div>
                    <Dialog
                        open={!!detail || !!citation}
                        onOpenChange={(open) => {
                            if (!open) {
                                setDetail(null);
                                setCitation('');
                            }
                        }}
                    >
                        <DialogContent
                            className="max-h-[85dvh] overflow-y-auto"
                            onCloseAutoFocus={(e) => {
                                e.preventDefault();
                                detailTrigger.current?.focus();
                            }}
                        >
                            <DialogHeader>
                                <DialogTitle>
                                    {detail?.name ??
                                        t('Source excerpt', 'Trecho da fonte')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t(
                                        detail
                                            ? 'Visible only in the authorized conversation unless explicitly shared as project knowledge.'
                                            : 'Exact authorized source excerpt. Knowledge follows project permissions; attachments follow conversation permissions.',
                                        detail
                                            ? 'Visível somente na conversa autorizada, salvo compartilhamento explícito como conhecimento do projeto.'
                                            : 'Trecho exato da fonte autorizada. Conhecimento segue as permissões do projeto; anexos seguem as permissões da conversa.',
                                    )}
                                </DialogDescription>
                            </DialogHeader>
                            {detail ? (
                                <div className="space-y-4 text-sm">
                                    {/^pasted-text-[a-f0-9-]+\.md$/.test(
                                        detail.name,
                                    ) && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'The original paste is stored in full. Extraction and model context limits are separate.',
                                                'O texto original foi armazenado integralmente. Os limites de extração e de contexto do modelo são separados.',
                                            )}
                                        </p>
                                    )}
                                    <SourceCoverageDetails
                                        coverage={detail.coverage}
                                        pt={pt}
                                    />
                                    <p>
                                        {t(
                                            'Preparation is text extraction. It does not mean the model has reviewed the document. Full extracted text is supplied on send if it fits; otherwise the request is blocked with an explanation. Supported images and scanned pages use local OCR. Visual interpretation of images/layout is not enabled.',
                                            'A preparação extrai texto. Isto não significa que o modelo revisou o documento. Todo o texto extraído é fornecido ao enviar se couber; caso contrário, a solicitação é bloqueada com explicação. Imagens compatíveis e páginas escaneadas usam OCR local. A interpretação visual de imagens/layout não está habilitada.',
                                        )}
                                    </p>
                                    {(detail.status === 'failed' ||
                                        detail.status === 'partial') &&
                                    detail.coverage.reason !==
                                        'parser_unavailable' &&
                                    !pdfPreparationProblem(detail.coverage) &&
                                    !detail.coverage.reason?.startsWith(
                                        'word_',
                                    ) ? (
                                        <p className="text-destructive">
                                            {t(
                                                'Preparation is incomplete or failed. Available text does not establish complete image coverage. Check the page results; use a clearer or smaller file if OCR reached its processing limit. Encrypted or active PDFs are not supported.',
                                                'A preparação está incompleta ou falhou. Texto disponível não comprova cobertura completa das imagens. Confira os resultados por página; use um arquivo mais nítido ou menor se o OCR atingiu seu limite de processamento. PDFs criptografados ou ativos não são suportados.',
                                            )}
                                        </p>
                                    ) : null}
                                    <a
                                        className="underline"
                                        href={`${path}/sources/${detail.id}/download?conversation_id=${conversation}`}
                                    >
                                        {t(
                                            'Download original',
                                            'Baixar original',
                                        )}
                                    </a>
                                    {canManage && detail.status === 'ready' && (
                                        <form
                                            className="space-y-3 border-t pt-4"
                                            onSubmit={(e) => {
                                                e.preventDefault();
                                                setBusy(true);
                                                void api(
                                                    `${path}/conversations/${conversation}/attachments/${detail.id}/promote`,
                                                    {
                                                        confirm_project_visibility: true,
                                                    },
                                                )
                                                    .then(() => {
                                                        setDetail(null);
                                                        setError('');
                                                    })
                                                    .catch(failure)
                                                    .finally(() =>
                                                        setBusy(false),
                                                    );
                                            }}
                                        >
                                            <label className="flex gap-2">
                                                <input
                                                    type="checkbox"
                                                    required
                                                />
                                                {t(
                                                    'Share a separate knowledge copy with all authorized members of this project/workspace.',
                                                    'Compartilhar uma cópia de conhecimento com todos os membros autorizados deste projeto/workspace.',
                                                )}
                                            </label>
                                            <Button
                                                variant="outline"
                                                disabled={busy}
                                            >
                                                {t(
                                                    'Add to project knowledge',
                                                    'Adicionar ao conhecimento do projeto',
                                                )}
                                            </Button>
                                        </form>
                                    )}
                                    <details>
                                        <summary>
                                            {t(
                                                'File limits',
                                                'Limites de arquivos',
                                            )}
                                        </summary>
                                        <p className="mt-2 text-xs text-muted-foreground">
                                            {sourceLimitsText(
                                                props.sourceLimits,
                                                pt,
                                                translateUi,
                                                uiLocale,
                                            )}
                                        </p>
                                    </details>
                                </div>
                            ) : (
                                <p className="text-sm leading-6 whitespace-pre-wrap">
                                    {citation}
                                </p>
                            )}
                        </DialogContent>
                    </Dialog>
                </div>
                {canvas && (
                    <CanvasDock
                        key={
                            nativeUrl ? canvas.id + canvasGeneration : canvas.id
                        }
                        workspace={workspace}
                        project={project}
                        document={canvas}
                        onChanged={(doc) => {
                            setCanvas(doc);
                            if (nativeUrl) {
                                setOpenedNativeRevision(doc.revision.id);
                                refreshNative();
                            }
                        }}
                        onEditingChange={nativeUrl ? setCanvasDirty : undefined}
                        onStop={() => void stopGenerating()}
                        stopping={stopBusy}
                        generating={live || submitting}
                        stream={
                            canvasRun
                                ? {
                                      text: canvasRun.output,
                                      active: isGenerating(canvasRun),
                                      completed:
                                          canvasRun.state === 'completed' &&
                                          !isStopped(canvasRun),
                                  }
                                : undefined
                        }
                        pt={pt}
                        canPublish={canManage && !nativeUrl}
                        conversations={props.conversations.filter(
                            (c) => c.project_id === project.id,
                        )}
                        defaultConversation={conversation}
                        onClose={() => {
                            if (nativeUrl) setDismissedNative(nativeGenerated);
                            setCanvasDismissed(current?.id ?? '');
                            if (current)
                                sessionStorage.setItem(
                                    `${canvasKey}:dismissed:${current.id}`,
                                    '1',
                                );
                            sessionStorage.removeItem(canvasKey);
                            setCanvas(null);
                            requestAnimationFrame(() =>
                                canvasTrigger.current?.focus(),
                            );
                        }}
                    />
                )}
            </div>
        </PlatformLayout>
    );
}
