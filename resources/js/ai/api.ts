export class ApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public retryAfter: number = 0,
        public requestId: string | null = null,
    ) {
        super(message);
    }
}
export async function api<T>(
    url: string,
    data?: unknown,
    key?: string,
    signal?: AbortSignal,
): Promise<T> {
    const csrf =
        document.cookie
            .split('; ')
            .find((v) => v.startsWith('XSRF-TOKEN='))
            ?.slice(11) ?? '';
    const response = await fetch(url, {
        signal,
        method: data === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-XSRF-TOKEN': decodeURIComponent(csrf),
            ...(data instanceof FormData
                ? {}
                : { 'Content-Type': 'application/json' }),
            ...(key ? { 'Idempotency-Key': key } : {}),
        },
        body:
            data === undefined
                ? undefined
                : data instanceof FormData
                  ? data
                  : JSON.stringify(data),
    });
    const result = (await response.json().catch(() => ({}))) as {
        message?: string;
        errors?: Record<string, string[]>;
        request_id?: string;
    };
    if (!response.ok)
        throw new ApiError(
            Object.values(result.errors ?? {})
                .flat()
                .join(' ') ||
                result.message ||
                `HTTP ${response.status}`,
            response.status,
            Number(response.headers.get('Retry-After') ?? 0),
            result.request_id ?? null,
        );
    return result as T;
}
export type Workspace = { id: string; tenant_id: string };
export const base = (w: Workspace) =>
    `/tenants/${w.tenant_id}/workspaces/${w.id}`;

export function humanError(message: string, pt: boolean): string {
    if (message === 'chat_crm_requires_manual_routing')
        return pt
            ? 'Selecione um modelo para enviar com um registro do CRM.'
            : 'Select a model to send with a CRM record.';
    if (message.startsWith('spreadsheet_'))
        return pt
            ? 'A planilha não pôde ser aceita. Anexe ao Chat um CSV UTF-8, XLS ou XLSX genuíno, autorizado e sem criptografia. Fórmulas não são calculadas; limites e cobertura aparecem na preparação.'
            : 'The spreadsheet could not be accepted. Attach a genuine, authorized, unencrypted UTF-8 CSV, XLS or XLSX to Chat. Formulas are not calculated; preparation shows limits and coverage.';
    if (message.startsWith('chat_crm_'))
        return pt
            ? 'O registro do CRM ou o documento mudou ou está indisponível. Revise a seleção para continuar.'
            : 'The CRM record or document changed or is unavailable. Review your selection to continue.';

    if (
        message === 'knowledge_selection_unavailable' ||
        message === 'project_knowledge_disabled' ||
        message.startsWith('connector_source_') ||
        message === 'connector_authorization_required'
    )
        return pt
            ? 'Uma fonte selecionada não está disponível. Revise a seleção em Fontes e tente novamente.'
            : 'A selected source is unavailable. Review your selection in Sources and try again.';

    if (message === 'model_policy_changed')
        return pt
            ? 'A configuração ou as permissões deste modelo mudaram. Revise o modelo e a política com o administrador. Seu rascunho foi preservado; nada será reenviado automaticamente.'
            : 'This model’s configuration or permissions changed. Review the model and policy with an administrator. Your draft was preserved; nothing will be resent automatically.';
    if (/^(history_|context_engine_)/.test(message))
        return pt
            ? 'O histórico ou uma fonte usada anteriormente está indisponível ou mudou. Revise o acesso à fonte e o contexto do projeto antes de continuar. O histórico e seu rascunho foram preservados; nada será reenviado automaticamente.'
            : 'History or a previously used source is unavailable or changed. Review source access and project context before continuing. History and your draft were preserved; nothing will be resent automatically.';
    if (/^(skill_|legacy_skill_reference_context_)/.test(message))
        return pt
            ? 'Uma Skill exige modelo, ferramenta ou conector indisponível ou não autorizado, ou seu contexto mudou. Revise as Skills do projeto; permissões não serão ampliadas automaticamente e sua mensagem foi preservada.'
            : 'A Skill requires an unavailable or unauthorized model, tool or connector, or its context changed. Review the project Skills; permissions will not be expanded automatically and your message was preserved.';
    if (/^(project_context_|memory_)/.test(message))
        return pt
            ? 'O contexto factual ou a memória selecionada não está disponível ou mudou. Revise a versão, o escopo, a aprovação e o acesso à fonte em Configurar projeto ou Configurações → Memória. Seu texto foi preservado; nada será reenviado automaticamente.'
            : 'Selected factual context or memory is unavailable or changed. Review version, scope, approval and source access in Project configuration or Settings → Memory. Your text is preserved; nothing will be resent automatically.';
    if (message.startsWith('workspace_context_'))
        return pt
            ? 'O contexto herdado do workspace não está disponível ou foi alterado. Peça ao administrador/gerente para revisar a ativação, a versão e as seções autorizadas. Sua mensagem foi preservada; nada será reenviado automaticamente.'
            : 'Inherited workspace context is unavailable or changed. Ask an administrator/manager to review activation, version and authorized sections. Your message was preserved; nothing will be resent automatically.';
    if (
        /^(core_license_|core_workspace_|core_installation_|legacy_core_binding_pending_license|core_entitlement_or_workspace_policy_changed|evaluation_rights_|core_package_outside_license|core_production_package_unavailable)/.test(
            message,
        )
    )
        return pt
            ? 'Core indisponível para esta execução. Um administrador deve verificar o direito da instalação/tenant, a política do workspace e o pacote autorizado em Direitos Core.'
            : 'Core is unavailable for this execution. An administrator must verify installation/tenant rights, workspace policy and the authorized package in Core rights.';
    if (/^source_upload_transport_failed:\d+$/.test(message))
        return pt
            ? 'O servidor não recebeu o arquivo completo. Peça ao administrador para conferir o limite HTTP/PHP efetivo e o espaço temporário. Nenhuma geração foi iniciada; selecione o arquivo novamente após a correção.'
            : 'The server did not receive the complete file. Ask an administrator to check effective HTTP/PHP upload limits and temporary storage. No generation started; select the file again after correction.';
    const reviewedOutput = /^output_exceeds_reviewed_setting:(\d+)$/.exec(
        message,
    );
    if (reviewedOutput)
        return pt
            ? `O máximo exato deste modelo/endpoint não está publicado. Valores até ${Number(reviewedOutput[1]).toLocaleString()} foram revisados; valores maiores exigem verificação de capacidade.`
            : `This model/endpoint's exact maximum is unpublished. Settings up to ${Number(reviewedOutput[1]).toLocaleString()} are reviewed; larger values need capability verification.`;
    if (message === 'context_capability_unverified_discover_exact_model')
        return pt
            ? 'Atualize a descoberta da conta para verificar a janela deste modelo antes de aumentar o limite de contexto.'
            : 'Refresh account discovery to verify this model’s window before raising the context limit.';
    const contextMaximum = /^context_exceeds_verified_limit:(\d+)$/.exec(
        message,
    );
    if (contextMaximum) {
        const ceiling = Number(contextMaximum[1]).toLocaleString(
            pt ? 'pt-BR' : 'en',
        );
        return pt
            ? `O limite de contexto deste modelo é de ${ceiling} tokens. Ajuste o valor e salve novamente.`
            : `This model’s context limit is ${ceiling} tokens. Adjust the value and save again.`;
    }
    const outputMaximum = /^output_exceeds_verified_limit:(\d+)$/.exec(message);
    if (outputMaximum)
        return pt
            ? `O valor excede o máximo verificado de ${Number(outputMaximum[1]).toLocaleString()} tokens deste modelo/endpoint. Reduza o limite de resposta.`
            : `The value exceeds this model/endpoint's verified maximum of ${Number(outputMaximum[1]).toLocaleString()} tokens. Reduce the response limit.`;
    if (
        [
            'reasoning_setting_not_supported',
            'reasoning_capability_changed',
            'reasoning_budget_exceeds_output',
        ].includes(message)
    )
        return pt
            ? 'Este ajuste de raciocínio não é compatível com o modelo ou limite de saída atual. Selecione o padrão do modelo ou peça ao administrador para revisar os limites. O rascunho foi preservado.'
            : 'This reasoning setting is incompatible with the current model or output limit. Select model default or ask the administrator to review limits. Your draft was preserved.';
    const providerFailure =
        /^(?:openai|anthropic|gemini|xai|provider)_(authentication|billing|permission|quota|model_or_endpoint|parameters|upstream_unavailable|transport|model_configuration|discovery_response)_failed$/.exec(
            message,
        );
    if (providerFailure) {
        const hints: Record<string, [string, string]> = {
            authentication: [
                'The provider rejected authentication. Check the saved key type/expiry for this API; do not share it here.',
                'O provedor recusou a autenticação. Confira tipo/validade da chave salva para esta API; não a compartilhe aqui.',
            ],
            permission: [
                'The account/key lacks API permission or has incompatible restrictions. Review the provider project/service restrictions; they were not weakened automatically.',
                'A conta/chave não tem permissão para a API ou tem restrições incompatíveis. Confira projeto/serviço no provedor; nenhuma restrição foi removida automaticamente.',
            ],
            billing: [
                'The provider reports a billing requirement. Review the owner account; no purchase or billing change was made.',
                'O provedor informa uma exigência de faturamento. Confira a conta do proprietário; nenhuma compra ou mudança de cobrança foi feita.',
            ],
            quota: [
                'The provider reports quota/rate exhaustion. Check provider limits and Retry-After. Accepted/uncertain paid work is not automatically resent.',
                'O provedor informa esgotamento de cota/limite. Confira limites e Retry-After. Trabalho pago aceito/incerto não é reenviado automaticamente.',
            ],
            model_or_endpoint: [
                'The selected model or API endpoint is unavailable to this account. Discover models and check the exact supported API.',
                'O modelo ou endpoint não está disponível para esta conta. Descubra os modelos e confira a API exata suportada.',
            ],
            parameters: [
                'The provider rejected request parameters. Check model capabilities and reasoning/output settings; this is not automatically an invalid-key error.',
                'O provedor recusou parâmetros. Confira capacidades do modelo e controles de raciocínio/saída; isso não significa automaticamente chave inválida.',
            ],
            upstream_unavailable: [
                'The provider is unavailable. An uncertain generation keeps its accounting hold; check status before any new request.',
                'O provedor está indisponível. Uma geração incerta mantém a reserva contábil; confira o estado antes de nova solicitação.',
            ],
            transport: [
                'Connection to the provider failed. No automatic generation retry is made; accepted work may require reconciliation.',
                'A conexão ao provedor falhou. Não há repetição automática de geração; trabalho aceito pode exigir reconciliação.',
            ],
            model_configuration: [
                'Discovery succeeded but enabled models/limits are incompatible with this account. Review the configured model IDs and limits.',
                'A descoberta funcionou, mas modelos/limites habilitados são incompatíveis com a conta. Revise IDs e limites configurados.',
            ],
            discovery_response: [
                'The discovery response could not be validated. The saved key was retained. Check the selected provider/API; no generation was attempted.',
                'Não foi possível validar a resposta de descoberta. A chave salva foi preservada. Confira provedor/API; nenhuma geração foi tentada.',
            ],
        };
        return hints[providerFailure[1]][pt ? 1 : 0];
    }
    const messages: Record<string, [string, string]> = {
        request_failed: [
            'The application could not complete this request. Your draft is preserved. Check saved progress before submitting again and give the administrator the request reference; accepted work is never automatically retried.',
            'A aplicação não conseguiu concluir esta solicitação. Seu rascunho foi preservado. Confira o progresso salvo antes de enviar novamente e informe a referência ao administrador; trabalho aceito nunca é repetido automaticamente.',
        ],
        source_document_quota: [
            'This project reached its active source-document quota. Ask an administrator to review source capacity.',
            'Este projeto atingiu a cota de documentos-fonte ativos. Peça ao administrador para revisar a capacidade.',
        ],
        source_document_version_quota: [
            'This document reached its retained-version quota. Its existing versions are preserved.',
            'Este documento atingiu a cota de versões retidas. As versões existentes foram preservadas.',
        ],
        source_version_retention_quota: [
            'This project reached its total retained source-version quota. Ask an administrator to review capacity.',
            'Este projeto atingiu a cota total de versões-fonte retidas. Peça ao administrador para revisar a capacidade.',
        ],
        source_storage_quota: [
            'This project has insufficient private source storage. Ask an administrator to review storage capacity.',
            'O armazenamento privado de fontes deste projeto é insuficiente. Peça ao administrador para revisar a capacidade.',
        ],
        source_index_quota: [
            'Extraction could not be indexed within this project’s chunk quota. The original is preserved. Ask an administrator to review indexing capacity before retrying.',
            'A extração não pôde ser indexada na cota de trechos do projeto. O original foi preservado. Peça ao administrador para revisar a capacidade de indexação antes de tentar novamente.',
        ],
        voice_installation_required: [
            'Voice installation is pending. Ask an administrator to apply the voice migrations and start its services.',
            'A instalação de voz está pendente. Peça ao administrador para aplicar as migrações de voz e iniciar os serviços.',
        ],
        voice_not_configured: [
            'An administrator must enable dictation in API Integrations → Voice dictation and authorize its separate audio-seconds budget.',
            'Um administrador precisa habilitar o ditado em Integrações de API → Ditado por voz e autorizar seu orçamento separado em segundos de áudio.',
        ],
        voice_browser_unsupported: [
            'This browser cannot record supported microphone audio. Use a compatible browser on localhost or HTTPS.',
            'Este navegador não consegue gravar áudio compatível do microfone. Use um navegador compatível em localhost ou HTTPS.',
        ],
        voice_permission_denied: [
            'Microphone access was denied. Allow microphone access for localhost:8081 in the browser/site and macOS privacy settings, then try recording again. Your draft is intact.',
            'O acesso ao microfone foi negado. Permita o microfone para localhost:8081 no navegador/site e nas configurações de privacidade do macOS. Depois tente gravar novamente. Seu rascunho foi preservado.',
        ],
        voice_no_device: [
            'No microphone was found. Connect or select an input device.',
            'Nenhum microfone foi encontrado. Conecte ou selecione um dispositivo de entrada.',
        ],
        voice_device_busy: [
            'The microphone could not be opened. Check the selected device and other apps using it.',
            'Não foi possível abrir o microfone. Confira o dispositivo selecionado e outros aplicativos que o utilizam.',
        ],
        voice_recording_failed: [
            'Recording failed. Your draft is intact; no recording is automatically resent.',
            'A gravação falhou. Seu rascunho foi preservado; nenhuma gravação é reenviada automaticamente.',
        ],
        voice_no_speech: [
            'No speech or usable audio was found. Check your microphone and record again.',
            'Não foi encontrada fala ou áudio utilizável. Confira o microfone e grave novamente.',
        ],
        voice_audio_limit: [
            'Record between 0.2 and 120 seconds, up to 24,000,000 bytes. Nothing is silently trimmed.',
            'Grave entre 0,2 e 120 segundos, até 24.000.000 bytes. Nada é cortado silenciosamente.',
        ],
        voice_audio_format_or_duration: [
            'The recording format or duration could not be validated. Try a shorter recording in a supported browser. No provider request was made.',
            'Não foi possível validar o formato ou a duração da gravação. Tente uma gravação menor em um navegador compatível. Nenhuma chamada ao provedor foi feita.',
        ],
        voice_service_unavailable: [
            'The isolated audio validator or voice worker is unavailable. Ask the administrator to check the voice services.',
            'O validador isolado de áudio ou o worker de voz está indisponível. Peça ao administrador para conferir os serviços de voz.',
        ],
        voice_expired: [
            'The temporary dictation expired. Your existing draft is intact. Record again only after checking any uncertain paid outcome.',
            'O ditado temporário expirou. Seu rascunho existente foi preservado. Grave novamente somente após conferir um eventual resultado pago incerto.',
        ],
        voice_usage_unknown: [
            'The provider usage could not be confirmed. The reservation is retained; check status or ask the administrator to reconcile it. Do not resend blindly.',
            'Não foi possível confirmar o uso no provedor. A reserva foi mantida; confira o estado ou peça reconciliação ao administrador. Não reenvie sem conferir.',
        ],
        processing_not_configured: [
            'Transcription is not enabled. Ask an administrator to configure voice.',
            'A transcrição não está habilitada. Peça ao administrador para configurar voz.',
        ],
        processing_spending_authorization_required: [
            'Enabling voice requires explicit spending authorization and a positive audio-seconds budget.',
            'Habilitar voz exige autorização explícita de gasto e um orçamento positivo de segundos de áudio.',
        ],
        processing_budget_exhausted: [
            'Insufficient free transcription budget for the 121-second reservation. Ask the administrator to review usage and retained holds.',
            'O orçamento livre de transcrição não comporta a reserva de 121 segundos. Peça ao administrador para conferir uso e reservas retidas.',
        ],
        processing_limit_below_committed_usage: [
            'The new transcription limit cannot be below used and reserved seconds.',
            'O novo limite de transcrição não pode ser inferior aos segundos usados e reservados.',
        ],
        processing_configuration_changed: [
            'The transcription configuration or credential changed. The unsent operation was stopped; review configuration before a new recording.',
            'A configuração ou credencial de transcrição mudou. A operação não enviada foi interrompida; confira a configuração antes de outra gravação.',
        ],
        processing_outcome_unknown: [
            'The accepted transcription outcome is uncertain. Check status without resending audio. Its reservation stays held until reliable usage is known.',
            'O resultado da transcrição aceita é incerto. Confira o estado sem reenviar áudio. A reserva permanece retida até conhecer o uso confiável.',
        ],
        transcription_http_401: [
            'OpenAI rejected transcription authentication. Ask the administrator to review the saved key.',
            'A OpenAI recusou a autenticação da transcrição. Peça ao administrador para conferir a chave salva.',
        ],
        transcription_http_403: [
            'This provider account cannot use the configured transcription service.',
            'Esta conta do provedor não pode usar o serviço de transcrição configurado.',
        ],
        transcription_http_404: [
            'The configured transcription model is unavailable to this account.',
            'O modelo de transcrição configurado não está disponível para esta conta.',
        ],
        transcription_http_429: [
            'The provider declined transcription due to quota/rate limits. Nothing is automatically resent.',
            'O provedor recusou a transcrição por cota/limite. Nada é reenviado automaticamente.',
        ],
        conversation_scope_changed: [
            'The conversation list changed scope. Reload this list; no conversation was moved.',
            'O escopo da lista de conversas mudou. Recarregue esta lista; nenhuma conversa foi movida.',
        ],
        synthetic_acceptance_profile_requires_test_project: [
            'Synthetic acceptance directives belong in a dedicated test project. Remove those directives from this draft before activating it in Chat.',
            'Diretivas de aceite sintético pertencem a um projeto exclusivo de testes. Remova essas diretivas do rascunho antes de ativá-lo no Chat.',
        ],
        assistant_configuration_changed: [
            'Another manager changed the active instructions. Your draft is preserved. Reopen configuration, compare the current version and recover your local draft before saving.',
            'Outro responsável alterou as instruções ativas. Seu rascunho foi preservado. Reabra a configuração, compare a versão atual e recupere o rascunho local antes de salvar.',
        ],
        model_context_budget_exceeded: [
            'The complete instructions exceed the selected model’s configured context. Your draft is saved and the active configuration is unchanged. Reduce your project instructions or ask an administrator to review the model limit.',
            'As instruções completas excedem o contexto configurado do modelo selecionado. O rascunho está salvo e a configuração ativa foi preservada. Reduza as instruções do projeto ou peça ao administrador para revisar o limite do modelo.',
        ],

        provider_configuration_changed_reconnect: [
            'The integration changed during verification. Connect/discover again to verify the saved configuration.',
            'A integração mudou durante a verificação. Conecte/descubra novamente para verificar a configuração salva.',
        ],
        core_runtime_exceeds_model_context: [
            'The complete private runtime exceeds this model’s configured context. Ask an administrator to increase a supported context limit or use Community. Nothing was truncated or sent.',
            'O runtime privado completo excede o contexto configurado deste modelo. Peça ao administrador para aumentar um limite suportado ou use Community. Nada foi cortado ou enviado.',
        ],
        core_auto_configuration_required: [
            'Core Auto needs administrator configuration and verified Core Premium rights. Manual selection remains available.',
            'Core Auto precisa de configuração administrativa e direitos Core Premium verificados. A seleção manual continua disponível.',
        ],
        core_auto_core_required: [
            'Core Auto requires the assigned Core to be available.',
            'Core Auto exige que o Core vinculado esteja disponível.',
        ],
        core_auto_issuer_required: [
            'The Core Premium issuer has not been verified by the administrator.',
            'O emissor de Core Premium ainda não foi verificado pelo administrador.',
        ],
        core_auto_grant_invalid: [
            'Core Premium authorization is missing, expired or not valid for this account/project.',
            'A autorização Core Premium está ausente, expirada ou não é válida para esta conta/projeto.',
        ],
        core_auto_no_permitted_model: [
            'No permitted model fits the task, context and available allowance. Your draft is preserved. Ask an administrator to review the constraints or choose an allowed model manually.',
            'Nenhum modelo permitido atende à tarefa, ao contexto e ao saldo disponível. Seu rascunho foi preservado. Peça ao administrador para revisar os limites ou escolha um modelo permitido manualmente.',
        ],
        core_auto_policy_or_rights_changed: [
            'Core rights or routing policy changed. Nothing is automatically resent.',
            'Os direitos Core ou a política de seleção mudaram. Nada será reenviado automaticamente.',
        ],
        core_auto_decision_expired_or_changed: [
            'The proposal expired or the request/configuration changed. Review a new proposal before sending.',
            'A proposta expirou ou a solicitação/configuração mudou. Revise uma nova proposta antes de enviar.',
        ],
        core_auto_decision_invalid: [
            'The routing confirmation is invalid. Review a new proposal.',
            'A confirmação de seleção é inválida. Revise uma nova proposta.',
        ],
        core_auto_production_authorization_required: [
            'The current Core package is evaluation-only and is not authorized for production.',
            'O pacote Core atual é apenas de avaliação e não está autorizado para produção.',
        ],
        core_entitlement_unavailable: [
            'This project requires an active authorized Core. Ask an administrator to review the activation.',
            'Este projeto exige um Core ativo e autorizado. Peça ao administrador para revisar a ativação.',
        ],
        core_package_unavailable: [
            'The required private runtime package is unavailable on the server. Nothing was sent.',
            'O pacote privado exigido está indisponível no servidor. Nada foi enviado.',
        ],
        core_evaluation_not_permitted_in_production: [
            'Production requires the separate authorized private-pilot activation; a 30-day evaluation cannot bypass its scope.',
            'No servidor, use a ativação autorizada do piloto privado; a avaliação de 30 dias não pode contornar seu escopo.',
        ],
        core_pilot_authorization_required: [
            'Private-pilot Core activation requires the owner authorization installed by an administrator.',
            'A ativação Core no piloto exige a autorização do proprietário instalada pelo administrador.',
        ],
        core_pilot_authorization_integrity_failed: [
            'The private-pilot authorization changed. No provider request was sent.',
            'A autorização do piloto foi alterada. Nenhuma solicitação foi enviada ao provedor.',
        ],
        core_pilot_authorization_scope_invalid: [
            'This Core authorization does not permit this installation, project or user.',
            'Esta autorização Core não permite esta instalação, projeto ou usuário.',
        ],
        core_pilot_authorization_expired: [
            'The Core pilot authorization is expired or not yet valid.',
            'A autorização Core do piloto expirou ou ainda não é válida.',
        ],
        core_pilot_authorization_changed: [
            'Core authorization changed. An explicit new activation is required.',
            'A autorização Core mudou. Uma nova ativação explícita é necessária.',
        ],
        core_private_storage_unavailable: [
            'The private runtime storage is unavailable. Ask an administrator to check the read-only mount.',
            'O armazenamento do runtime privado está indisponível. Peça ao administrador para conferir o volume somente leitura.',
        ],
        core_package_integrity_failed: [
            'The private runtime checksum failed. Execution was blocked before calling the provider.',
            'A verificação de integridade do runtime privado falhou. A execução foi bloqueada antes de chamar o provedor.',
        ],
        core_binding_changed: [
            'The private runtime assignment changed. Start a new authorized request; no paid request will be retried automatically.',
            'A atribuição do runtime privado mudou. Inicie uma nova solicitação autorizada; nenhuma chamada paga será repetida automaticamente.',
        ],
        credit_accounting_review_required: [
            'Known provider usage is preserved, but credit accounting needs administrator review. Further paid steps were stopped; nothing is automatically resent.',
            'O uso conhecido do provedor foi preservado, mas a contabilização de créditos exige revisão administrativa. Etapas pagas seguintes foram interrompidas; nada é reenviado automaticamente.',
        ],
        credit_synthetic_rate_not_for_live_execution: [
            'A synthetic test rate cannot authorize a live credit debit. Ask the administrator to configure verified prices; nothing was sent.',
            'Uma tarifa sintética de teste não autoriza débito real de créditos. Peça ao administrador para configurar preços verificados; nada foi enviado.',
        ],
        credit_balance_insufficient: [
            'Available internal credits do not cover this bounded request. Your draft is preserved. Ask the administrator to review credits and retained holds; nothing will be resent automatically.',
            'Os créditos internos disponíveis não cobrem esta solicitação limitada. O rascunho foi preservado. Peça ao administrador para conferir créditos e reservas; nada será reenviado automaticamente.',
        ],
        credit_request_exceeds_policy_cap: [
            'The bounded credit reservation exceeds the administrator’s per-attempt policy. Nothing was sent.',
            'A reserva limitada de créditos excede a política administrativa por tentativa. Nada foi enviado.',
        ],
        credit_rate_missing_or_stale: [
            'Credit debit requires an effective rate for this exact model/API and currency. Ask the administrator to review pricing.',
            'O débito de créditos exige preço vigente para este modelo/API e moeda exatos. Peça ao administrador para revisar os preços.',
        ],
        credit_policy_not_effective: [
            'The configured credit policy is not currently effective. Ask the administrator to review its dates.',
            'A política de créditos configurada não está vigente. Peça ao administrador para revisar suas datas.',
        ],
        credit_pricing_expired_before_dispatch: [
            'Pricing expired before dispatch. Nothing was sent; review configuration before a new request.',
            'Os preços venceram antes do envio. Nada foi enviado; revise a configuração antes de nova solicitação.',
        ],
        credit_rate_components_missing: [
            'Configured prices do not cover the bounded request or its context tier. Ask the administrator to review the rate card.',
            'Os preços configurados não cobrem a solicitação limitada ou sua faixa de contexto. Peça ao administrador para revisar a tabela.',
        ],
        credit_native_tool_bound_unavailable: [
            'This credit-debit policy cannot safely reserve the native search fee for this provider. BYOK and the provider configuration are unchanged. Ask the administrator to review covered costs.',
            'Esta política de débito não consegue reservar com segurança a tarifa de busca nativa deste provedor. O BYOK e a configuração do provedor foram preservados. Peça ao administrador para revisar os custos cobertos.',
        ],
        provider_budget_exhausted: [
            'This request exceeds the provider allowance available to this workspace. Ask an administrator to review settled usage and active or uncertain reservations.',
            'Esta solicitação excede o saldo do provedor no workspace. Peça ao administrador para conferir o uso registrado e as reservas ativas ou incertas.',
        ],
        anthropic_http_429: [
            'Anthropic declined the request due to account limits. Check quota/billing before trying again.',
            'A Anthropic recusou a solicitação por limites da conta. Confira cota/faturamento antes de tentar novamente.',
        ],
        gemini_http_429: [
            'Gemini declined the request due to account limits. Check quota/billing before trying again.',
            'O Gemini recusou a solicitação por limites da conta. Confira cota/faturamento antes de tentar novamente.',
        ],
        gemini_search_and_functions_combination_unavailable: [
            'This Gemini adapter cannot combine native search and project tools in one request. Disable search or ask an administrator for a profile without project tools.',
            'Este adaptador Gemini não combina pesquisa nativa e ferramentas do projeto na mesma solicitação. Desative a pesquisa ou peça ao administrador um perfil sem ferramentas de projeto.',
        ],
        google_grounded_history_provider_switch_unavailable: [
            'This chat contains Google-grounded results with provider-specific reuse restrictions. Start a new chat to switch providers.',
            'Esta conversa contém resultados do Google com restrições de reutilização do provedor. Inicie outra conversa para trocar de provedor.',
        ],
        private_storage_unavailable: [
            'The private file could not be saved. Your draft is safe. Try the attachment again after the administrator checks storage.',
            'Não foi possível salvar o arquivo privado. Seu rascunho está salvo. Tente anexar novamente após o administrador conferir o armazenamento.',
        ],
        application_rate_limit: [
            'Too many requests. Wait a moment; your draft is safe. An accepted paid request will not be resent.',
            'Muitas solicitações. Aguarde um momento; seu rascunho está salvo. Uma solicitação paga aceita não será reenviada.',
        ],
        provider_http_429: [
            'OpenAI declined this request due to account limits. Check quota/billing with the administrator before trying again.',
            'A OpenAI recusou esta solicitação por limites da conta. Confira cota/faturamento com o administrador antes de tentar novamente.',
        ],
        document_exceeds_model_limit_split_or_increase_admin_limit: [
            'The complete document plus instructions, history and response allowance exceeds the configured model context. No generation was sent. Split the file or ask an administrator to select/configure a supported larger context. A new chat alone may not resolve it. Your attachment and draft are preserved.',
            'O documento completo, as instruções, o histórico e a reserva de resposta excedem o contexto configurado do modelo. Nenhuma geração foi enviada. Divida o arquivo ou peça ao administrador para selecionar/configurar um contexto maior suportado. Só iniciar outra conversa pode não resolver. Seu anexo e rascunho foram preservados.',
        ],
        document_assembly_limit_split_or_use_retrieval: [
            'The selected documents exceed the safe size for a single analysis on this installation. Nothing was sent to a provider. Split them into smaller parts. Preparation and originals are preserved; search excerpts do not establish a complete reading.',
            'Os documentos selecionados excedem o tamanho seguro para uma análise única nesta instalação. Nada foi enviado a um provedor. Divida-os em partes menores. A preparação e os originais foram preservados; trechos de busca não comprovam leitura completa.',
        ],
        document_input_count_exceeds_model_context: [
            'Input counting confirmed that the complete documents, instructions and history plus the response allowance exceed this model’s configured context. No generation started. Your question and files are preserved. Split the document or ask an administrator to review a supported larger context; nothing will be resent automatically.',
            'A contagem confirmou que os documentos completos, as instruções e o histórico, somados à reserva de resposta, excedem o contexto configurado deste modelo. Nenhuma geração começou. Sua pergunta e arquivos foram preservados. Divida o documento ou peça ao administrador para revisar um contexto maior suportado; nada será reenviado automaticamente.',
        ],
        document_extraction_incomplete_split_or_replace: [
            'Text extraction is incomplete. Complete analysis is unavailable. Check failed pages, replace them with clearer images or a text PDF, or split the file. OCR cannot recover every unreadable region.',
            'A extração de texto está incompleta. A análise completa está indisponível. Confira as páginas com falha, substitua por imagens mais nítidas ou PDF com texto, ou divida o arquivo. OCR não recupera toda região ilegível.',
        ],
        owner_evaluation_registrar_not_authorized: [
            'Only the owner identified in the host authorization may register this internal evaluation right. Workspace enablement and project application remain separate permissions.',
            'Somente o proprietário identificado na autorização do host pode registrar este direito de avaliação interna. Habilitar o workspace e aplicar no projeto continuam sendo permissões separadas.',
        ],
        owner_evaluation_proof_required: [
            'Private pilot evaluation requires a valid read-only owner authorization provisioned by the administrator. A project cannot create this right.',
            'A avaliação privada do piloto exige autorização válida e somente leitura do proprietário, provisionada pelo administrador. Um projeto não pode criar esse direito.',
        ],
        owner_evaluation_proof_integrity_failed: [
            'The pilot evaluation authorization failed its integrity check. New Core work is blocked; contact the administrator.',
            'A autorização de avaliação do piloto falhou na verificação de integridade. Novas execuções Core estão bloqueadas; contate o administrador.',
        ],
        owner_evaluation_expired_or_invalid_window: [
            'The pilot evaluation authorization expired or has an invalid validity window. Ask the administrator to review it.',
            'A autorização de avaliação do piloto expirou ou tem prazo inválido. Solicite revisão ao administrador.',
        ],
        owner_evaluation_scope_invalid: [
            'The pilot authorization does not cover this installation, tenant or origin. Core remains blocked.',
            'A autorização do piloto não abrange esta instalação, tenant ou origem. Core permanece bloqueado.',
        ],
        owner_evaluation_proof_changed: [
            'The pilot authorization changed. Register and apply the reviewed authorization explicitly; no automatic conversion occurs.',
            'A autorização do piloto mudou. Registre e aplique explicitamente a autorização revisada; não há conversão automática.',
        ],
        core_package_outside_evaluation: [
            'This exact Core package/version/fingerprint is outside the pilot evaluation authorization.',
            'Este pacote, versão ou fingerprint exato do Core está fora da autorização de avaliação do piloto.',
        ],
        ocr_incomplete: [
            'Text was retained, but image OCR is incomplete. Review page results and split or replace affected pages before full analysis.',
            'O texto foi preservado, mas o OCR de imagens está incompleto. Confira as páginas e divida ou substitua as afetadas antes da análise completa.',
        ],
        empty_document: [
            'Only blank pages were detected; no readable text is available.',
            'Somente páginas em branco foram detectadas; não há texto legível disponível.',
        ],
        unreadable_pages: [
            'Some pages have no readable text. Check page results and provide clearer copies.',
            'Algumas páginas não têm texto legível. Confira os resultados e forneça cópias mais nítidas.',
        ],
        attachments_not_ready: [
            'Wait for document preparation, or remove/replace a failed file before sending.',
            'Aguarde a preparação do documento ou remova/substitua um arquivo com falha antes de enviar.',
        ],
        unsupported_or_oversized_source: [
            'Use PDF, JPEG/PNG/WebP, UTF-8 text or Markdown within the effective limits shown in File limits.',
            'Use PDF, JPEG/PNG/WebP, texto UTF-8 ou Markdown dentro dos limites efetivos exibidos em Limites de arquivos.',
        ],
        invalid_image_or_dimension_limit: [
            'Use a valid JPEG, PNG or WebP up to 12 megapixels and 8,000 pixels per side.',
            'Use JPEG, PNG ou WebP válido com até 12 megapixels e 8.000 pixels por lado.',
        ],
        invalid_or_oversized_text: [
            'Use a UTF-8 text/Markdown file within the displayed file limits, without binary content.',
            'Use texto/Markdown UTF-8 dentro dos limites exibidos, sem conteúdo binário.',
        ],
        source_limit_20: [
            'This project has reached its 20 stored document versions. Choose another project or contact the administrator.',
            'Este projeto atingiu 20 versões de documentos armazenadas. Escolha outro projeto ou contate o administrador.',
        ],
        attachment_already_sent_retained_for_followup: [
            'This file was already supplied to a run and is retained for follow-up. Use a new chat to omit it.',
            'Este arquivo já foi enviado a uma execução e é mantido para perguntas seguintes. Use uma nova conversa para omiti-lo.',
        ],

        unknown_profile_setting: [
            'The profile contains an unknown setting. Use only the documented schema fields.',
            'O perfil contém uma configuração desconhecida. Use somente os campos documentados do esquema.',
        ],
        assigned_package_unavailable: [
            'An assigned package is unavailable or unapproved. Publication/execution is blocked.',
            'Um pacote atribuído está indisponível ou não aprovado. A publicação/execução está bloqueada.',
        ],
        provider_key_transport_format_invalid: [
            'Paste only the complete key value (10–4096 printable ASCII characters), without quotes, a Bearer prefix or embedded spaces/line breaks. Provider authentication is checked separately.',
            'Cole somente o valor completo da chave (10–4096 caracteres ASCII imprimíveis), sem aspas, prefixo Bearer ou espaços/quebras de linha internos. A autenticação no provedor é verificada separadamente.',
        ],
        conversation_in_trash: [
            'This conversation is in trash. Restore it from Conversation trash before sending. Nothing will be resent automatically.',
            'Esta conversa está na lixeira. Restaure na Lixeira de conversas antes de enviar. Nada será reenviado automaticamente.',
        ],
        publication_model_check_required: [
            'Configure and verify an enabled model before activating this draft. The draft remains saved.',
            'Configure e verifique um modelo habilitado antes de ativar este rascunho. O rascunho permanece salvo.',
        ],
        profile_context_incompatible_draft_preserved: [
            'This draft does not fit the selected model’s complete context budget. It remains saved and inactive. Check administrator context diagnostics and select/configure a compatible model explicitly.',
            'Este rascunho não cabe no orçamento de contexto integral do modelo escolhido. Ele permanece salvo e inativo. Confira o diagnóstico administrativo e selecione/configure explicitamente um modelo compatível.',
        ],
        instruction_draft_changed: [
            'Another tab changed the working draft. Preserve your text, compare the saved version or explicitly save your copy as a new version.',
            'Outra aba alterou o rascunho. Preserve seu texto, compare a versão salva ou salve explicitamente sua cópia como nova versão.',
        ],
        provider_not_ready: [
            'An operator must configure and verify the provider and authorize spending.',
            'Um operador deve configurar e verificar o provedor e autorizar gastos.',
        ],
        local_delivery_after_provider_receipt: [
            'The provider returned a usage receipt, but local delivery failed. Usage was recorded. Do not resend to recover this response; ask an administrator to review it.',
            'O provedor retornou recibo de uso, mas a entrega local falhou. O uso foi registrado. Não reenvie para recuperar esta resposta; peça revisão ao administrador.',
        ],
        provider_output_limit_reached: [
            'The model reached its response token limit. The partial answer was saved. Increase the response limit for future answers within the project policy.',
            'O modelo atingiu o limite de tokens da resposta. O texto parcial foi salvo. Aumente o limite de resposta para próximos envios dentro da política do projeto.',
        ],
        provider_output_incomplete: [
            'The provider ended this answer before completing it. The partial answer was saved. Check the response limit before sending a new request.',
            'O provedor encerrou esta resposta antes de concluí-la. O texto parcial foi salvo. Confira o limite de resposta antes de enviar uma nova solicitação.',
        ],
        provider_stream_limit: [
            'The response stream reached the platform time limit before the final receipt. Received text was saved.',
            'O streaming atingiu o prazo total da plataforma antes do recibo final. O texto recebido foi salvo.',
        ],
        provider_stream_resource_limit: [
            'The stream reached the platform’s event or byte limit before the final receipt. Received text was saved.',
            'O streaming atingiu o limite de eventos ou de tamanho da plataforma antes do recibo final. O texto recebido foi salvo.',
        ],
        response_storage_limit: [
            'The response reached the platform storage limit. Text saved before the limit has been preserved.',
            'A resposta atingiu o limite de armazenamento da plataforma. O texto salvo até o limite foi preservado.',
        ],
        anthropic_usage_unknown: [
            'The Claude stream ended without final usage. Received text was saved.',
            'O streaming do Claude terminou sem confirmar o uso final. O texto recebido foi salvo.',
        ],
        execution_interrupted: [
            'Execution interrupted before confirmation of the final provider receipt.',
            'Execução interrompida antes da confirmação do recibo final do provedor.',
        ],
        provider_connection_closed_before_receipt: [
            'The connection closed before the final provider receipt. Received text was preserved; usage remains uncertain. Ask an administrator to review it and do not resend.',
            'A conexão encerrou antes do recibo final do provedor. O texto recebido foi preservado; o uso continua incerto. Peça revisão administrativa e não reenvie.',
        ],
        provider_stream_read_timeout: [
            'Reading from the provider timed out before the final receipt. Received text was preserved; usage remains uncertain. Ask an administrator to review it and do not resend.',
            'A leitura do provedor excedeu o prazo antes do recibo final. O texto recebido foi preservado; o uso continua incerto. Peça revisão administrativa e não reenvie.',
        ],
        serialized_request_integrity_failed: [
            'Local integrity verification blocked this attempt before transport. No generation was sent in this attempt. Ask an administrator to review it; your message is preserved.',
            'A verificação local de integridade bloqueou esta tentativa antes do envio. Nenhuma geração foi enviada nesta tentativa. Peça revisão ao administrador; sua mensagem foi preservada.',
        ],
        benchmark_input_ceiling_exceeded: [
            'The counted input exceeds the isolated benchmark ceiling. No generation started. Review the test plan without truncating the Core or document.',
            'A entrada contada excede o teto do benchmark isolado. Nenhuma geração começou. Revise o plano sem truncar o Core ou documento.',
        ],
        input_count_unavailable: [
            'Input counting could not be confirmed. No generation started and your message is saved. Ask an administrator to review the count request before another attempt.',
            'Não foi possível confirmar a contagem da entrada. Nenhuma geração começou e sua mensagem está salva. Peça ao administrador para revisar a contagem antes de outra tentativa.',
        ],
        continuation_context_limit: [
            'The counted input plus the response limit exceeds the configured context. Reduce the response limit, shorten the conversation or ask an administrator to review context capacity. No new generation started.',
            'A entrada contada mais o limite de resposta excede o contexto configurado. Reduza a resposta, use uma conversa menor ou peça revisão da capacidade ao administrador. Nenhuma nova geração começou.',
        ],
        output_capability_unverified_discover_exact_model: [
            'The exact model/endpoint output maximum is not verified. Discover account capabilities before increasing it.',
            'O máximo de saída deste modelo/endpoint ainda não foi verificado. Descubra as capacidades da conta antes de aumentar.',
        ],
        response_limit_exceeds_configured_context: [
            'The response limit leaves no input space in the configured context. Reduce it or explicitly adjust context within model capabilities.',
            'O limite de resposta não deixa espaço para entrada no contexto configurado. Reduza-o ou ajuste explicitamente o contexto dentro das capacidades do modelo.',
        ],
        project_response_limit_exceeds_administrator_policy: [
            'The project response override exceeds the current administrator policy. Review it in Advanced configuration.',
            'O ajuste de resposta do projeto excede a política atual do administrador. Revise em Configuração avançada.',
        ],
        chat_response_limit_exceeds_administrator_policy: [
            'The chat response override exceeds administrator/project policy. Lower it in Reasoning settings.',
            'O ajuste de resposta do chat excede a política do administrador/projeto. Reduza em Configurar raciocínio.',
        ],
        provider_configuration_changed_reload: [
            'Configuration changed in another tab. Reload before saving; your selection was not silently replaced.',
            'A configuração mudou em outra aba. Atualize antes de salvar; sua seleção não foi substituída silenciosamente.',
        ],
        project_budget_exhausted: [
            'This request needs more than the project has available. Ask an administrator to review settled usage and active or uncertain reservations.',
            'Esta solicitação exige mais do que está disponível no projeto. Peça ao administrador para conferir o uso registrado e as reservas ativas ou incertas.',
        ],
        project_request_exceeds_allowance: [
            'The conservative reservation for this request exceeds the entire project allowance. Ask an administrator to review the model and project limits.',
            'A reserva conservadora desta solicitação excede todo o limite do projeto. Peça ao administrador para revisar os limites do modelo e do projeto.',
        ],
        context_limit_start_new_conversation_or_reduce_documents: [
            'The assembled context exceeds the configured admission limit. Ask an administrator to inspect instructions, response cap, history and sources. An empty chat may have the same restriction. Your draft is preserved; nothing is resent.',
            'O contexto montado excede o limite de admissão configurado. Peça ao administrador para conferir instruções, teto de resposta, histórico e fontes. Uma conversa vazia pode ter a mesma restrição. Seu rascunho foi preservado; nada será reenviado.',
        ],
        context_limit_review_configuration: [
            'The assembled context exceeds the configured admission limit. Ask an administrator to inspect instructions, response cap, history and sources. An empty chat may have the same restriction. Your draft is preserved; nothing is resent.',
            'O contexto montado excede o limite de admissão configurado. Peça ao administrador para conferir instruções, teto de resposta, histórico e fontes. Uma conversa vazia pode ter a mesma restrição. Seu rascunho foi preservado; nada será reenviado.',
        ],
        regulatory_no_relevant_sources: [
            'No relevant approved regulation was found. A source-backed conclusion could not be established.',
            'Nenhuma norma aprovada relevante foi encontrada. Não foi possível estabelecer uma conclusão fundamentada.',
        ],
        regulatory_sources_outdated_or_unavailable: [
            'Approved sources are outdated or unavailable. A source-backed conclusion could not be established.',
            'As fontes aprovadas estão desatualizadas ou indisponíveis. Não foi possível estabelecer uma conclusão fundamentada.',
        ],
        regulatory_conflicting_versions: [
            'Relevant approved versions conflict. A conclusion could not be established until the project administrator resolves the conflict.',
            'Versões aprovadas relevantes estão em conflito. A conclusão depende da revisão do conflito pela administração do projeto.',
        ],
        regulatory_context_budget_insufficient: [
            'The approved excerpts do not fit the model context. A source-backed conclusion could not be established.',
            'Os trechos aprovados não cabem no contexto do modelo. Não foi possível estabelecer uma conclusão fundamentada.',
        ],
        regulatory_history_sources_changed: [
            'The regulations used in this conversation changed or are no longer authorized. Start a new conversation after reviewing the current sources. Your history is preserved.',
            'As normas usadas nesta conversa mudaram ou perderam autorização. Revise as fontes atuais e inicie outra conversa. O histórico foi preservado.',
        ],
        regulatory_citation_unconfirmed: [
            'The model response did not reference an approved excerpt. A source-backed conclusion could not be established.',
            'A resposta do modelo não citou um trecho aprovado. Não foi possível estabelecer uma conclusão fundamentada.',
        ],
        regulatory_configuration_changed: [
            'Regulatory authorization or sources changed before dispatch. Review the published layer before submitting a new request.',
            'A autorização ou as fontes regulatórias mudaram antes do envio. Revise a camada publicada antes de enviar uma nova solicitação.',
        ],
        model_not_permitted: [
            'This model is not in the configured allowlist.',
            'Este modelo não está na lista configurada de modelos permitidos.',
        ],
        model_not_permitted_by_profile: [
            'This model is not permitted by the published project profile.',
            'Este modelo não é permitido pelo perfil publicado do projeto.',
        ],
        web_search_not_permitted: [
            'Web search is not permitted by this profile/model.',
            'A pesquisa na web não é permitida por este perfil/modelo.',
        ],
        model_tools_unsupported: [
            'The configured model does not support the profile tools.',
            'O modelo configurado não suporta as ferramentas do perfil.',
        ],
        conversation_has_active_run: [
            'This conversation already has active or unresolved work.',
            'Esta conversa já possui trabalho ativo ou pendente de reconciliação.',
        ],
        recent_authentication_required: [
            'Confirm your password again through the operator page.',
            'Confirme sua senha novamente pela página do operador.',
        ],
        invalid_json: [
            'Invalid JSON. Correct the syntax before saving.',
            'JSON inválido. Corrija a sintaxe antes de salvar.',
        ],
        Forbidden: [
            'You are not authorized to perform this operation.',
            'Você não tem autorização para realizar esta operação.',
        ],
    };
    return messages[message]?.[pt ? 1 : 0] ?? message;
}

/** Execution status copy is composed once; a receipt failure already includes recovery guidance. */
export function humanRunError(
    message: string,
    state: string,
    pt: boolean,
    translate?: (en: string, br?: string) => string,
): string {
    const detail = translate
        ? translate(humanError(message, false), humanError(message, true))
        : humanError(message, pt);
    if (
        state !== 'reconciling' ||
        [
            'provider_connection_closed_before_receipt',
            'provider_stream_read_timeout',
        ].includes(message)
    )
        return detail;
    return (
        detail +
        (translate
            ? translate(
                  ' Usage is uncertain. An administrator must review it; do not resend.',
                  ' O uso é incerto. Um administrador deve revisá-lo; não reenvie.',
              )
            : pt
              ? ' O uso é incerto. Um administrador deve revisá-lo; não reenvie.'
              : ' Usage is uncertain. An administrator must review it; do not resend.')
    );
}
