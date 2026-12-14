import ChatTypographyControl from '@/components/chat-typography-control';
import { useT } from '@/platform/i18n';
import { MemoryScopes } from '@/ai/memory';
import InheritedContext from '@/ai/inherited-context';
import type { ContextOverview } from '@/ai/types';
import { ProjectFactsViewer } from '@/ai/project-context';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { SlidersHorizontal } from 'lucide-react';

export default function ChatPreferences({
    path,
    pt,
    projectContextEnabled,
    autoCanvas,
    onAutoCanvasChange,
    contextOverview,
}: {
    path: string;
    pt: boolean;
    projectContextEnabled: boolean;
    autoCanvas: boolean;
    onAutoCanvasChange: (enabled: boolean) => void;
    contextOverview?: ContextOverview | null;
}) {
    const translateUi = useT();
    const t = translateUi;
    const label = t('Conversation preferences', 'Preferências da conversa');

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={label}
                    title={label}
                >
                    <SlidersHorizontal aria-hidden="true" />
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[85dvh] overflow-y-auto text-sm">
                <DialogHeader>
                    <DialogTitle>{label}</DialogTitle>
                    <DialogDescription>
                        {t(
                            'Choose context and editor preferences without changing your messages.',
                            'Escolha as preferências de contexto e editor sem alterar suas mensagens.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                <section
                    className="space-y-3"
                    aria-label={t('Appearance', 'Aparência')}
                >
                    <h3 className="font-medium">
                        {t('Appearance', 'Aparência')}
                    </h3>
                    <ChatTypographyControl />
                </section>
                <section
                    className="space-y-3 border-t pt-4"
                    aria-label={t('Context and memory', 'Contexto e memória')}
                >
                    <h3 className="font-medium">
                        {t('Context and memory', 'Contexto e memória')}
                    </h3>
                    <p className="text-muted-foreground">
                        {projectContextEnabled
                            ? t(
                                  'Project facts configured for new runs. Exact inclusion is frozen in each run diagnostic.',
                                  'Fatos do projeto configurados para novas execuções. A inclusão exata fica registrada no diagnóstico de cada execução.',
                              )
                            : t(
                                  'No active project factual context. Project instructions and explicitly inherited workspace context retain their separate scope.',
                                  'Sem contexto factual ativo do projeto. Instruções e contexto do workspace explicitamente herdado mantêm seus escopos separados.',
                              )}
                    </p>
                    {contextOverview && (
                        <details className="rounded-md border p-3">
                            <summary className="cursor-pointer">
                                {t(
                                    'Context recorded for this response',
                                    'Contexto registrado para esta resposta',
                                )}
                            </summary>
                            <p className="mt-2 text-muted-foreground">
                                {t(
                                    'Frozen supplied context, not proof of complete review or verified facts. Current settings may differ.',
                                    'Contexto fornecido congelado; não comprova revisão completa nem fatos verificados. As configurações atuais podem ser diferentes.',
                                )}
                            </p>
                            <dl className="mt-3 grid grid-cols-2 gap-2">
                                <dt>
                                    {t('Profile version', 'Versão do perfil')}
                                </dt>
                                <dd>
                                    {contextOverview.profile_version ?? '—'}
                                </dd>
                                <dt>
                                    {t(
                                        'Workspace sections',
                                        'Seções do workspace',
                                    )}
                                </dt>
                                <dd>{contextOverview.workspace_sections}</dd>
                                <dt>
                                    {t('Project sections', 'Seções do projeto')}
                                </dt>
                                <dd>{contextOverview.project_sections}</dd>
                                <dt>
                                    {t(
                                        'Personal memories',
                                        'Memórias pessoais',
                                    )}
                                </dt>
                                <dd>
                                    {contextOverview.memory_by_scope.personal}
                                </dd>
                                <dt>
                                    {t(
                                        'Project memories',
                                        'Memórias do projeto',
                                    )}
                                </dt>
                                <dd>
                                    {contextOverview.memory_by_scope.project}
                                </dd>
                                <dt>
                                    {t(
                                        'Workspace memories',
                                        'Memórias do workspace',
                                    )}
                                </dt>
                                <dd>
                                    {contextOverview.memory_by_scope.workspace}
                                </dd>
                                <dt>
                                    {t(
                                        'Document sources / excerpts',
                                        'Fontes documentais / trechos',
                                    )}
                                </dt>
                                <dd>
                                    {contextOverview.document_sources} /{' '}
                                    {contextOverview.document_excerpts}
                                </dd>
                                <dt>Skills</dt>
                                <dd>{contextOverview.skills}</dd>
                                <dt>
                                    {t(
                                        'History messages',
                                        'Mensagens do histórico',
                                    )}
                                </dt>
                                <dd>{contextOverview.history_messages}</dd>
                            </dl>
                        </details>
                    )}
                    <InheritedContext key={path} path={path} pt={pt} />
                    <ProjectFactsViewer path={path} />
                    <MemoryScopes path={path} />
                </section>
                <section
                    className="space-y-3 border-t pt-4"
                    aria-label={translateUi('Canvas')}
                >
                    <h3 className="font-medium">Canvas</h3>
                    <label className="flex cursor-pointer items-start gap-3">
                        <input
                            type="checkbox"
                            className="mt-1 size-4 shrink-0 accent-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
                            checked={autoCanvas}
                            onChange={(e) =>
                                onAutoCanvasChange(e.target.checked)
                            }
                        />
                        <span>
                            {t(
                                'Open Canvas for requested documents',
                                'Abrir Canvas para documentos solicitados',
                            )}
                        </span>
                    </label>
                </section>
            </DialogContent>
        </Dialog>
    );
}
