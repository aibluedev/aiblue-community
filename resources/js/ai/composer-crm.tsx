import { api } from '@/ai/api';
import type { CrmDocumentChoice, CrmRecordChoice } from '@/ai/types';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type Translate = (en: string, pt?: string) => string;

export function ComposerCrm({
    path,
    openUrl,
    locale,
    record,
    selected,
    disabled,
    t,
    select,
    add,
}: {
    path: string;
    openUrl: string;
    locale: string | null;
    record: CrmRecordChoice | null;
    selected: CrmDocumentChoice[];
    disabled: boolean;
    t: Translate;
    select: (record: CrmRecordChoice) => void;
    add: (doc: CrmDocumentChoice) => void;
}) {
    const [panel, setPanel] = useState<'records' | 'documents' | null>(null);
    const [query, setQuery] = useState('');
    const [records, setRecords] = useState<CrmRecordChoice[] | null>(null);
    const [documents, setDocuments] = useState<CrmDocumentChoice[] | null>(
        null,
    );
    const [pending, setPending] = useState(false);
    const [failed, setFailed] = useState(false);
    const active = useRef<AbortController | null>(null);
    useEffect(() => () => active.current?.abort(), []);

    const close = () => {
        active.current?.abort();
        setPanel(null);
    };
    const load = async (
        kind: 'records' | 'documents',
        params: URLSearchParams,
    ) => {
        active.current?.abort();
        const request = new AbortController();
        active.current = request;
        if (locale) params.set('locale', locale);
        setPending(true);
        setFailed(false);
        try {
            const data = await api<{
                records?: CrmRecordChoice[];
                documents?: CrmDocumentChoice[];
            }>(
                `${path}/composer-crm?${params}`,
                undefined,
                undefined,
                request.signal,
            );
            if (request.signal.aborted) return;
            if (kind === 'records') setRecords(data.records ?? []);
            else setDocuments(data.documents ?? []);
        } catch {
            if (!request.signal.aborted) setFailed(true);
        } finally {
            if (!request.signal.aborted) setPending(false);
        }
    };

    return (
        <>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        disabled={disabled}
                    >
                        CRM
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                    <DropdownMenuItem
                        onSelect={() => {
                            setQuery('');
                            setRecords(null);
                            setPending(false);
                            setFailed(false);
                            setPanel('records');
                        }}
                    >
                        {t(
                            'Use a record in this conversation',
                            'Usar um registro nesta conversa',
                        )}
                    </DropdownMenuItem>
                    {record && (
                        <DropdownMenuItem
                            onSelect={() => {
                                setDocuments(null);
                                setPanel('documents');
                                void load(
                                    'documents',
                                    new URLSearchParams({ record: record.id }),
                                );
                            }}
                        >
                            {t(
                                'Choose linked documents',
                                'Selecionar documentos vinculados',
                            )}
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuItem asChild>
                        <a href={openUrl}>{t('Open CRM', 'Abrir CRM')}</a>
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <Dialog
                open={panel !== null}
                onOpenChange={(open) => {
                    if (!open) close();
                }}
            >
                <DialogContent className="max-h-[85dvh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>
                            {panel === 'documents'
                                ? t('Linked documents', 'Documentos vinculados')
                                : t(
                                      'Choose a CRM record',
                                      'Selecionar um registro do CRM',
                                  )}
                        </DialogTitle>
                        <DialogDescription>
                            {panel === 'documents'
                                ? t(
                                      'Only the documents you choose will be used. Up to four text documents can be selected.',
                                      'Somente os documentos selecionados serão usados. Você pode escolher até quatro documentos de texto.',
                                  )
                                : t(
                                      'Search records linked to this project. Selecting a record does not send anything or include its history.',
                                      'Busque registros vinculados a este projeto. Selecionar um registro não envia nada nem inclui seu histórico.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    {panel === 'records' && (
                        <form
                            className="flex gap-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                // React submit events bubble through the dialog portal.
                                event.stopPropagation();
                                setRecords(null);
                                void load(
                                    'records',
                                    new URLSearchParams({ q: query.trim() }),
                                );
                            }}
                        >
                            <Input
                                aria-label={t(
                                    'Search CRM records',
                                    'Buscar registros do CRM',
                                )}
                                value={query}
                                onChange={(event) => {
                                    active.current?.abort();
                                    setPending(false);
                                    setFailed(false);
                                    setRecords(null);
                                    setQuery(event.target.value);
                                }}
                                minLength={2}
                                maxLength={100}
                                required
                            />
                            <Button
                                type="submit"
                                disabled={pending || query.trim().length < 2}
                            >
                                {t('Search', 'Buscar')}
                            </Button>
                        </form>
                    )}
                    <div aria-live="polite" className="space-y-1 text-sm">
                        {pending && <p>{t('Loading…', 'Carregando…')}</p>}
                        {failed && (
                            <p role="alert">
                                {t(
                                    'CRM access or this selection is unavailable. Check your access and try again.',
                                    'O acesso ao CRM ou a esta seleção está indisponível. Confira suas permissões e tente novamente.',
                                )}
                            </p>
                        )}
                        {panel === 'records' && records?.length === 0 && (
                            <p>
                                {t(
                                    'No matching records.',
                                    'Nenhum registro encontrado.',
                                )}
                            </p>
                        )}
                        {panel === 'documents' && documents?.length === 0 && (
                            <p>
                                {t(
                                    'No linked text documents available.',
                                    'Nenhum documento de texto vinculado está disponível.',
                                )}
                            </p>
                        )}
                        {panel === 'records' &&
                            records?.map((item) => (
                                <Button
                                    key={item.id}
                                    type="button"
                                    variant="outline"
                                    className="h-auto w-full justify-start text-start whitespace-normal"
                                    onClick={() => {
                                        select(item);
                                        close();
                                    }}
                                >
                                    {item.label}
                                </Button>
                            ))}
                        {panel === 'documents' &&
                            documents?.map((item) => (
                                <Button
                                    key={item.id}
                                    type="button"
                                    variant="outline"
                                    className="h-auto w-full justify-start text-start whitespace-normal"
                                    disabled={
                                        selected.length >= 4 ||
                                        selected.some(
                                            (doc) => doc.id === item.id,
                                        )
                                    }
                                    onClick={() => add(item)}
                                >
                                    {item.title}
                                </Button>
                            ))}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

export function CrmComposerChip({
    label,
    removeLabel,
    href,
    disabled,
    remove,
}: {
    label: string;
    removeLabel: string;
    href?: string;
    disabled: boolean;
    remove: () => void;
}) {
    return (
        <span className="inline-flex max-w-full min-w-0 items-center gap-1 rounded-md bg-secondary px-2 text-xs text-secondary-foreground">
            {href ? (
                <a
                    href={href}
                    title={label}
                    className="truncate underline underline-offset-2"
                >
                    {label}
                </a>
            ) : (
                <span title={label} className="truncate">
                    {label}
                </span>
            )}
            <Button
                type="button"
                size="icon"
                variant="ghost"
                className="size-7 shrink-0"
                aria-label={removeLabel}
                disabled={disabled}
                onClick={remove}
            >
                <X aria-hidden="true" className="size-3" />
            </Button>
        </span>
    );
}
