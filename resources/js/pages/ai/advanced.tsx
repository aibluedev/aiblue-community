import { useLocale, useT } from '@/platform/i18n';
import CoreApplicationNotice from '@/ai/core-application-notice';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { api, base, humanError, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { Credential } from '@/ai/provider-settings';
import PlatformLayout from '@/platform/layout';
import ContextDiagnostics from '@/ai/context-diagnostics';
import InstructionEditor from '@/ai/instruction-editor';
import LongTextEditor from '@/ai/long-text-editor';
import ProjectAdministration, {
    type AdminProject,
} from '@/ai/project-administration';

type Props = {
    coreApplication?: import('@/ai/core-application-notice').CoreApplication;
    workspace: Workspace;
    project: AdminProject;
    members: { id: number; name: string }[];
    managers: number[];
    core: {
        version: string;
        sha256: string;
        activation: string;
        expires_at: string | null;
        revoked_at: string | null;
    } | null;
    evaluationPackages?: {
        id: string;
        version: string;
        sha256: string;
        bytes: number;
    }[];
    privatePilotPackageId?: string | null;
    production?: boolean;
    ownerEvaluationAvailable?: boolean;
    contextModels: { provider: string; id: string; context_tokens: number }[];
    contextConversations: { id: string; title: string }[];
    configuration: Record<string, unknown>;
    credential: Credential;
    packages: { id: string; name: string; kind: string; version: string }[];
    diagnosticRuns: {
        id: string;
        provider: string;
        state: string;
        created_at: string;
    }[];
    unresolved: { id: string; error_code: string }[];
};
export default function Advanced({
    workspace,
    project,
    members,
    managers,
    core,
    coreApplication,
    privatePilotPackageId,
    evaluationPackages = [],
    production = false,
    ownerEvaluationAvailable = false,
    packages,
    unresolved,
    diagnosticRuns,
    contextModels,
    contextConversations,
}: Props) {
    const uiLocale = useLocale();
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const t = translateUi;
    const root = base(workspace);
    const path = `${root}/projects/${project.id}`;
    const [contextProfile, setContextProfile] = useState<string>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [skill, setSkill] = useState({
        name: '',
        kind: 'skill',
        version: '1.0.0',
        instructions: '',
        references: '',
    });
    const [resolution, setResolution] = useState({
        run_id: '',
        attempt_id: '',
        input_tokens: 0,
        output_tokens: 0,
        reason: '',
    });
    const [packageId, setPackageId] = useState(privatePilotPackageId ?? '');
    const selectedEvaluation = evaluationPackages.some(
        (p) => p.id === packageId,
    );
    const [acknowledged, setAcknowledged] = useState(false);
    const [snapshot, setSnapshot] = useState('');
    const perform = async (fn: () => Promise<void>) => {
        setBusy(true);
        setError('');
        setNotice('');
        try {
            await fn();
        } catch (e) {
            setError(
                translateUi(
                    humanError(
                        e instanceof SyntaxError
                            ? 'invalid_json'
                            : e instanceof Error
                              ? e.message
                              : 'request_failed',
                        false,
                    ),
                    humanError(
                        e instanceof SyntaxError
                            ? 'invalid_json'
                            : e instanceof Error
                              ? e.message
                              : 'request_failed',
                        true,
                    ),
                ),
            );
        } finally {
            setBusy(false);
        }
    };
    return (
        <PlatformLayout>
            <Head title={t('Operator controls', 'Controles do operador')}>
                <meta name="robots" content="noindex,nofollow" />
            </Head>
            <div className="reading-width space-y-7">
                <Button variant="ghost" asChild>
                    <Link href={path}>
                        <ArrowLeft />
                        {project.name}
                    </Link>
                </Button>
                <header>
                    <ShieldCheck className="mb-4 size-6 text-brand" />
                    <h1 className="page-title">
                        {t('Operator controls', 'Controles do operador')}
                    </h1>
                    <p className="page-description mt-3">
                        {t(
                            'Confirmed MFA and recent password authentication required. These controls apply only to this authorized workspace. No official Core package is assumed.',
                            'Exige MFA confirmado e autenticação recente com senha. Estes controles se aplicam apenas a este workspace autorizado. Nenhum pacote oficial Core é presumido.',
                        )}
                    </p>
                </header>
                <Button asChild variant="outline">
                    <Link href={`${root}/integrations`}>
                        {t('API Integrations', 'Integrações de API')}
                    </Link>
                </Button>
                <Button asChild variant="outline">
                    <Link href={`${root}/core-rights`}>
                        {t(
                            'Installation / tenant Core rights',
                            'Direitos Core da instalação / tenant',
                        )}
                    </Link>
                </Button>
                <ProjectAdministration
                    path={path}
                    project={project}
                    members={members}
                    managers={managers}
                    pt={pt}
                />
                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t(
                            'Core · project application',
                            'Core · aplicação no projeto',
                        )}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Core requires a valid installation/tenant entitlement and an enabled workspace policy before project application. Existing project consent does not create a production license. Community is Core-free; telemetry is optional.',
                            'Core exige entitlement válido da instalação/tenant e política habilitada no workspace antes da aplicação no projeto. Consentimento de projeto existente não cria licença de produção. Community não inclui Core; telemetria é opcional.',
                        )}
                    </p>
                    {core && (
                        <p className="text-sm">
                            {core.version} ·{' '}
                            {core.activation === 'private_pilot'
                                ? t(
                                      'Legacy application · pending license',
                                      'Aplicação legada · licença pendente',
                                  )
                                : core.activation}{' '}
                            ·{' '}
                            {core.revoked_at
                                ? t('Revoked', 'Revogado')
                                : (core.expires_at ??
                                  t(
                                      'Revocable; no automatic expiry',
                                      'Revogável; sem vencimento automático',
                                  ))}
                            <br />
                            <code className="text-xs break-all">
                                {core.sha256}
                            </code>
                        </p>
                    )}
                    <Label htmlFor="private-package">
                        {t(
                            'Server package identifier',
                            'Identificador do pacote no servidor',
                        )}
                    </Label>
                    <Input
                        id="private-package"
                        value={packageId}
                        onChange={(e) => {
                            setPackageId(e.target.value);
                            setAcknowledged(false);
                        }}
                    />
                    {evaluationPackages.length > 0 && (
                        <div className="space-y-2">
                            <Label htmlFor="authorized-core-package">
                                {t(
                                    'Authorized evaluation package',
                                    'Pacote de avaliação autorizado',
                                )}
                            </Label>
                            <select
                                id="authorized-core-package"
                                className="w-full rounded-md border bg-background p-2 text-sm"
                                value={
                                    evaluationPackages.some(
                                        (p) => p.id === packageId,
                                    )
                                        ? packageId
                                        : ''
                                }
                                onChange={(e) => {
                                    setPackageId(e.target.value);
                                    setAcknowledged(false);
                                }}
                            >
                                <option value="">
                                    {t('Choose a package', 'Escolha um pacote')}
                                </option>
                                {evaluationPackages.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.id} · {p.version}
                                    </option>
                                ))}
                            </select>
                            {evaluationPackages
                                .filter((p) => p.id === packageId)
                                .map((p) => (
                                    <p
                                        key={p.id}
                                        className="text-xs break-all text-muted-foreground"
                                    >
                                        {p.bytes.toLocaleString(uiLocale)} bytes
                                        · SHA-256 {p.sha256}
                                    </p>
                                ))}
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Application creates a new binding. Historical runs keep their original package; Community projects remain unchanged.',
                                    'A aplicação cria um novo vínculo. Execuções históricas preservam o pacote original; projetos Community permanecem inalterados.',
                                )}
                            </p>
                        </div>
                    )}
                    <label className="flex gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={acknowledged}
                            onChange={(e) => setAcknowledged(e.target.checked)}
                        />
                        {t(
                            'I confirm activation of the original package for this project within its approved scope.',
                            'Confirmo a ativação do pacote original neste projeto, dentro do escopo autorizado.',
                        )}
                    </label>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            disabled={
                                busy ||
                                !acknowledged ||
                                !packageId ||
                                selectedEvaluation
                            }
                            variant={selectedEvaluation ? 'outline' : 'default'}
                            onClick={() =>
                                void perform(async () => {
                                    await api(`${path}/core`, {
                                        action: 'licensed',
                                        package_id: packageId,
                                        acknowledged,
                                    });
                                    router.reload({
                                        only: ['core', 'coreApplication'],
                                    });
                                })
                            }
                        >
                            {t(
                                'Apply licensed Core to project',
                                'Aplicar Core licenciado ao projeto',
                            )}
                        </Button>
                        {(!production || ownerEvaluationAvailable) && (
                            <Button
                                variant={
                                    selectedEvaluation ? 'default' : 'outline'
                                }
                                disabled={busy || !acknowledged || !packageId}
                                onClick={() =>
                                    void perform(async () => {
                                        await api(`${path}/core`, {
                                            action: 'evaluation',
                                            package_id: packageId,
                                            acknowledged,
                                        });
                                        router.reload({
                                            only: ['core', 'coreApplication'],
                                        });
                                    })
                                }
                            >
                                {t(
                                    'Apply authorized evaluation',
                                    'Aplicar avaliação autorizada',
                                )}
                            </Button>
                        )}
                        <Button
                            variant="outline"
                            disabled={busy || !core}
                            onClick={() =>
                                void perform(async () => {
                                    await api(`${path}/core`, {
                                        action: 'revoke',
                                    });
                                    router.reload({
                                        only: ['core', 'coreApplication'],
                                    });
                                })
                            }
                        >
                            {t('Revoke activation', 'Revogar ativação')}
                        </Button>
                        <Button
                            variant="ghost"
                            disabled={busy || !core}
                            onClick={() =>
                                void perform(async () => {
                                    await api(`${path}/core`, {
                                        action: 'community',
                                    });
                                    router.reload({
                                        only: ['core', 'coreApplication'],
                                    });
                                })
                            }
                        >
                            {t('Use Community', 'Usar Community')}
                        </Button>
                    </div>
                </section>
                <CoreApplicationNotice value={coreApplication} pt={pt} />
                <ContextDiagnostics
                    workspace={workspace}
                    project={project}
                    models={contextModels}
                    profileId={contextProfile}
                    conversations={contextConversations}
                    pt={pt}
                />
                <InstructionEditor
                    workspace={workspace}
                    project={project}
                    pt={pt}
                    onSaved={setContextProfile}
                />

                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t(
                            'Declarative packages and Skills',
                            'Pacotes declarativos e Skills',
                        )}
                    </h2>
                    <p className="text-xs leading-6 text-muted-foreground">
                        {t(
                            'Custom instructions and approved text references only. Add the returned immutable ID to packages or skills in a new profile. Core requires an owner-approved official package; it cannot be created by relabeling these controls.',
                            'Somente instruções personalizadas e referências de texto aprovadas. Adicione o ID imutável retornado a packages ou skills em um novo perfil. Core exige pacote oficial aprovado pelo proprietário; não pode ser criado renomeando estes controles.',
                        )}
                    </p>
                    <ul className="space-y-2 text-xs">
                        {packages.map((p) => (
                            <li key={p.id}>
                                {p.name} · {p.kind} · {p.version}
                                <code className="mt-1 block break-all text-muted-foreground">
                                    {p.id}
                                </code>
                            </li>
                        ))}
                    </ul>
                    <form
                        className="space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            void perform(async () => {
                                const result = await api<{ id: string }>(
                                    `${root}/packages`,
                                    {
                                        ...skill,
                                        references: skill.references
                                            ? skill.references.split('\n---\n')
                                            : [],
                                    },
                                );
                                setNotice(
                                    `${t('Approved immutable package', 'Pacote imutável aprovado')}: ${result.id}`,
                                );
                                router.reload({ only: ['packages'] });
                            });
                        }}
                    >
                        <div className="field-stack">
                            <Label htmlFor="skill-name">
                                {t(
                                    'Package/Skill name',
                                    'Nome do pacote/Skill',
                                )}
                            </Label>
                            <Input
                                id="skill-name"
                                required
                                maxLength={100}
                                value={skill.name}
                                onChange={(e) =>
                                    setSkill({ ...skill, name: e.target.value })
                                }
                            />
                        </div>
                        <div className="flex gap-3">
                            <select
                                aria-label={t('Package type', 'Tipo de pacote')}
                                className="h-11 rounded-lg border bg-background px-3"
                                value={skill.kind}
                                onChange={(e) =>
                                    setSkill({ ...skill, kind: e.target.value })
                                }
                            >
                                <option value="skill">Skill</option>
                                <option value="custom">
                                    {t(
                                        'Custom package',
                                        'Pacote personalizado',
                                    )}
                                </option>
                            </select>
                            <Input
                                aria-label={t(
                                    'Package version',
                                    'Versão do pacote',
                                )}
                                required
                                maxLength={40}
                                value={skill.version}
                                onChange={(e) =>
                                    setSkill({
                                        ...skill,
                                        version: e.target.value,
                                    })
                                }
                            />
                        </div>
                        <LongTextEditor
                            id="skill-instructions"
                            label={t(
                                'Approved instructions',
                                'Instruções aprovadas',
                            )}
                            value={skill.instructions}
                            onChange={(instructions) =>
                                setSkill({ ...skill, instructions })
                            }
                            pt={pt}
                        />
                        <LongTextEditor
                            id="skill-references"
                            label={t(
                                'Approved text references (optional; separate with a line containing ---)',
                                'Referências de texto aprovadas (opcional; separe com uma linha contendo ---)',
                            )}
                            value={skill.references}
                            onChange={(references) =>
                                setSkill({ ...skill, references })
                            }
                            pt={pt}
                        />
                        <Button variant="outline" disabled={busy}>
                            {t('Approve new version', 'Aprovar nova versão')}
                        </Button>
                    </form>
                </section>

                <section className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t(
                            'Uncertain outcome review',
                            'Revisão de resultado incerto',
                        )}
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Use actual provider/account evidence. This records a reviewed accounting resolution, does not replay the request or invent a missing response.',
                            'Use evidências reais do provedor/conta. Isto registra uma resolução contábil revisada, sem repetir a solicitação ou inventar resposta ausente.',
                        )}
                    </p>
                    <Label htmlFor="core-run-diagnostic">
                        {t(
                            'Core execution diagnostic · own authorized runs',
                            'Diagnóstico de execução Core · suas execuções autorizadas',
                        )}
                    </Label>
                    <select
                        id="core-run-diagnostic"
                        className="rounded-md border border-input bg-background p-2"
                        defaultValue=""
                        onChange={(e) => {
                            const id = e.target.value;
                            if (id)
                                void perform(async () => {
                                    const result = await api<
                                        Record<string, unknown>
                                    >(`${root}/runs/${id}/snapshot`);
                                    setSnapshot(
                                        JSON.stringify(result, null, 2),
                                    );
                                });
                        }}
                    >
                        <option value="">
                            {t('Select a run', 'Selecione uma execução')}
                        </option>
                        {diagnosticRuns.map((r) => (
                            <option key={r.id} value={r.id}>
                                {r.created_at} · {r.provider} · {r.state} ·{' '}
                                {r.id}
                            </option>
                        ))}
                    </select>
                    {unresolved.map((r) => (
                        <Button
                            variant="outline"
                            className="h-auto w-full flex-wrap py-3 text-xs break-all"
                            key={r.id}
                            onClick={() =>
                                void perform(async () => {
                                    const result = await api<
                                        Record<string, unknown>
                                    >(`${root}/runs/${r.id}/snapshot`);
                                    setResolution({
                                        ...resolution,
                                        run_id: r.id,
                                    });
                                    setSnapshot(
                                        JSON.stringify(result, null, 2),
                                    );
                                })
                            }
                        >
                            {r.id} · {r.error_code}
                        </Button>
                    ))}
                    {snapshot && (
                        <details>
                            <summary>
                                {t(
                                    'Sanitized execution diagnostic and attempts',
                                    'Diagnóstico sanitizado de execução e tentativas',
                                )}
                            </summary>
                            <pre className="mt-3 max-h-80 overflow-auto text-xs break-all whitespace-pre-wrap">
                                {snapshot}
                            </pre>
                        </details>
                    )}
                    {resolution.run_id && (
                        <form
                            className="space-y-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                void perform(async () => {
                                    await api(
                                        `${root}/runs/${resolution.run_id}/reconcile`,
                                        resolution,
                                    );
                                    setNotice(
                                        t(
                                            'Resolution recorded.',
                                            'Resolução registrada.',
                                        ),
                                    );
                                    router.reload({ only: ['unresolved'] });
                                });
                            }}
                        >
                            <Label htmlFor="attempt-id">
                                {t(
                                    'Attempt ID from snapshot',
                                    'ID da tentativa no snapshot',
                                )}
                            </Label>
                            <Input
                                id="attempt-id"
                                required
                                value={resolution.attempt_id}
                                onChange={(e) =>
                                    setResolution({
                                        ...resolution,
                                        attempt_id: e.target.value,
                                    })
                                }
                            />
                            <Label htmlFor="input-tokens">
                                {translateUi('Input tokens')}
                            </Label>
                            <Input
                                id="input-tokens"
                                type="number"
                                min={0}
                                required
                                value={resolution.input_tokens}
                                onChange={(e) =>
                                    setResolution({
                                        ...resolution,
                                        input_tokens: Number(e.target.value),
                                    })
                                }
                            />
                            <Label htmlFor="output-tokens">
                                {translateUi('Output tokens')}
                            </Label>
                            <Input
                                id="output-tokens"
                                type="number"
                                min={0}
                                required
                                value={resolution.output_tokens}
                                onChange={(e) =>
                                    setResolution({
                                        ...resolution,
                                        output_tokens: Number(e.target.value),
                                    })
                                }
                            />
                            <Label htmlFor="resolution-reason">
                                {t(
                                    'Safe evidence reference (no secrets)',
                                    'Referência segura da evidência (sem segredos)',
                                )}
                            </Label>
                            <Input
                                id="resolution-reason"
                                minLength={8}
                                maxLength={200}
                                required
                                value={resolution.reason}
                                onChange={(e) =>
                                    setResolution({
                                        ...resolution,
                                        reason: e.target.value,
                                    })
                                }
                            />
                            <Button variant="outline" disabled={busy}>
                                {t(
                                    'Record reviewed resolution',
                                    'Registrar resolução revisada',
                                )}
                            </Button>
                        </form>
                    )}
                </section>
                {error && (
                    <p
                        role="alert"
                        className="text-sm break-words text-destructive"
                    >
                        {error}
                    </p>
                )}
                {notice && (
                    <p role="status" className="status-message break-words">
                        {notice}
                    </p>
                )}
            </div>
        </PlatformLayout>
    );
}
