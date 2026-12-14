import CorePremiumRequest from '@/ai/core-premium-request';
import { useT } from '@/platform/i18n';
import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { api, base, humanError, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import PlatformLayout from '@/platform/layout';

type Right = {
    id: string;
    kind: string;
    available_for_workspace: boolean;
    expires_at: string | null;
    revoked_at: string | null;
};
export default function CoreRights({
    workspace,
    rights,
    production,
    canRequestPremium,
}: {
    workspace: Workspace;
    rights: {
        effective_workspace_enabled: boolean;
        rights: Right[];
        audit?: {
            actor_id: number;
            action: string;
            object_id: string;
            entitlement_id: string;
            created_at: string;
        }[];
        owner_evaluation_offer?: {
            available: boolean;
            expires_at?: string | null;
            commercial_license: false;
        };
        workspace_policy: {
            id: string;
            entitlement_id: string;
            enabled: boolean;
            version: number;
        } | null;
    };
    production: boolean;
    canRequestPremium: boolean;
}) {
    const translateUi = useT();
    const t = translateUi;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function act(action: string, id?: string, enabled?: boolean) {
        setBusy(true);
        setError('');
        try {
            await api(`${base(workspace)}/core-rights`, {
                action,
                entitlement_id: id,
                enabled,
            });
            router.reload({ only: ['rights'] });
        } catch (e) {
            setError(
                translateUi(
                    humanError(
                        e instanceof Error ? e.message : String(e),
                        false,
                    ),
                    humanError(
                        e instanceof Error ? e.message : String(e),
                        true,
                    ),
                ),
            );
        } finally {
            setBusy(false);
        }
    }
    return (
        <PlatformLayout>
            <Head
                title={t(
                    'Core rights and workspace policy',
                    'Direitos Core e política do workspace',
                )}
            />
            <main className="page-shell mx-auto max-w-3xl space-y-5">
                <h1 className="page-title">
                    {t(
                        'Core rights and workspace policy',
                        'Direitos Core e política do workspace',
                    )}
                </h1>
                <p>
                    {t(
                        'A valid tenant license grants Core rights. The workspace policy enables use and the project applies the enabled right. Core Auto is part of Premium. Telemetry is optional.',
                        'Uma licença válida do tenant concede os direitos Core. A política do workspace habilita o uso e o projeto aplica esse direito. Core Auto integra o Premium. A telemetria é opcional.',
                    )}
                </p>
                {error && <p role="alert">{error}</p>}
                {canRequestPremium &&
                    !rights.rights.some(
                        (r) =>
                            r.kind === 'licensed' && r.available_for_workspace,
                    ) && (
                        <CorePremiumRequest
                            key={workspace.id}
                            workspace={workspace}
                        />
                    )}
                <section className="surface space-y-3 p-4 [&_button]:h-auto [&_button]:max-w-full [&_button]:py-2 [&_button]:text-left [&_button]:whitespace-normal">
                    <h2>
                        {t(
                            'Installation / tenant rights',
                            'Direitos da instalação / tenant',
                        )}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Import only an authorized issuer-signed license provisioned privately on the host. Do not paste secrets or Core source. Project consent and plan assignment cannot create a license.',
                            'Importe somente licença assinada por emissor autorizado, provisionada privadamente no host. Não cole segredos nem fonte Core. Consentimento de projeto e atribuição de plano não criam licença.',
                        )}
                    </p>
                    <Button
                        disabled={busy}
                        onClick={() => void act('import_from_host')}
                    >
                        {t(
                            'Verify and register host license',
                            'Verificar e registrar licença do host',
                        )}
                    </Button>
                    {rights.owner_evaluation_offer?.available && (
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => void act('owner_evaluation')}
                        >
                            {t(
                                'Verify and register owner/internal evaluation',
                                'Verificar e registrar avaliação interna do proprietário',
                            )}
                        </Button>
                    )}
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Owner/internal evaluation requires a separately provisioned authorization. It can be indefinite, is explicitly revocable, is not a customer commercial license and does not authorize Auto.',
                            'A avaliação interna do proprietário exige autorização separada, provisionada no host. Pode ser sem vencimento, é revogável, não é licença comercial para clientes nem autoriza Auto.',
                        )}
                    </p>
                    {!production && (
                        <Button
                            variant="outline"
                            disabled={busy}
                            onClick={() => void act('evaluation')}
                        >
                            {t(
                                'Register non-production evaluation rights',
                                'Registrar direito de avaliação fora de produção',
                            )}
                        </Button>
                    )}
                    {!rights.rights.length && (
                        <p>
                            {t(
                                'No Core entitlement registered',
                                'Nenhuma licença Core registrada',
                            )}
                        </p>
                    )}
                    {rights.rights.map((r) => (
                        <article
                            key={r.id}
                            className="space-y-2 border-t border-border pt-3"
                        >
                            <p>
                                {r.kind === 'owner_internal_evaluation'
                                    ? t(
                                          'Owner/internal evaluation · no commercial customer license',
                                          'Avaliação interna do proprietário · sem licença comercial para clientes',
                                      )
                                    : r.kind === 'evaluation'
                                      ? t(
                                            'Evaluation only · not a commercial production license',
                                            'Somente avaliação · não é licença comercial de produção',
                                        )
                                      : t(
                                            'Registered Core license',
                                            'Licença Core registrada',
                                        )}{' '}
                                ·{' '}
                                {r.available_for_workspace
                                    ? t(
                                          'Valid in this workspace',
                                          'Válida neste workspace',
                                      )
                                    : t(
                                          'Unavailable, expired, revoked or out of scope',
                                          'Indisponível, expirada, revogada ou fora do escopo',
                                      )}
                            </p>
                            <p className="text-xs">
                                {r.id} ·{' '}
                                {r.expires_at ??
                                    t(
                                        'No expiry · revocable',
                                        'Sem vencimento · revogável',
                                    )}
                            </p>
                            <Button
                                variant="outline"
                                disabled={busy || !r.available_for_workspace}
                                onClick={() =>
                                    void act('workspace', r.id, true)
                                }
                            >
                                {t(
                                    'Enable for this workspace',
                                    'Habilitar neste workspace',
                                )}
                            </Button>
                            <Button
                                variant="ghost"
                                disabled={busy || !!r.revoked_at}
                                onClick={() => void act('revoke', r.id)}
                            >
                                {t(
                                    'Revoke tenant right',
                                    'Revogar direito do tenant',
                                )}
                            </Button>
                        </article>
                    ))}
                </section>
                <section className="surface space-y-3 p-4">
                    <h2>{t('Workspace policy', 'Política do workspace')}</h2>
                    <p>
                        {rights.effective_workspace_enabled
                            ? t(
                                  'Core enabled for this workspace · project application still required',
                                  'Core habilitado para este workspace · exige aplicação no projeto',
                              )
                            : t(
                                  'Core not enabled for this workspace',
                                  'Core não habilitado neste workspace',
                              )}
                    </p>
                    {rights.workspace_policy && (
                        <Button
                            variant="outline"
                            disabled={busy || !rights.workspace_policy.enabled}
                            onClick={() =>
                                void act(
                                    'workspace',
                                    rights.workspace_policy!.entitlement_id,
                                    false,
                                )
                            }
                        >
                            {t(
                                'Disable Core in workspace',
                                'Desabilitar Core no workspace',
                            )}
                        </Button>
                    )}
                </section>
                {!!rights.audit?.length && (
                    <details className="surface p-4">
                        <summary className="cursor-pointer">
                            {t(
                                'Rights audit · recent actions',
                                'Auditoria de direitos · ações recentes',
                            )}
                        </summary>
                        <ul className="mt-3 space-y-2 text-xs">
                            {rights.audit.map((event, index) => (
                                <li
                                    key={`${event.object_id}-${event.action}-${index}`}
                                >
                                    {event.created_at} · {t('User', 'Usuário')}{' '}
                                    {event.actor_id} ·{' '}
                                    {(
                                        {
                                            'owner_evaluation.registered': t(
                                                'Owner/internal evaluation registered',
                                                'Avaliação interna registrada',
                                            ),
                                            'workspace.enabled': t(
                                                'Workspace enabled',
                                                'Workspace habilitado',
                                            ),
                                            'workspace.disabled': t(
                                                'Workspace disabled',
                                                'Workspace desabilitado',
                                            ),
                                            'project.applied': t(
                                                'Applied to project',
                                                'Aplicação no projeto',
                                            ),
                                            'entitlement.revoked': t(
                                                'Right revoked',
                                                'Direito revogado',
                                            ),
                                        } as Record<string, string>
                                    )[event.action] ?? event.action}
                                </li>
                            ))}
                        </ul>
                    </details>
                )}
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Sector execution is unavailable until the reviewed subordinate runtime contract is implemented. No sector can replace Core Root. A saved binding is not proof of inclusion or governance checks.',
                        'Execução setorial indisponível até implementação do contrato subordinado revisado. Nenhum setor pode substituir Core Root. Vínculo salvo não comprova inclusão nem execução de checks.',
                    )}
                </p>
            </main>
        </PlatformLayout>
    );
}
