import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { Button } from '@/components/ui/button';
import { useLocale, useT } from '@/platform/i18n';

type ExtensionState = {
    version: string;
    manifest_sha256: string;
    payload_sha256: string;
    active: boolean;
    revision: string;
    configuration_sha256: string;
    rights_sha256: string;
};
type PlanInventory = {
    schema: 'aiblue.community.inventory.v1';
    installation_id: string;
    source_sha: string;
    package_sha256: string;
    platform: 'linux/amd64';
    platform_contract: string;
    core_packages: Record<string, string>;
    extensions: Record<string, ExtensionState>;
};
type IndependentStatus = {
    schema: 'aiblue.updates.public.v1';
    state: 'available' | 'unavailable';
    reason: string | null;
    observation: null | {
        sha256: string;
        observed_at: number;
        installation_id: string;
        platform: Pick<
            PlanInventory,
            'source_sha' | 'package_sha256' | 'platform' | 'platform_contract'
        > & { version: null };
        core_packages: Record<string, string>;
        extensions: (ExtensionState & {
            sku: string;
            registration: {
                state: 'unavailable';
                reason: 'runtime_registration_attestation_unavailable';
            };
            entitlement: {
                state: 'unavailable';
                reason: 'entitlement_authority_unavailable';
            };
        })[];
    };
    releases: {
        id: string;
        kind: 'platform' | 'extension';
        sku: string | null;
        version: string | null;
        source_sha: string | null;
        manifest_sha256: string;
        published_at: number | null;
        notes: null;
    }[];
    preview: null | {
        sha256: string;
        plan_sha256: string;
        observation_sha256: string;
        selection: string[];
        operation:
            | 'community-update'
            | 'extension-install'
            | 'extension-update'
            | 'extension-bulk-update';
        before: PlanInventory;
        after: PlanInventory;
        state: 'preview' | 'frozen';
        execution: 'not_started';
    };
    history: {
        operation_id: string | null;
        plan_sha256: string | null;
        state:
            | 'in_progress'
            | 'completed'
            | 'interrupted'
            | 'recovered'
            | 'reconciliation_required';
        phase: string | null;
        kind: 'forward' | 'recovery';
        occurred_at: number | null;
    }[];
    capabilities: {
        preview: boolean;
        freeze: boolean;
        apply: false;
        bulk_apply: false;
    };
};

type UpdateStatus = {
    independent?: IndependentStatus;
    backup?: { capturedAt: number; verifiedAt: number } | null;
    recovery?: {
        release: string;
        operation: string;
        plan: string;
        state:
            | 'available'
            | 'authorized'
            | 'recovering'
            | 'recovered'
            | 'reconciliation_required';
        expires_at: number | null;
        execution:
            | 'not_started'
            | 'quiesce'
            | 'restore'
            | 'recovery_health'
            | 'verify_recovery'
            | 'reopen_recovery'
            | 'finished'
            | 'post_release_data_epoch';
        failure_code?: 'recovery_verification_failed' | null;
        maintenance?: 'maintenance' | 'unverified';
    } | null;
    installed: string;
    edition: string;
    platform: string;
    blocker?: string;
    checking?: boolean;
    candidate?: {
        id: string;
        version: string;
        downtime_minutes: number;
        components: { name: string; from: string; to: string }[];
    };
    job?: { state: string; stage?: string };
};

export default function Updates({
    updateStatus,
    updateIssue,
    recentlyAuthenticated,
}: {
    updateStatus: UpdateStatus | null;
    updateIssue: string | null;
    recentlyAuthenticated: boolean;
}) {
    const t = useT();
    const release = updateStatus?.candidate;
    const state = updateStatus?.job?.state;
    const form = useForm({ release: '', confirmedRelease: '' });
    const check = useForm<Record<string, never>>({});
    const recoveryForm = useForm({ confirmedOperation: '' });
    const recovery = updateStatus?.recovery;
    const recoverySelection = recovery
        ? `${recovery.release}:${recovery.operation}:${recovery.plan}`
        : '';
    const recoveryConfirmed =
        recoverySelection !== '' &&
        recoveryForm.data.confirmedOperation === recoverySelection;
    const manualCheckSupported = typeof updateStatus?.checking === 'boolean';
    const checking = updateStatus?.checking === true;
    const busy =
        checking ||
        state === 'downloading' ||
        state === 'applying' ||
        recovery?.state === 'recovering' ||
        updateStatus?.independent?.reason === 'operation_in_progress';
    const canChange = !busy && !updateStatus?.blocker;
    const confirmed =
        release != null && form.data.confirmedRelease === release.id;

    useEffect(() => {
        // Also poll asynchronous independent work; legacy checking need not be true.
        const timer = window.setInterval(
            () => router.reload({ only: ['updateStatus', 'updateIssue'] }),
            5000,
        );
        return () => window.clearInterval(timer);
    }, []);

    const authorizeRecovery = () => {
        if (
            !recovery ||
            recovery.state !== 'available' ||
            recovery.execution !== 'not_started' ||
            !recoveryConfirmed ||
            !recentlyAuthenticated ||
            recoveryForm.processing ||
            busy
        )
            return;
        recoveryForm.transform(() => ({
            release: recovery.release,
            operation: recovery.operation,
            confirmed: true,
        }));
        recoveryForm.post('/settings/updates/request-recovery', {
            onSuccess: () => recoveryForm.reset(),
        });
    };

    const stage = updateStatus?.job?.stage;
    const stages: Record<string, string> = {
        preflight: t(
            'Checking compatibility and disk space',
            'Verificando compatibilidade e espaço em disco',
        ),
        quiesce: t(
            'Pausing writes and draining work',
            'Pausando gravações e aguardando trabalhos',
        ),
        backup: t(
            'Backing up and verifying recovery',
            'Criando backup e verificando a recuperação',
        ),
        load: t('Loading verified images', 'Carregando imagens verificadas'),
        migrate: t(
            'Applying database migrations',
            'Aplicando migrações do banco',
        ),
        switch: t(
            'Starting the updated services',
            'Iniciando serviços atualizados',
        ),
        health: t(
            'Checking service health',
            'Verificando a saúde dos serviços',
        ),
        reopen: t('Restoring access', 'Restabelecendo o acesso'),
    };
    const status = {
        downloading: t('Downloading and verifying', 'Baixando e verificando'),
        staged: t('Verified package ready', 'Pacote verificado e pronto'),
        applying: t('Applying update', 'Aplicando atualização'),
        completed: t('Update completed', 'Atualização concluída'),
        interrupted: t(
            'Update interrupted. Review the available recovery options below.',
            'Atualização interrompida. Confira as opções de recuperação abaixo.',
        ),
    }[state ?? ''];
    const blockers: Record<string, string> = {
        source_unavailable: t(
            'The release channel could not be reached. Check the release source on the host.',
            'Não foi possível acessar o canal de atualizações. Verifique a fonte de versões no host.',
        ),
        source_untrusted: t(
            'Release verification failed. This update cannot be installed.',
            'A verificação da versão falhou. Esta atualização não pode ser instalada.',
        ),
        incompatible: t(
            'The release does not match this installation. Ask the host operator to review the supported upgrade path.',
            'A versão não corresponde a esta instalação. Peça ao operador para revisar a atualização compatível.',
        ),
        disk: t(
            'Free space on the host for the package, backup and recovery copy.',
            'Libere espaço no host para o pacote, o backup e a cópia de recuperação.',
        ),
    };
    const issues: Record<string, string> = {
        not_configured: t(
            'Updates have not been configured for this installation.',
            'As atualizações ainda não foram configuradas para esta instalação.',
        ),
        bridge_key: t(
            'Update service configuration needs operator review.',
            'A configuração do serviço de atualização precisa de revisão pelo operador.',
        ),
        permission: t(
            'Update service access was refused. Review installation permissions.',
            'O acesso ao serviço de atualização foi recusado. Revise as permissões da instalação.',
        ),
        protocol: t(
            'The update service response is unsupported. Review service compatibility before continuing.',
            'O serviço de atualização retornou uma resposta incompatível. Revise a compatibilidade do serviço antes de continuar.',
        ),
    };
    const submit = (action: 'download' | 'apply') => {
        if (!release || !canChange || (action === 'apply' && !confirmed))
            return;
        form.transform(() =>
            action === 'apply'
                ? { confirmed: true, release: release.id }
                : { release: release.id },
        );
        form.post('/settings/updates/' + action);
    };

    return (
        <>
            <Head title={t('Update Center', 'Central de atualizações')} />
            <div className="min-w-0 space-y-6">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 space-y-1">
                        <h1 className="text-xl font-semibold">
                            {t('Update Center', 'Central de atualizações')}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Manage platform and extension updates independently.',
                                'Gerencie as atualizações da plataforma e das extensões de forma independente.',
                            )}
                        </p>
                    </div>
                    <Button
                        asChild
                        variant="outline"
                        className="h-auto min-h-11 whitespace-normal"
                    >
                        <Link href="/extensions?view=owned">
                            {t('My extensions', 'Minhas extensões')}
                        </Link>
                    </Button>
                </header>
                {updateStatus ? (
                    <>
                        <section
                            className="min-w-0 space-y-3 rounded-xl border bg-card p-4 text-card-foreground"
                            aria-labelledby="platform-update-title"
                        >
                            <h2
                                id="platform-update-title"
                                className="font-semibold"
                            >
                                {t(
                                    'Platform update',
                                    'Atualização da plataforma',
                                )}
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                {updateStatus.edition} · {updateStatus.platform}
                            </p>
                            <details className="text-sm">
                                <summary className="cursor-pointer rounded-sm focus-visible:outline-2 focus-visible:outline-ring">
                                    {t('Installed release', 'Versão instalada')}
                                </summary>
                                <p className="mt-2 font-mono text-xs break-all">
                                    {updateStatus.installed}
                                </p>
                            </details>
                        </section>
                        {manualCheckSupported && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={busy || check.processing}
                                onClick={() =>
                                    check.post('/settings/updates/check')
                                }
                            >
                                {t(
                                    'Check for updates',
                                    'Verificar atualizações',
                                )}
                            </Button>
                        )}
                        {checking && (
                            <p role="status">
                                {t(
                                    'Checking for updates…',
                                    'Verificando atualizações…',
                                )}
                            </p>
                        )}
                        {check.errors.check && (
                            <p role="alert" className="text-destructive">
                                {t(
                                    'The update check could not start.',
                                    'Não foi possível iniciar a verificação de atualizações.',
                                )}
                            </p>
                        )}
                        {!checking && updateStatus.blocker && (
                            <p role="status">
                                {blockers[updateStatus.blocker] ??
                                    blockers.source_unavailable}
                            </p>
                        )}
                        {status && (
                            <p role="status">
                                {status} {stage && stages[stage]}
                            </p>
                        )}
                        {release ? (
                            <section className="space-y-3 rounded-lg border p-4">
                                <h2 className="font-semibold">
                                    {t(
                                        'Available release',
                                        'Versão disponível',
                                    )}{' '}
                                    {release.version}
                                </h2>
                                <p>
                                    {t(
                                        'Estimated downtime: {minutes} minutes.',
                                        'Indisponibilidade estimada: {minutes} minutos.',
                                        {
                                            minutes: release.downtime_minutes,
                                        },
                                    )}
                                </p>
                                <ul className="space-y-1">
                                    {release.components.map((component) => (
                                        <li key={component.name}>
                                            {component.name} · {component.from}{' '}
                                            → {component.to}
                                        </li>
                                    ))}
                                </ul>
                                {canChange &&
                                !recentlyAuthenticated &&
                                (!state ||
                                    state === 'staged' ||
                                    state === 'completed') ? (
                                    <Link
                                        className="underline"
                                        href="/settings/updates/authorize"
                                    >
                                        {t(
                                            'Confirm your password to continue',
                                            'Confirme sua senha para continuar',
                                        )}
                                    </Link>
                                ) : state === 'staged' ? (
                                    <div className="space-y-2">
                                        <label className="flex items-center gap-2">
                                            <input
                                                type="checkbox"
                                                checked={confirmed}
                                                onChange={(event) =>
                                                    form.setData(
                                                        'confirmedRelease',
                                                        event.target.checked
                                                            ? release.id
                                                            : '',
                                                    )
                                                }
                                            />
                                            {t(
                                                'Approve this update and its maintenance window',
                                                'Aprovar esta atualização e sua janela de manutenção',
                                            )}
                                        </label>
                                        <Button
                                            disabled={
                                                !confirmed ||
                                                form.processing ||
                                                !canChange
                                            }
                                            onClick={() => submit('apply')}
                                        >
                                            {t(
                                                'Apply update',
                                                'Aplicar atualização',
                                            )}
                                        </Button>
                                    </div>
                                ) : !state || state === 'completed' ? (
                                    <Button
                                        variant="outline"
                                        disabled={form.processing || !canChange}
                                        onClick={() => submit('download')}
                                    >
                                        {t(
                                            'Download update',
                                            'Baixar atualização',
                                        )}
                                    </Button>
                                ) : null}
                            </section>
                        ) : (
                            !checking &&
                            !updateStatus.blocker && (
                                <p role="status">
                                    {t(
                                        'No update available.',
                                        'Nenhuma atualização disponível.',
                                    )}
                                </p>
                            )
                        )}
                        <section
                            className="min-w-0 space-y-3 rounded-xl border bg-card p-4 text-card-foreground"
                            aria-labelledby="recovery-title"
                        >
                            <h2 id="recovery-title" className="font-semibold">
                                {t('Backup & recovery', 'Backup e recuperação')}
                            </h2>
                            <BackupReceipt
                                backup={updateStatus.backup ?? null}
                            />
                            <RecoveryAuthorization
                                recovery={recovery ?? null}
                                recentlyAuthenticated={recentlyAuthenticated}
                                confirmed={recoveryConfirmed}
                                processing={recoveryForm.processing || busy}
                                error={Boolean(
                                    recoveryForm.errors.confirmedOperation ||
                                    Object.keys(recoveryForm.errors).length,
                                )}
                                onConfirm={(value) =>
                                    recoveryForm.setData(
                                        'confirmedOperation',
                                        value ? recoverySelection : '',
                                    )
                                }
                                onAuthorize={authorizeRecovery}
                            />
                        </section>
                        {form.errors.release && (
                            <p role="alert" className="text-destructive">
                                {t(
                                    'The host refused the request. Reload Updates and review its status before trying again.',
                                    'O host recusou a solicitação. Recarregue Atualizações e confira o estado antes de tentar novamente.',
                                )}
                            </p>
                        )}
                    </>
                ) : (
                    <p role="status">
                        {issues[updateIssue ?? ''] ??
                            t(
                                'The host updater is unavailable. Ask the installation operator to check its service.',
                                'O atualizador do host está indisponível. Peça ao operador para conferir o serviço.',
                            )}
                    </p>
                )}
                {updateStatus?.independent ? (
                    <>
                        <IndependentUpdates
                            data={updateStatus.independent}
                            busy={busy}
                            recentlyAuthenticated={recentlyAuthenticated}
                        />
                        <OperationHistory
                            entries={updateStatus.independent.history}
                        />
                    </>
                ) : (
                    <section
                        className="min-w-0 space-y-3 rounded-xl border bg-card p-4 text-card-foreground"
                        aria-labelledby="extension-updates-title"
                    >
                        <h2
                            id="extension-updates-title"
                            className="font-semibold"
                        >
                            {t(
                                'Extension updates',
                                'Atualizações de extensões',
                            )}
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Extension versions, compatible update plans and release history are not provided by this update service yet.',
                                'Este serviço de atualização ainda não fornece versões de extensões, planos de atualização compatíveis e histórico de versões.',
                            )}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Review installation, activation and licenses in My extensions. Update actions require a verified compatible plan.',
                                'Consulte instalação, ativação e licenças em Minhas extensões. As ações de atualização exigem um plano compatível verificado.',
                            )}
                        </p>
                        <Button
                            asChild
                            variant="outline"
                            className="h-auto min-h-11 whitespace-normal"
                        >
                            <Link href="/extensions?view=owned">
                                {t('Manage extensions', 'Gerenciar extensões')}
                            </Link>
                        </Button>
                    </section>
                )}
            </div>
        </>
    );
}

// Authorization enrollment and recovery execution are separate host operations.
export function RecoveryAuthorization({
    recovery,
    recentlyAuthenticated,
    confirmed,
    processing,
    error,
    onConfirm,
    onAuthorize,
}: {
    recovery: UpdateStatus['recovery'];
    recentlyAuthenticated: boolean;
    confirmed: boolean;
    processing: boolean;
    error: boolean;
    onConfirm: (value: boolean) => void;
    onAuthorize: () => void;
}) {
    const t = useT();
    const running =
        recovery &&
        [
            'quiesce',
            'restore',
            'recovery_health',
            'verify_recovery',
            'reopen_recovery',
            'finished',
            'post_release_data_epoch',
        ].includes(recovery.execution);
    if (
        !recovery ||
        (recovery.execution === 'not_started'
            ? !['available', 'authorized'].includes(recovery.state)
            : !running ||
              !['recovering', 'recovered', 'reconciliation_required'].includes(
                  recovery.state,
              ))
    )
        return (
            <p className="text-sm text-muted-foreground">
                {t(
                    'No supported recovery operation is currently available. Recovery readiness has not been confirmed.',
                    'Nenhuma operação de recuperação compatível está disponível no momento. A prontidão da recuperação não foi confirmada.',
                )}
            </p>
        );
    if (recovery.execution !== 'not_started') {
        const phases: Record<string, string> = {
            quiesce: t(
                'Pausing writes for recovery',
                'Pausando gravações para recuperação',
            ),
            restore: t(
                'Restoring the verified checkpoint',
                'Restaurando o checkpoint verificado',
            ),
            recovery_health: t(
                'Checking restored services',
                'Verificando serviços restaurados',
            ),
            verify_recovery: t(
                'Verifying restored installation and access',
                'Verificando instalação e acesso restaurados',
            ),
            reopen_recovery: t(
                'Restoring access after verification',
                'Restabelecendo acesso após verificação',
            ),
        };
        return (
            <div className="min-w-0 space-y-2 text-sm" aria-live="polite">
                <p
                    role="status"
                    className={
                        recovery.state === 'reconciliation_required'
                            ? 'font-medium text-destructive'
                            : 'font-medium'
                    }
                >
                    {recovery.state === 'recovered'
                        ? t(
                              'Recovery completed and verified.',
                              'Recuperação concluída e verificada.',
                          )
                        : recovery.state === 'reconciliation_required'
                          ? t(
                                'Recovery requires operator reconciliation.',
                                'A recuperação exige reconciliação pelo operador.',
                            )
                          : t(
                                'Recovery in progress.',
                                'Recuperação em andamento.',
                            )}
                </p>
                {phases[recovery.execution] && (
                    <p>{phases[recovery.execution]}</p>
                )}
                {recovery.execution === 'post_release_data_epoch' && (
                    <p>
                        {t(
                            'This update already reopened access. A checkpoint cannot replace newer records without reconciliation.',
                            'Esta atualização já restabeleceu o acesso. Um checkpoint não pode substituir registros mais recentes sem reconciliação.',
                        )}
                    </p>
                )}
                {recovery.failure_code === 'recovery_verification_failed' && (
                    <p>
                        {t(
                            'Restored state could not be verified. Automatic retry is unavailable.',
                            'Não foi possível verificar o estado restaurado. A repetição automática está indisponível.',
                        )}
                    </p>
                )}
                {recovery.maintenance && recovery.state !== 'recovered' && (
                    <p>
                        {recovery.maintenance === 'maintenance'
                            ? t(
                                  'Maintenance closure was confirmed.',
                                  'O fechamento em manutenção foi confirmado.',
                              )
                            : t(
                                  'Maintenance closure has not been verified.',
                                  'O fechamento em manutenção não foi verificado.',
                              )}
                    </p>
                )}
            </div>
        );
    }
    return (
        <div className="space-y-3 text-sm">
            <p role="status">
                {recovery.state === 'authorized'
                    ? t(
                          'Authorization registered. Recovery has not started.',
                          'Autorização registrada. A recuperação não foi iniciada.',
                      )
                    : t(
                          'Recovery requires a separate authorization. Registering it does not start recovery.',
                          'A recuperação exige uma autorização separada. O registro não inicia a recuperação.',
                      )}
            </p>
            {recovery.state === 'available' &&
                (!recentlyAuthenticated ? (
                    <Button
                        asChild
                        variant="outline"
                        className="h-auto min-h-11 whitespace-normal"
                    >
                        <Link href="/settings/updates/authorize">
                            {t(
                                'Confirm your password to continue',
                                'Confirme sua senha para continuar',
                            )}
                        </Link>
                    </Button>
                ) : (
                    <>
                        <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2">
                            <input
                                type="checkbox"
                                className="mt-1 size-4 shrink-0"
                                checked={confirmed}
                                disabled={processing}
                                onChange={(event) =>
                                    onConfirm(event.target.checked)
                                }
                            />
                            <span>
                                {t(
                                    'Register authorization for this recovery operation',
                                    'Registrar autorização para esta operação de recuperação',
                                )}
                            </span>
                        </label>
                        <Button
                            type="button"
                            className="h-auto min-h-11 whitespace-normal"
                            disabled={!confirmed || processing}
                            onClick={onAuthorize}
                        >
                            {t(
                                'Register recovery authorization',
                                'Registrar autorização de recuperação',
                            )}
                        </Button>
                    </>
                ))}
            {error && (
                <p role="alert" className="text-destructive">
                    {t(
                        'Authorization could not be registered. Refresh the operation status before trying again.',
                        'Não foi possível registrar a autorização. Atualize o estado da operação antes de tentar novamente.',
                    )}
                </p>
            )}
        </div>
    );
}

// A retained receipt is evidence of its own timestamps, never current recovery readiness.
export function BackupReceipt({ backup }: { backup: UpdateStatus['backup'] }) {
    const t = useT();
    const locale = useLocale();
    const valid =
        backup &&
        Number.isSafeInteger(backup.capturedAt) &&
        Number.isSafeInteger(backup.verifiedAt) &&
        backup.capturedAt > 0 &&
        backup.verifiedAt >= backup.capturedAt &&
        backup.verifiedAt <= Date.now() / 1000;
    if (!valid)
        return (
            <p className="text-sm text-muted-foreground">
                {t(
                    'No verified backup receipt is available.',
                    'Nenhum recibo de backup verificado está disponível.',
                )}
            </p>
        );
    const date = (seconds: number) =>
        new Intl.DateTimeFormat(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(new Date(seconds * 1000));
    return (
        <div className="space-y-2 text-sm">
            <dl className="grid gap-2 sm:grid-cols-2">
                <div>
                    <dt className="text-muted-foreground">
                        {t('Backup captured', 'Backup capturado')}
                    </dt>
                    <dd>
                        <time
                            dateTime={new Date(
                                backup.capturedAt * 1000,
                            ).toISOString()}
                        >
                            {date(backup.capturedAt)}
                        </time>
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">
                        {t(
                            'Backup receipt verified',
                            'Recibo de backup verificado',
                        )}
                    </dt>
                    <dd>
                        <time
                            dateTime={new Date(
                                backup.verifiedAt * 1000,
                            ).toISOString()}
                        >
                            {date(backup.verifiedAt)}
                        </time>
                    </dd>
                </div>
            </dl>
            <p className="text-muted-foreground">
                {t(
                    'This retained receipt does not confirm current recovery readiness.',
                    'Este recibo retido não confirma a prontidão atual da recuperação.',
                )}
            </p>
        </div>
    );
}

// Host observations and reviewed plan endpoints are separate records.
function IndependentUpdates({
    data,
    busy,
    recentlyAuthenticated,
}: {
    data: IndependentStatus;
    busy: boolean;
    recentlyAuthenticated: boolean;
}) {
    const t = useT();
    const selected = useForm<{ selection: string[]; observation: string }>({
        selection: [],
        observation: '',
    });
    const review = useForm({ confirmedPreview: '' });
    const observation = data.observation;
    const preview = data.preview;
    const available = data.state === 'available' && observation !== null;
    const canPreview = available && data.capabilities.preview && !busy;
    const matchesSelection =
        preview !== null &&
        observation !== null &&
        selected.data.observation === observation.sha256 &&
        preview.observation_sha256 === observation.sha256 &&
        preview.selection.length === selected.data.selection.length &&
        preview.selection.every((id) => selected.data.selection.includes(id));
    const canFreeze =
        available &&
        matchesSelection &&
        data.capabilities.freeze &&
        !busy &&
        preview?.state === 'preview' &&
        preview.observation_sha256 === observation.sha256;
    const confirmed =
        preview !== null && review.data.confirmedPreview === preview.sha256;
    const selectionCurrent =
        observation !== null &&
        selected.data.observation === observation.sha256;
    const toggle = (
        id: string,
        kind: 'platform' | 'extension',
        checked: boolean,
    ) => {
        const extensionIds = new Set(
            data.releases
                .filter((release) => release.kind === 'extension')
                .map((release) => release.id),
        );
        const current = selectionCurrent ? selected.data.selection : [];
        selected.setData({
            observation: observation?.sha256 ?? '',
            selection: checked
                ? kind === 'platform'
                    ? [id]
                    : [
                          ...current.filter(
                              (value) =>
                                  extensionIds.has(value) && value !== id,
                          ),
                          id,
                      ].slice(0, 32)
                : current.filter((value) => value !== id),
        });
    };
    const requestPreview = () => {
        if (
            !canPreview ||
            !observation ||
            !selectionCurrent ||
            !recentlyAuthenticated ||
            selected.data.selection.length < 1
        )
            return;
        review.reset();
        selected.transform(({ selection }) => ({
            selection,
            observation_sha256: observation.sha256,
        }));
        selected.post('/settings/updates/preview-update', {
            onSuccess: () => review.reset(),
        });
    };
    const freeze = () => {
        if (!canFreeze || !preview || !confirmed || !recentlyAuthenticated)
            return;
        review.transform(() => ({
            preview_sha256: preview.sha256,
            confirmed: true,
        }));
        review.post('/settings/updates/freeze-preview');
    };
    const apply = () => {
        if (
            !data.capabilities.apply ||
            !preview ||
            preview.state !== 'frozen' ||
            !matchesSelection ||
            !confirmed ||
            !recentlyAuthenticated ||
            busy
        )
            return;
        review.transform(() => ({
            preview_sha256: preview.sha256,
            confirmed: true,
        }));
        review.post('/settings/updates/apply-preview');
    };
    return (
        <section
            className="min-w-0 space-y-5 rounded-xl border bg-card p-4 text-card-foreground"
            aria-labelledby="independent-update-title"
        >
            <h2 id="independent-update-title" className="font-semibold">
                {t('Independent updates', 'Atualizações independentes')}
            </h2>
            {data.reason === 'operation_in_progress' && (
                <p role="status">
                    {t(
                        'The host is processing the plan request. Completion will be shown only after status verification.',
                        'O host está processando a solicitação do plano. A conclusão será exibida somente após verificar o estado.',
                    )}
                </p>
            )}
            {!available && (
                <p role="status">
                    {data.reason === 'coordinator_unavailable'
                        ? t(
                              'This Full host requires its qualified update coordinator.',
                              'Este host Full exige seu coordenador de atualizações qualificado.',
                          )
                        : t(
                              'The host has not admitted an independent update operation.',
                              'O host não admitiu uma operação de atualização independente.',
                          )}
                </p>
            )}
            {observation && (
                <div className="min-w-0 space-y-3">
                    <h3 className="font-medium">
                        {t('Measured installation', 'Instalação observada')}
                    </h3>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'This observation describes current installed state. A plan describes a proposed change.',
                            'Esta observação descreve o estado instalado atual. Um plano descreve uma alteração proposta.',
                        )}
                    </p>
                    <IdentityField
                        label={t('Platform source', 'Fonte da plataforma')}
                        value={observation.platform.source_sha}
                    />
                    <IdentityField
                        label={t('Platform contract', 'Contrato da plataforma')}
                        value={observation.platform.platform_contract}
                    />
                    <p className="text-sm">
                        {t(
                            'Platform version is unavailable without authenticated version metadata.',
                            'A versão da plataforma está indisponível sem metadados de versão autenticados.',
                        )}
                    </p>
                    <details className="min-w-0 text-sm">
                        <summary className="min-h-11 cursor-pointer py-3">
                            {t(
                                'Observation identity',
                                'Identidade da observação',
                            )}
                        </summary>
                        <IdentityField
                            label={t(
                                'Observation digest',
                                'Hash da observação',
                            )}
                            value={observation.sha256}
                        />
                        <IdentityField
                            label={t('Installation', 'Instalação')}
                            value={observation.installation_id}
                        />
                        <IdentityField
                            label={t(
                                'Platform package',
                                'Pacote da plataforma',
                            )}
                            value={observation.platform.package_sha256}
                        />
                    </details>
                    <h4 className="text-sm font-medium">
                        {t('Observed Core packages', 'Pacotes Core observados')}
                    </h4>
                    {Object.entries(observation.core_packages).map(
                        ([id, digest]) => (
                            <IdentityField key={id} label={id} value={digest} />
                        ),
                    )}
                    {Object.keys(observation.core_packages).length === 0 && (
                        <p className="text-sm">
                            {t(
                                'No Core packages were found in this observation.',
                                'Nenhum pacote Core foi encontrado nesta observação.',
                            )}
                        </p>
                    )}
                    <div className="grid min-w-0 gap-3 lg:grid-cols-2">
                        {observation.extensions.map((extension) => (
                            <div
                                key={extension.sku}
                                className="min-w-0 space-y-2 rounded-lg border p-3"
                            >
                                <h4 className="font-medium break-words">
                                    {extension.sku} · {extension.version}
                                </h4>
                                <p className="text-sm">
                                    {extension.active
                                        ? t('Active', 'Ativa')
                                        : t('Inactive', 'Inativa')}
                                </p>
                                <p className="text-sm">
                                    {t(
                                        'Runtime registration attestation is unavailable.',
                                        'A atestação de registro no runtime está indisponível.',
                                    )}
                                </p>
                                <p className="text-sm">
                                    {t(
                                        'Commercial eligibility is not established by a preservation fingerprint.',
                                        'A elegibilidade comercial não é estabelecida por um hash de preservação.',
                                    )}
                                </p>
                                <details className="min-w-0 text-sm">
                                    <summary className="min-h-11 cursor-pointer py-3">
                                        {t(
                                            'Observed configuration and rights',
                                            'Configuração e direitos observados',
                                        )}
                                    </summary>
                                    <IdentityField
                                        label={t(
                                            'Configuration digest',
                                            'Hash da configuração',
                                        )}
                                        value={extension.configuration_sha256}
                                    />
                                    <IdentityField
                                        label={t(
                                            'Rights digest',
                                            'Hash dos direitos',
                                        )}
                                        value={extension.rights_sha256}
                                    />
                                    <IdentityField
                                        label={t(
                                            'Package manifest',
                                            'Manifesto do pacote',
                                        )}
                                        value={extension.manifest_sha256}
                                    />
                                    <IdentityField
                                        label={t(
                                            'Package payload',
                                            'Conteúdo do pacote',
                                        )}
                                        value={extension.payload_sha256}
                                    />
                                    <IdentityField
                                        label={t(
                                            'State revision',
                                            'Revisão do estado',
                                        )}
                                        value={extension.revision}
                                    />
                                </details>
                            </div>
                        ))}
                    </div>
                    {observation.extensions.length === 0 && (
                        <p className="text-sm">
                            {t(
                                'No extensions were found in this complete observation.',
                                'Nenhuma extensão foi encontrada nesta observação completa.',
                            )}
                        </p>
                    )}
                </div>
            )}
            <div className="min-w-0 space-y-3">
                <h3 className="font-medium">
                    {t(
                        'Available signed releases',
                        'Versões assinadas disponíveis',
                    )}
                </h3>
                {data.releases.map((release) => (
                    <label
                        key={release.id}
                        className="flex min-h-11 cursor-pointer items-start gap-3 rounded-lg border p-3"
                    >
                        <input
                            type="checkbox"
                            className="mt-1 size-4 shrink-0"
                            checked={
                                selectionCurrent &&
                                selected.data.selection.includes(release.id)
                            }
                            disabled={!canPreview || selected.processing}
                            onChange={(event) =>
                                toggle(
                                    release.id,
                                    release.kind,
                                    event.target.checked,
                                )
                            }
                        />
                        <span className="min-w-0 space-y-1 text-sm">
                            <span className="block font-medium break-words">
                                {release.sku ?? t('Platform', 'Plataforma')}
                                {release.version && ` · ${release.version}`}
                            </span>
                            <span className="block">
                                {t(
                                    'Release notes are not available from this verified source.',
                                    'As notas da versão não estão disponíveis nesta fonte verificada.',
                                )}
                            </span>
                            {release.source_sha && (
                                <span className="block font-mono text-xs break-all">
                                    {release.source_sha}
                                </span>
                            )}
                        </span>
                    </label>
                ))}
                {data.releases.length === 0 && (
                    <p className="text-sm">
                        {t(
                            'No independent release has been admitted by the host.',
                            'Nenhuma versão independente foi admitida pelo host.',
                        )}
                    </p>
                )}
                {!recentlyAuthenticated && data.capabilities.preview ? (
                    <Button
                        asChild
                        variant="outline"
                        className="h-auto min-h-11 whitespace-normal"
                    >
                        <Link href="/settings/updates/authorize">
                            {t(
                                'Confirm your password to continue',
                                'Confirme sua senha para continuar',
                            )}
                        </Link>
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        className="h-auto min-h-11 whitespace-normal"
                        disabled={
                            !canPreview ||
                            !selectionCurrent ||
                            selected.processing ||
                            selected.data.selection.length === 0
                        }
                        onClick={requestPreview}
                    >
                        {t(
                            'Preview selected updates',
                            'Pré-visualizar atualizações selecionadas',
                        )}
                    </Button>
                )}
                {Object.keys(selected.errors).length > 0 && (
                    <p role="alert" className="text-sm text-destructive">
                        {t(
                            'The host refused the plan preview. Refresh the measured installation state and review the selection.',
                            'O host recusou a prévia do plano. Atualize o estado observado da instalação e revise a seleção.',
                        )}
                    </p>
                )}
            </div>
            {preview && (
                <div className="min-w-0 space-y-4 border-t pt-4">
                    <h3 className="font-medium">
                        {preview.operation === 'extension-install'
                            ? t(
                                  'Review initial inactive installation',
                                  'Revise a instalação inicial inativa',
                              )
                            : t(
                                  'Review the entire compatible plan',
                                  'Revise o plano compatível inteiro',
                              )}
                    </h3>
                    <p className="text-sm">
                        {t(
                            'Review every platform, Core and extension subject before freezing this plan. A frozen preview does not start an update.',
                            'Revise todos os componentes da plataforma, Core e extensões antes de congelar este plano. Uma prévia congelada não inicia uma atualização.',
                        )}
                    </p>
                    <IdentityField
                        label={t('Plan digest', 'Hash do plano')}
                        value={preview.plan_sha256}
                    />
                    <details className="min-w-0 text-sm">
                        <summary className="min-h-11 cursor-pointer py-3">
                            {t(
                                'Selected release identities',
                                'Identidades das versões selecionadas',
                            )}
                        </summary>
                        {preview.selection.map((id) => (
                            <IdentityField
                                key={id}
                                label={t('Release', 'Versão')}
                                value={id}
                            />
                        ))}
                    </details>
                    <PlanComposition
                        label={t('Before', 'Antes')}
                        state={preview.before}
                    />
                    <PlanComposition
                        label={t('After', 'Depois')}
                        state={preview.after}
                    />
                    {preview.state === 'frozen' &&
                    matchesSelection &&
                    confirmed ? (
                        <>
                            <p role="status">
                                {t(
                                    'Reviewed plan frozen. Execution has not started.',
                                    'Plano revisado e congelado. A execução não foi iniciada.',
                                )}
                            </p>
                            {data.capabilities.apply && (
                                <Button
                                    type="button"
                                    className="min-h-11"
                                    disabled={
                                        busy ||
                                        !recentlyAuthenticated ||
                                        review.processing
                                    }
                                    onClick={apply}
                                >
                                    {t('Apply update', 'Aplicar atualização')}
                                </Button>
                            )}
                        </>
                    ) : preview.state === 'frozen' || !matchesSelection ? (
                        <p role="status">
                            {t(
                                'This retained plan does not confirm the current selection. Request and review a fresh preview.',
                                'Este plano retido não confirma a seleção atual. Solicite e revise uma nova prévia.',
                            )}
                        </p>
                    ) : (
                        <>
                            <label className="flex min-h-11 cursor-pointer items-start gap-3 py-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="mt-1 size-4 shrink-0"
                                    disabled={!canFreeze || review.processing}
                                    checked={confirmed}
                                    onChange={(event) =>
                                        review.setData(
                                            'confirmedPreview',
                                            event.target.checked
                                                ? preview.sha256
                                                : '',
                                        )
                                    }
                                />
                                <span>
                                    {t(
                                        'I reviewed every subject in this exact plan.',
                                        'Revisei todos os componentes deste plano exato.',
                                    )}
                                </span>
                            </label>
                            <Button
                                type="button"
                                className="h-auto min-h-11 whitespace-normal"
                                disabled={
                                    !canFreeze ||
                                    !confirmed ||
                                    !recentlyAuthenticated ||
                                    review.processing
                                }
                                onClick={freeze}
                            >
                                {t(
                                    'Freeze reviewed plan',
                                    'Congelar plano revisado',
                                )}
                            </Button>
                        </>
                    )}
                    {Object.keys(review.errors).length > 0 && (
                        <p role="alert" className="text-sm text-destructive">
                            {t(
                                'The reviewed plan could not be frozen. Refresh the state and create a new preview.',
                                'Não foi possível congelar o plano revisado. Atualize o estado e crie uma nova prévia.',
                            )}
                        </p>
                    )}
                    {!data.capabilities.apply && (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Independent update execution is not enabled by this host contract.',
                                'A execução de atualizações independentes não está habilitada neste contrato do host.',
                            )}
                        </p>
                    )}
                </div>
            )}
        </section>
    );
}

function IdentityField({ label, value }: { label: string; value: string }) {
    return (
        <p className="min-w-0 text-sm break-words">
            <span className="font-medium">{label}: </span>
            <span className="font-mono text-xs break-all">{value}</span>
        </p>
    );
}

function PlanComposition({
    label,
    state,
}: {
    label: string;
    state: PlanInventory;
}) {
    const t = useT();
    return (
        <div className="min-w-0 space-y-3 rounded-lg border p-3">
            <h4 className="font-medium">{label}</h4>
            <IdentityField
                label={t('Installation', 'Instalação')}
                value={state.installation_id}
            />
            <IdentityField
                label={t('Platform source', 'Fonte da plataforma')}
                value={state.source_sha}
            />
            <IdentityField
                label={t('Platform package', 'Pacote da plataforma')}
                value={state.package_sha256}
            />
            <IdentityField
                label={t('Platform contract', 'Contrato da plataforma')}
                value={state.platform_contract}
            />
            <IdentityField
                label={t('Architecture', 'Arquitetura')}
                value={state.platform}
            />
            <h5 className="text-sm font-medium">
                {t('Core packages', 'Pacotes Core')}
            </h5>
            {Object.entries(state.core_packages).map(([id, digest]) => (
                <IdentityField key={id} label={id} value={digest} />
            ))}
            {Object.keys(state.core_packages).length === 0 && (
                <p className="text-sm">
                    {t(
                        'No Core packages in this plan.',
                        'Nenhum pacote Core neste plano.',
                    )}
                </p>
            )}
            <h5 className="text-sm font-medium">
                {t('Extensions', 'Extensões')}
            </h5>
            {Object.entries(state.extensions).map(([sku, entry]) => (
                <div key={sku} className="min-w-0 space-y-1 border-t pt-3">
                    <p className="text-sm font-medium break-words">
                        {sku} · {entry.version} ·{' '}
                        {entry.active
                            ? t('Active', 'Ativa')
                            : t('Inactive', 'Inativa')}
                    </p>
                    <IdentityField
                        label={t('Package manifest', 'Manifesto do pacote')}
                        value={entry.manifest_sha256}
                    />
                    <IdentityField
                        label={t('Package payload', 'Conteúdo do pacote')}
                        value={entry.payload_sha256}
                    />
                    <IdentityField
                        label={t(
                            'Configuration digest',
                            'Hash da configuração',
                        )}
                        value={entry.configuration_sha256}
                    />
                    <IdentityField
                        label={t('Rights digest', 'Hash dos direitos')}
                        value={entry.rights_sha256}
                    />
                    <IdentityField
                        label={t('State revision', 'Revisão do estado')}
                        value={entry.revision}
                    />
                </div>
            ))}
            {Object.keys(state.extensions).length === 0 && (
                <p className="text-sm">
                    {t(
                        'No extensions in this plan.',
                        'Nenhuma extensão neste plano.',
                    )}
                </p>
            )}
        </div>
    );
}

function OperationHistory({
    entries,
}: {
    entries: IndependentStatus['history'];
}) {
    const t = useT();
    const locale = useLocale();
    const states: Record<string, string> = {
        in_progress: t('In progress', 'Em andamento'),
        completed: t('Completed', 'Concluída'),
        interrupted: t('Interrupted', 'Interrompida'),
        recovered: t('Recovered', 'Recuperada'),
        reconciliation_required: t(
            'Reconciliation required',
            'Reconciliação necessária',
        ),
    };
    const phases: Record<string, string> = {
        preflight: t('Preflight verification', 'Verificação prévia'),
        quiesce: t('Pausing writes', 'Pausando gravações'),
        backup: t('Creating backup', 'Criando backup'),
        load: t('Loading verified packages', 'Carregando pacotes verificados'),
        migrate: t('Applying migrations', 'Aplicando migrações'),
        switch: t('Switching services', 'Alternando serviços'),
        health: t(
            'Checking service health',
            'Verificando a saúde dos serviços',
        ),
        reopen: t('Restoring access', 'Restabelecendo o acesso'),
        restore: t('Restoring checkpoint', 'Restaurando checkpoint'),
        recovery_health: t(
            'Checking restored services',
            'Verificando serviços restaurados',
        ),
        verify_recovery: t(
            'Verifying restored installation and access',
            'Verificando instalação e acesso restaurados',
        ),
        reopen_recovery: t(
            'Restoring access after verification',
            'Restabelecendo acesso após verificação',
        ),
    };
    return (
        <section
            className="min-w-0 space-y-3 rounded-xl border bg-card p-4 text-card-foreground"
            aria-labelledby="update-history-title"
        >
            <h2 id="update-history-title" className="font-semibold">
                {t('Update history', 'Histórico de atualizações')}
            </h2>
            {entries.length === 0 && (
                <p className="text-sm">
                    {t(
                        'No retained operation journal was provided by the host.',
                        'O host não forneceu um diário de operação retido.',
                    )}
                </p>
            )}
            {entries.map((entry, index) => {
                const date =
                    entry.occurred_at === null
                        ? null
                        : new Date(entry.occurred_at * 1000);
                const validDate =
                    date !== null && Number.isFinite(date.getTime());
                return (
                    <article
                        key={`${entry.operation_id ?? 'unrecorded'}:${entry.kind}:${index}`}
                        className="min-w-0 space-y-2 rounded-lg border p-3 text-sm"
                    >
                        <p className="font-medium">
                            {entry.kind === 'recovery'
                                ? t('Recovery', 'Recuperação')
                                : t('Update', 'Atualização')}{' '}
                            · {states[entry.state]}
                        </p>
                        {entry.phase && <p>{phases[entry.phase]}</p>}
                        {validDate ? (
                            <time dateTime={date.toISOString()}>
                                {new Intl.DateTimeFormat(locale, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }).format(date)}
                            </time>
                        ) : (
                            <p>
                                {t(
                                    'The operation time was not recorded.',
                                    'O horário da operação não foi registrado.',
                                )}
                            </p>
                        )}
                        {entry.operation_id && (
                            <IdentityField
                                label={t(
                                    'Operation identity',
                                    'Identidade da operação',
                                )}
                                value={entry.operation_id}
                            />
                        )}
                        {entry.plan_sha256 && (
                            <IdentityField
                                label={t('Plan digest', 'Hash do plano')}
                                value={entry.plan_sha256}
                            />
                        )}
                    </article>
                );
            })}
        </section>
    );
}
