import { useT } from '@/platform/i18n';
import { ChevronDown, Info } from 'lucide-react';
export type CoreApplication = {
    state: string;
    binding_present: boolean;
    production_entitlement: boolean;
    new_core_executions_blocked: boolean;
    history_readable_subject_to_authorization: boolean;
    admin_action: string[];
};
export default function CoreApplicationNotice({
    value,
    placement = 'main',
}: {
    value?: CoreApplication;
    pt: boolean;
    placement?: 'main' | 'footer';
}) {
    const translateUi = useT();
    if (!value?.binding_present) return null;
    if (!value.new_core_executions_blocked && value.state !== 'evaluation_only')
        return null;
    if (placement === 'footer') {
        if (value.new_core_executions_blocked) return null;
        return (
            <details className="group mt-2 text-[11px] leading-4 text-muted-foreground">
                <summary className="mx-auto flex w-fit cursor-pointer list-none items-center gap-1.5 rounded-sm px-1 py-0.5 text-center focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring [&::-webkit-details-marker]:hidden">
                    <Info className="size-3 shrink-0" aria-hidden="true" />
                    {translateUi(
                        'Core applied for evaluation',
                        'Core aplicado para avaliação',
                    )}
                    <ChevronDown
                        className="size-3 shrink-0 transition-transform group-open:rotate-180 motion-reduce:transition-none"
                        aria-hidden="true"
                    />
                </summary>
                <div className="mx-auto mt-1 max-h-24 max-w-prose overflow-y-auto rounded-md border border-border bg-muted px-3 py-2">
                    <p>
                        {translateUi(
                            'Evaluation applied; not a commercial license. Inclusion and checks are verified per run.',
                            'Avaliação aplicada; não é licença comercial. A inclusão e os checks são verificados por execução.',
                        )}
                    </p>
                    <p>
                        {translateUi(
                            'Historical runs remain readable under existing permissions.',
                            'Execuções históricas continuam legíveis conforme as permissões existentes.',
                        )}
                    </p>
                </div>
            </details>
        );
    }
    // Informational evaluation status belongs below the composer. Admission
    // failures remain prominent and cannot be collapsed into the footer.
    if (!value.new_core_executions_blocked) return null;
    return (
        <div
            role="status"
            className="rounded-md border border-border bg-muted p-3 text-sm"
        >
            <strong>
                {value.new_core_executions_blocked
                    ? translateUi(
                          'Legacy/evaluation Core application binding present',
                          'Vínculo Core legado/de avaliação presente',
                      )
                    : translateUi(
                          'Core applied for evaluation',
                          'Core aplicado para avaliação',
                      )}
            </strong>
            <p>
                {value.new_core_executions_blocked
                    ? translateUi(
                          'No valid production entitlement. The binding is not a license.',
                          'Sem entitlement de produção válido. O vínculo não é uma licença.',
                      )
                    : translateUi(
                          'Valid evaluation right; no commercial production license granted.',
                          'Direito de avaliação válido; não concede licença comercial.',
                      )}
            </p>
            <p>
                {value.new_core_executions_blocked
                    ? translateUi(
                          'New Core executions blocked.',
                          'Novas execuções Core bloqueadas.',
                      )
                    : translateUi(
                          'Evaluation applied; not a commercial license. Inclusion and checks are verified per run.',
                          'Avaliação aplicada; não é licença comercial. A inclusão e os checks são verificados por execução.',
                      )}
            </p>
            <p>
                {translateUi(
                    'Historical runs remain readable under existing permissions.',
                    'Execuções históricas continuam legíveis conforme as permissões existentes.',
                )}
            </p>
            {value.new_core_executions_blocked && (
                <p>
                    {translateUi(
                        'Admin action: register valid Core rights (a license or explicitly authorized evaluation), enable the workspace and apply them to the project, or switch manually to Community. There is no automatic downgrade.',
                        'Ação administrativa: registrar direito Core válido (licença ou avaliação explicitamente autorizada), habilitar o workspace e aplicar ao projeto, ou escolher Community manualmente. Não há downgrade automático.',
                    )}
                </p>
            )}
        </div>
    );
}
