import {
    catalogText,
    intlLocale,
    replaceVariables,
    type CatalogData,
} from '@/lib/locale-catalog';
import { UiLocalizationContext } from './ui-localization';
import { useCallback, useContext } from 'react';
import shippedLanguages from '../../../lang/catalogs/packs.json';
const pt: Record<string, string> = {
    'Invitation was already accepted. Change project participation instead.':
        'O convite já foi aceito. Altere a participação no projeto para ajustar o acesso.',
    Participant: 'Participante',
    'Project manager': 'Gestor do projeto',
    'Project role': 'Função no projeto',
    'Direct participation': 'Participação direta',
    'Explicit workspace sharing': 'Compartilhamento explícito com o workspace',
    'Workspace or tenant administration':
        'Administração do workspace ou tenant',
    'Revoke direct participation': 'Revogar participação direta',
    'Allow full workspace members to participate in this project':
        'Permitir a participação de membros com acesso geral ao workspace neste projeto',
    'Revoke invitation': 'Revogar convite',
    'Create team': 'Criar equipe',
    'Team name': 'Nome da equipe',
    'Rename team': 'Renomear equipe',
    'Deactivate team': 'Desativar equipe',
    'Activate team': 'Ativar equipe',
    'Remove from team': 'Remover da equipe',
    'Add member': 'Adicionar membro',
    Person: 'Pessoa',
    'Remove project grant': 'Retirar concessão ao projeto',
    'Assign project': 'Vincular projeto',
    Project: 'Projeto',
    Workspaces: 'Workspaces',
    'Create workspace': 'Criar workspace',
    'Workspace name': 'Nome do workspace',
    'Rename workspace': 'Renomear workspace',
    'Authorized tenant': 'Tenant autorizado',
    'Workspace association scope': 'Escopo da associação ao workspace',
    'Keep current scope': 'Manter escopo atual',
    'Project-only association': 'Associação restrita a projetos',
    'Workspace browsing': 'Navegação no workspace',
    'Project teams': 'Equipes de projetos',
    'Participation changed in another session. Reload and review the current grants before saving.':
        'A participação mudou em outra sessão. Recarregue e revise as concessões atuais antes de salvar.',
    'Workspace administrators require full workspace association.':
        'Administradores de workspace precisam de associação com acesso geral ao workspace.',
    'Workspace invitation': 'Convite para workspace',
    'Project invitation': 'Convite para projeto',
    'You have been invited to a project. This does not grant access to other projects or workspace administration. This link expires in :hours hours.':
        'Você recebeu um convite para um projeto. Isso não concede acesso a outros projetos nem à administração do workspace. O link vence em :hours horas.',
    'Workspace created. Configure its integrations and policies separately.':
        'Workspace criado. Configure suas integrações e políticas separadamente.',
    'Invitation sent': 'Convite enviado',
    'Invitation declined': 'Convite recusado',
    'above.': 'acima.',
    breadcrumb: 'Caminho de navegação',
    'colleague@example.com': 'colega@exemplo.com',
    Dashboard: 'Painel',
    'Each recovery code can be used once to access your account and will be removed after use. If you need more, click':
        'Cada código de recuperação permite um acesso e será removido após o uso. Se precisar de mais códigos, clique em',
    'email@example.com': 'email@exemplo.com',
    'Full name': 'Nome completo',
    'Input tokens': 'Tokens de entrada',
    'Loading recovery codes': 'Carregando códigos de recuperação',
    More: 'Mais',
    'Navigation menu': 'Menu de navegação',
    'Output tokens': 'Tokens de saída',
    Pagination: 'Paginação',
    Platform: 'Plataforma',
    'Recovery codes': 'Códigos de recuperação',
    Status: 'Estado',
    'Toggle sidebar': 'Alternar barra lateral',
    'you@example.com': 'voce@exemplo.com',
    'Your email address is unverified.':
        'Seu endereço de e-mail ainda não foi verificado.',
    'This recording exceeds the configured upload limit. Choose a smaller recording; no provider request was sent.':
        'Esta gravação excede o limite de envio configurado. Escolha uma gravação menor; nenhuma solicitação foi enviada ao provedor.',
    'Recording preparation has not reported a recent heartbeat. Ask an administrator to check the transcription worker. Nothing was sent automatically.':
        'A preparação de gravações não informou atividade recente. Peça ao administrador para verificar o processador de transcrições. Nada foi enviado automaticamente.',
    Documents: 'Documentos',
    'Working…': 'Processando…',
    'The provider receipt reports less audio than the supplied segment. Its known usage is recorded, but coverage requires review; later segments were not sent.':
        'O recibo do provedor informa menos áudio que o trecho fornecido. O uso conhecido foi registrado, mas a cobertura requer revisão; os próximos trechos não foram enviados.',
    'The transcription provider rejected the request. Ask an administrator to review the supported audio and language settings. No automatic retry.':
        'O provedor de transcrição recusou a solicitação. Peça ao administrador para revisar os formatos e idiomas aceitos. Não há repetição automática.',
    'The transcription provider did not authorize this request. Ask an administrator to review the saved connection.':
        'O provedor de transcrição não autorizou esta solicitação. Peça ao administrador para revisar a conexão salva.',
    'The configured transcription model or endpoint was not available to this account. Ask an administrator to review it.':
        'O modelo ou endpoint de transcrição configurado não estava disponível para esta conta. Peça ao administrador para revisar.',
    'The provider rejected the audio size. Review the prepared segment limits with an administrator.':
        'O provedor recusou o tamanho do áudio. Revise os limites dos trechos preparados com o administrador.',
    'The provider rejected the audio or language parameters. Ask an administrator to review the configuration.':
        'O provedor recusou os parâmetros de áudio ou idioma. Peça ao administrador para revisar a configuração.',
    'The provider limited this request. Review account capacity before an explicit new action; nothing is retried automatically.':
        'O provedor limitou esta solicitação. Revise a capacidade da conta antes de outra ação explícita; nada é repetido automaticamente.',
    'The provider response did not establish a reliable outcome. Keep the reservation for review and do not resend.':
        'A resposta do provedor não estabeleceu um resultado confiável. Mantenha a reserva para revisão e não reenvie.',
    'The provider returned an invalid transcript. Any known usage was preserved for accounting; do not automatically resend.':
        'O provedor retornou uma transcrição inválida. O uso conhecido foi preservado para contabilização; não reenvie automaticamente.',
    'No transcript is available for this operation.':
        'Não há transcrição disponível para esta operação.',
    'The transcription was stopped before this segment was sent.':
        'A transcrição foi interrompida antes do envio deste trecho.',

    'Available until': 'Disponível até',
    'Detected languages': 'Idiomas detectados',
    'Audio transcription': 'Transcrição de áudio',
    'Transcribe uploaded recordings in their original language. This is separate from microphone dictation and does not generate summaries, minutes or external actions.':
        'Transcreva arquivos de áudio no idioma original. Esse fluxo é separado do ditado por microfone e não gera resumos, atas ou ações externas.',
    'Maximum audio duration': 'Duração máxima do áudio',
    'Maximum file size': 'Tamanho máximo do arquivo',
    minutes: 'minutos',
    bytes: 'bytes',
    days: 'dias',
    'audio seconds': 'segundos de áudio',
    'A full local decode prepares up to six ordered segments, with five seconds of overlap at boundaries. Audio spans are not word timestamps or proof that every word was recognized. Review names, numbers and boundaries.':
        'A decodificação local completa prepara até seis trechos ordenados, com cinco segundos de sobreposição nas bordas. Os intervalos são do áudio, não de palavras, e não comprovam que todas as palavras foram reconhecidas. Revise nomes, números e bordas.',
    'Prepare a recording': 'Preparar uma gravação',
    'Preparation stays local and makes no provider request. Start transcription explicitly after reviewing the prepared recording. Originals and unsaved transcripts expire after the retention period; save a private document to retain reviewed work.':
        'A preparação é local e não envia nada ao provedor. Inicie a transcrição explicitamente após conferir a gravação preparada. Originais e transcrições não salvas expiram após o período de retenção; salve um documento privado para preservar o trabalho revisado.',
    'Audio file': 'Arquivo de áudio',
    'Source language': 'Idioma de origem',
    'Automatic detection': 'Detecção automática',
    'Preparing…': 'Preparando…',
    'Upload and prepare audio': 'Enviar e preparar áudio',
    'Recording status': 'Estado da gravação',
    'Refresh saved status': 'Atualizar estado salvo',
    'Cancel transcription': 'Cancelar transcrição',
    'Required reservation, including overlap and rounding':
        'Reserva necessária, incluindo sobreposição e arredondamento',
    'Available workspace allowance': 'Saldo disponível no workspace',
    'Each segment is processed sequentially through the configured provider. A failed or uncertain segment stops later requests. No automatic paid retry. Cancellation cannot guarantee immediate provider stop or zero charges.':
        'Os trechos são processados em sequência no provedor configurado. Falha ou resultado incerto interrompe os próximos envios. Não há repetição paga automática. Cancelar não garante parada imediata do provedor nem custo zero.',
    'I authorize sending this recording to the configured OpenAI transcription provider within the available spending policy.':
        'Autorizo enviar esta gravação ao provedor de transcrição OpenAI configurado, dentro da política de gastos disponível.',
    'Start transcription': 'Iniciar transcrição',
    Segment: 'Trecho',
    'Source audio span': 'Intervalo no áudio de origem',
    'Reported usage': 'Uso informado',
    Unresolved: 'Não resolvido',
    'Not reported': 'Não informado',
    'This transcript is partial or has an uncertain processing outcome. Available text is preserved; do not treat it as a complete verified meeting record.':
        'Esta transcrição está parcial ou tem resultado de processamento incerto. O texto disponível foi preservado; não o trate como registro integral verificado da reunião.',
    'Machine transcript': 'Transcrição automática',
    'Transcript copied.': 'Transcrição copiada.',
    'Copy transcript': 'Copiar transcrição',
    'Download TXT': 'Baixar TXT',
    'Open saved document': 'Abrir documento salvo',
    'Document title': 'Título do documento',
    'Save private transcript': 'Salvar transcrição privada',
    'Your recordings in this project': 'Suas gravações neste projeto',
    'No recordings yet.': 'Nenhuma gravação ainda.',
    'Saved as a private document. Knowledge and memory were not changed.':
        'Salvo como documento privado. Conhecimento e memória não foram alterados.',
    'The request could not be confirmed. Refresh the saved status; no provider request is automatically repeated.':
        'Não foi possível confirmar a solicitação. Atualize o estado salvo; nenhuma solicitação ao provedor é repetida automaticamente.',
    'Status refresh failed. Your recording remains on the server; refresh its saved status without resubmitting.':
        'Não foi possível atualizar o estado. A gravação permanece no servidor; consulte o estado salvo sem reenviar.',
    'Ready — not yet sent': 'Preparado — ainda não enviado',
    'Local audio preparation': 'Preparação local do áudio',
    'Transcription in progress': 'Transcrição em andamento',
    'Waiting for the provider receipt': 'Aguardando recibo do provedor',
    'Transcription received': 'Transcrição recebida',
    'Partial transcription': 'Transcrição parcial',
    'Processing failed': 'Falha de processamento',
    'Outcome uncertain — administrator review required':
        'Resultado incerto — requer revisão administrativa',
    'Stop requested': 'Parada solicitada',
    Stopped: 'Interrompido',
    'Retention expired': 'Retenção expirada',
    'Recording transcription is disabled. Ask an administrator to configure its separate spending policy in API Integrations.':
        'A transcrição de arquivos está desabilitada. Peça ao administrador para configurar sua política de gastos separada em Integrações de API.',
    'The offline audio processor or transcription worker is unavailable. Your draft is preserved; try preparation when the service is ready.':
        'O processador local de áudio ou o worker de transcrição está indisponível. Seu rascunho foi preservado; tente preparar quando o serviço estiver pronto.',
    'Use a supported audio file of at most 200,000,000 bytes. A recording must decode completely within 60 minutes.':
        'Use um formato de áudio aceito com até 200.000.000 bytes. A gravação deve ser completamente decodificada dentro de 60 minutos.',
    'The audio could not be fully decoded within the supported format and 60-minute limit. Convert it to an audio-only supported format or split it; no provider request was sent.':
        'Não foi possível decodificar todo o áudio em um formato aceito e dentro do limite de 60 minutos. Converta para um formato aceito apenas de áudio ou divida a gravação; nada foi enviado ao provedor.',
    'Choose automatic detection or a language offered for this transcription model. No translation is performed.':
        'Escolha detecção automática ou um idioma oferecido para este modelo de transcrição. Não é feita tradução.',
    'The prepared recording is unavailable or expired. Check its status; no automatic provider retry.':
        'A gravação preparada está indisponível ou expirou. Confira seu estado; não há repetição automática ao provedor.',
    'Audio integrity or coverage validation failed before dispatch. Ask an administrator to review the recording.':
        'A verificação de integridade ou cobertura do áudio falhou antes do envio. Peça ao administrador para revisar a gravação.',
    'This recording scope has reached its private storage limit. Wait for retention cleanup or ask an administrator to review capacity.':
        'Este escopo de gravação atingiu seu limite de armazenamento privado. Aguarde a limpeza por retenção ou peça ao administrador para revisar a capacidade.',
    'The source has no detectable audio signal. Check the recording before transcribing.':
        'A origem não apresenta sinal de áudio detectável. Confira a gravação antes de transcrever.',
    'The provider did not return a usable usage receipt. Available text is preserved and the reservation remains for reconciliation; do not resend.':
        'O provedor não retornou um recibo de uso utilizável. O texto disponível foi preservado e a reserva permanece para conciliação; não reenvie.',
    'The previous segment did not complete. This later segment was not sent.':
        'O trecho anterior não foi concluído. Este trecho posterior não foi enviado.',
    'The configured transcription allowance cannot cover the whole recording, including overlap and rounding. Ask an administrator to review the exact reservation shown above.':
        'O orçamento configurado de transcrição não cobre toda a gravação, incluindo sobreposição e arredondamento. Peça ao administrador para revisar a reserva exata mostrada acima.',
    'Provider configuration changed before dispatch. Review the saved integration; nothing is retried automatically.':
        'A configuração do provedor mudou antes do envio. Revise a integração salva; nada é repetido automaticamente.',

    Preview: 'Prévia',
    Completed: 'Concluído',
    Processing: 'Em processamento',
    'Needs review': 'Requer revisão',
    'Correct invalid rows and upload a new CSV before confirming.':
        'Corrija as linhas inválidas e envie um novo CSV antes de confirmar.',
    'Ready for invitation': 'Pronto para convite',
    'Duplicate skipped': 'Duplicidade ignorada',
    'Member or pending invitation in this workspace':
        'Membro ou convite pendente neste workspace',
    'Invalid row': 'Linha inválida',
    Queued: 'Na fila',
    'Send started — awaiting receipt':
        'Envio iniciado — aguardando confirmação',
    'Email accepted by transport': 'E-mail aceito pelo transporte',
    'Uncertain delivery outcome': 'Resultado de envio incerto',
    'Send blocked': 'Envio bloqueado',
    'Authorization expired or was revoked. No email was sent.':
        'A autorização expirou ou foi revogada. Nenhum envio foi iniciado.',
    'Email delivery outcome could not be confirmed. Review before sending again.':
        'Não foi possível confirmar o resultado do envio. Não reenvie sem revisar.',
    'Incorrect number of columns.': 'Quantidade incorreta de colunas.',
    'Invalid email address.': 'E-mail inválido.',
    'Name exceeds 120 characters.': 'Nome acima de 120 caracteres.',
    'Only the member role is accepted.': 'Somente o papel member é aceito.',
    'Repeated email in this file.': 'E-mail repetido no arquivo.',
    'Choose a delimiter and duplicate policy.':
        'Escolha separador e tratamento de duplicidades.',
    'CSV exceeds 1 MiB.': 'O CSV excede 1 MiB.',
    'Use UTF-8 without null characters.':
        'Use um arquivo UTF-8 sem caracteres nulos.',
    'CSV exceeds 500 rows.': 'O CSV excede 500 linhas.',
    'Invalid CSV quoting.': 'Aspas inválidas no CSV.',
    'CSV requires a header.': 'O CSV precisa de cabeçalho.',
    'Use email and optionally name and role.':
        'Use email e, opcionalmente, name e role.',
    'Include at least one row.': 'Inclua pelo menos uma linha.',
    'Use LF or CRLF line endings.': 'Use quebras de linha LF ou CRLF.',

    'Import / export CSV': 'Importar / exportar CSV',
    'UTF-8 CSV, comma or semicolon. Maximum 1 MiB and 500 invitation rows. Only email, name and member role are accepted. Accounts and permissions are never overwritten.':
        'CSV UTF-8, com vírgula ou ponto e vírgula. Máximo de 1 MiB e 500 linhas de convite. Aceita apenas e-mail, nome e papel de membro. Contas e permissões nunca são sobrescritas.',
    'Download CSV template': 'Baixar modelo CSV',
    'Preview invitations': 'Prévia dos convites',
    'Validate and preview': 'Validar e visualizar',
    'CSV file': 'Arquivo CSV',
    Delimiter: 'Separador',
    Comma: 'Vírgula',
    Semicolon: 'Ponto e vírgula',
    'Duplicate emails': 'E-mails duplicados',
    'Skip duplicate rows': 'Ignorar linhas duplicadas',
    'Reject duplicates': 'Rejeitar duplicidades',
    'Select the invitation workspace': 'Selecione o workspace dos convites',
    'CSV imports send member invitations only to an authorized workspace. They do not create installation administrators.':
        'A importação envia convites de membro apenas para um workspace autorizado. Ela não cria administradores da instalação.',
    'Export authorized users': 'Exportar usuários autorizados',
    'Private export, maximum 5,000 users. Available for one hour, only to its creator while permission remains valid. Spreadsheet formula prefixes are treated as text.':
        'Exportação privada de até 5.000 usuários. Disponível por uma hora, apenas ao criador enquanto sua permissão for válida. Prefixos de fórmulas de planilha são tratados como texto.',
    'Prepare private export': 'Preparar exportação privada',
    'CSV operation': 'Operação CSV',
    'Invitation import': 'Importação de convites',
    'Private export': 'Exportação privada',
    'Private data expires at': 'Os dados privados expiram em',
    'An accepted email is not proof of delivery or membership. Uncertain sends are not retried automatically. Names in the CSV never overwrite an existing identity.':
        'Um e-mail aceito não comprova entrega nem participação no workspace. Envios incertos não são repetidos automaticamente. Nomes do CSV nunca sobrescrevem uma identidade existente.',
    'Some email attempts have no final delivery receipt. Review them before any new invitation; nothing is resent automatically.':
        'Algumas tentativas de e-mail não têm confirmação final. Revise-as antes de outro convite; nada é reenviado automaticamente.',
    'Download private CSV': 'Baixar CSV privado',
    Row: 'Linha',
    'Confirm invitation import': 'Confirmar importação de convites',
    'I authorize sending member invitations for the ready rows shown in this preview.':
        'Autorizo o envio de convites de membro para as linhas prontas exibidas nesta prévia.',
    'Refresh import status': 'Atualizar estado da importação',
    preview: 'Prévia',
    needs_review: 'Requer revisão',
    csv_correct_invalid_rows:
        'Corrija as linhas inválidas e envie um novo CSV antes de confirmar.',
    csv_state_ready: 'Pronto para convite',
    csv_state_duplicate_skipped: 'Duplicidade ignorada',
    csv_state_already_scoped: 'Membro ou convite pendente neste workspace',
    csv_state_invalid: 'Linha inválida',
    csv_state_queued: 'Na fila',
    csv_state_sending: 'Envio iniciado — aguardando confirmação',
    csv_state_sent: 'E-mail aceito pelo transporte',
    csv_state_uncertain: 'Resultado de envio incerto',
    csv_state_blocked: 'Envio bloqueado',
    csv_authorization_expired:
        'A autorização expirou ou foi revogada. Nenhum envio foi iniciado.',
    csv_delivery_uncertain:
        'Não foi possível confirmar o resultado do envio. Não reenvie sem revisar.',
    csv_column_count: 'Quantidade incorreta de colunas.',
    csv_invalid_email: 'E-mail inválido.',
    csv_name_too_long: 'Nome acima de 120 caracteres.',
    csv_member_only: 'Somente o papel member é aceito.',
    csv_duplicate_email: 'E-mail repetido no arquivo.',
    csv_policy_required: 'Escolha separador e tratamento de duplicidades.',
    csv_file_too_large: 'O CSV excede 1 MiB.',
    csv_utf8_required: 'Use um arquivo UTF-8 sem caracteres nulos.',
    csv_rows_exceeded: 'O CSV excede 500 linhas.',
    csv_malformed_quotes: 'Aspas inválidas no CSV.',
    csv_header_required: 'O CSV precisa de cabeçalho.',
    csv_columns_invalid: 'Use email e, opcionalmente, name e role.',
    csv_rows_required: 'Inclua pelo menos uma linha.',
    csv_line_endings: 'Use quebras de linha LF ou CRLF.',

    Affiliates: 'Afiliação',
    Filter: 'Filtrar',
    'Affiliation availability': 'Disponibilidade da afiliação',
    'Save affiliation availability': 'Salvar disponibilidade da afiliação',
    'Enable affiliation in this scope': 'Habilitar afiliação neste âmbito',
    'Affiliation enabled in this scope.': 'Afiliação habilitada neste âmbito.',
    'Affiliation disabled. Historical records are preserved.':
        'Afiliação desabilitada. Os registros históricos foram preservados.',
    'This setting affects only this authorized sales scope. Disabling stops new referrals and purchase attribution; existing history and refund review remain available.':
        'Esta opção afeta somente este âmbito de vendas autorizado. Desabilitar interrompe novas indicações e atribuições de compra; o histórico e a revisão de reembolsos continuam disponíveis.',
    'Affiliation is disabled in this scope. An authorized administrator can enable it above.':
        'A afiliação está desabilitada neste âmbito. Um administrador autorizado pode habilitá-la acima.',
    'Referral links': 'Links de indicação',
    'Recorded purchases': 'Compras registradas',
    'Audit history': 'Histórico de auditoria',
    'Commission rule history': 'Histórico de regras de comissão',
    'This link is not accepting referrals. Review the program, affiliate and effective rule.':
        'Este link não está aceitando indicações. Revise o programa, o afiliado e a regra vigente.',
    'aiBlue affiliate program': 'Programa de afiliação aiBlue',
    'Installation affiliate program': 'Programa de afiliação da instalação',
    'Installation sales': 'Vendas da instalação',
    'Local installation sales only. Workspace sales and attribution remain separate.':
        'Somente vendas desta instalação. Vendas e atribuição dos workspaces permanecem separadas.',
    'Installation users': 'Usuários da instalação',
    'Enable and confirm two-factor authentication to continue to your administrative configuration. After confirmation, you will return to that area.':
        'Ative e confirme a autenticação em duas etapas para continuar sua configuração administrativa. Após confirmar, você voltará à área solicitada.',
    'Install Community': 'Instalar Community',
    'Create your independent local installation. No Core, central account or paid model call is required.':
        'Crie sua instalação local independente. Não é necessário Core, conta central nem chamada paga de IA.',
    'Installation completed and sealed': 'Instalação concluída e bloqueada',
    'Your local Admin was created. Email verification and MFA have not been completed automatically.':
        'Seu Admin local foi criado. A verificação de e-mail e o MFA não foram concluídos automaticamente.',
    'Email delivery has not been tested. Sign in and explicitly request the verification email. SMTP acceptance is not proof of inbox delivery.':
        'O envio de e-mail ainda não foi testado. Entre e solicite o e-mail de verificação. A aceitação pelo SMTP não comprova entrega na caixa de entrada.',
    'Start the documented workers and check application readiness.':
        'Inicie os workers documentados e confira a prontidão da aplicação.',
    'Sign in, verify your email and enroll MFA in Security settings.':
        'Entre, verifique seu e-mail e cadastre o MFA nas configurações de Segurança.',
    'Open Administration, choose your authorized workspace and configure API integrations.':
        'Abra Administração, escolha seu workspace autorizado e configure as integrações de API.',
    'Apply language': 'Aplicar idioma',
    'Prove installation ownership': 'Comprove a posse da instalação',
    'Read ownership.key privately on this server. Enter the one-time proof here, never in a URL, log or chat.':
        'Leia ownership.key de forma privada neste servidor. Insira a prova de uso único aqui, nunca em URL, log ou chat.',
    'Private ownership proof': 'Prova privada de posse',
    'Verify ownership': 'Verificar posse',
    'Environment checks': 'Verificações do ambiente',
    'The supplied PostgreSQL and Redis stack is verified without exposing its credentials. Failed checks must be corrected on the server before continuing.':
        'A infraestrutura PostgreSQL e Redis fornecida é verificada sem expor credenciais. Corrija no servidor as verificações que falharem antes de continuar.',
    'Needs attention': 'Requer atenção',
    'Recheck environment': 'Verificar ambiente novamente',
    'Public URL': 'URL pública',
    Timezone: 'Fuso horário',
    'Installation name': 'Nome da instalação',
    'First local Admin': 'Primeiro Admin local',
    'Email configuration': 'Configuração de e-mail',
    'Use supplied server configuration':
        'Usar configuração fornecida no servidor',
    'Configure SMTP below': 'Configurar SMTP abaixo',
    'SMTP host': 'Servidor SMTP',
    'SMTP port': 'Porta SMTP',
    'SMTP transport': 'Transporte SMTP',
    'SMTP username': 'Usuário SMTP',
    'SMTP password': 'Senha SMTP',
    'Sender email': 'E-mail remetente',
    'SMTP secrets remain server-side. Saving configuration does not prove delivery. No provider API credentials are required here.':
        'Os segredos SMTP permanecem no servidor. Salvar a configuração não comprova entrega. Nenhuma chave de API de IA é necessária aqui.',
    'If setup is interrupted, resume with the same ownership proof. Saved installation settings are not overwritten. Never reset existing data or regenerate APP_KEY.':
        'Se a instalação for interrompida, retome com a mesma prova de posse. As configurações salvas não serão substituídas. Nunca redefina dados existentes ou gere outra APP_KEY.',
    'Initialize and seal installation': 'Inicializar e bloquear instalação',
    'Ownership could not be verified. Use the private proof created on this server.':
        'Não foi possível comprovar a posse. Use a prova privada criada neste servidor.',
    'Review the required fields, HTTPS origin, timezone and password confirmation. Secrets were not retained in the form.':
        'Confira os campos obrigatórios, a origem HTTPS, o fuso horário e a confirmação da senha. Os segredos não foram mantidos no formulário.',
    'Setup could not complete. Check the supplied services and retry with the same private proof. Existing data and keys were preserved.':
        'Não foi possível concluir. Confira os serviços fornecidos e retome com a mesma prova privada. Os dados e as chaves existentes foram preservados.',
    'Application dependencies': 'Dependências da aplicação',
    'Compiled interface': 'Interface compilada',
    'Application encryption key': 'Chave de criptografia da aplicação',
    'Private storage and sessions': 'Armazenamento privado e sessões',
    'PostgreSQL connection': 'Conexão PostgreSQL',
    'Redis and queue configuration': 'Redis e configuração de filas',
    'PDF and image processor': 'Processador de PDF e imagens',
    'Word processor': 'Processador de Word',
    'Audio processor': 'Processador de áudio',
    'Website processor': 'Processador de websites',
    'Installation is sealed. Finish or resume the host setup coordinator before sign-in; its migration credentials must be removed first.':
        'A instalação está bloqueada para configuração. Conclua ou retome o coordenador de instalação no servidor antes de entrar; primeiro ele deve retirar as credenciais de migração.',
    'Local administrator': 'Administrador local',
    'Operator Billing': 'Cobrança do operador',
    'Authorized workspaces': 'Workspaces autorizados',
    'This installation does not grant aiBlue central authority, license issuance or official release signing.':
        'Esta instalação não concede autoridade central aiBlue, emissão de licenças ou assinatura de releases oficiais.',
    'Workspace affiliates': 'Afiliação do workspace',
    'My affiliate activity': 'Minha atividade de afiliação',
    'Copy referral link': 'Copiar link de indicação',
    'Link copied': 'Link copiado',
    'Copy failed. Select and copy the displayed link.':
        'Não foi possível copiar. Selecione e copie o link exibido.',
    'Confirmed payment events': 'Eventos de pagamento confirmados',
    'Choose explicitly': 'Escolha explicitamente',
    'Commission calculation': 'Cálculo da comissão',
    Percentage: 'Percentual',
    'Fixed amount': 'Valor fixo',
    'Calculation basis': 'Base de cálculo',
    'Confirmed purchase amount': 'Valor da compra confirmada',
    'Verified eligible amount': 'Valor elegível verificado',
    'Purchase eligibility': 'Elegibilidade da compra',
    'First eligible purchase per customer/product':
        'Primeira compra elegível por cliente/produto',
    'Recurring, with verified subscription and period':
        'Recorrente, com assinatura e período verificados',
    Rounding: 'Arredondamento',
    'Round down': 'Arredondar para baixo',
    'Round half up': 'Arredondar metades para cima',
    'Attribution priority': 'Prioridade de atribuição',
    'First eligible referral': 'Primeira indicação elegível',
    'Last eligible referral': 'Última indicação elegível',
    'Refund handling': 'Tratamento de reembolsos',
    'Append proportional commission adjustment':
        'Registrar ajuste proporcional de comissão',
    'Record refund for manual review':
        'Registrar reembolso para revisão manual',
    'Previously registered referrals after deactivation':
        'Indicações já registradas após desativação',
    'Stop unconverted referrals': 'Bloquear indicações ainda sem conversão',
    'Honor already registered referrals until expiry':
        'Honrar indicações já registradas até o vencimento',
    'Save new rule version': 'Salvar nova versão da regra',
    'Choose every policy explicitly. A draft has no commission or attribution defaults. Changes create a new immutable version and never reprice historical purchases.':
        'Escolha cada política explicitamente. O rascunho não define comissão nem atribuição. Alterações criam uma nova versão imutável e não recalculam compras históricas.',
    'Percentage or amount in currency units':
        'Percentual ou valor em unidades da moeda',
    'Attribution window (days, 1–365)': 'Janela de atribuição (dias, 1–365)',
    'Effective from (your local time)':
        'Vigente a partir de (seu horário local)',
    'Effective until (optional)': 'Vigente até (opcional)',
    'Eligible plan/product references, one per line':
        'Referências dos planos/produtos elegíveis, uma por linha',
    'Record commission status': 'Registrar situação da comissão',
    'New status': 'Nova situação',
    'Review or payment evidence reference':
        'Referência da revisão ou evidência de pagamento',
    'Operator sales only. Your customer payments go to your own payment account; aiBlue sales remain separate.':
        'Somente vendas do operador. Os pagamentos dos seus clientes vão para sua própria conta; as vendas aiBlue permanecem separadas.',
    'aiBlue installation sales only. Operator customer sales and attribution remain separate.':
        'Somente vendas aiBlue da instalação. As vendas dos operadores e suas atribuições permanecem separadas.',
    'Clicks and signups are not purchases. Confirmed sales require authenticated payment events from a configured billing bridge. No payment collection or automatic payouts are enabled.':
        'Cliques e cadastros não são compras. Vendas confirmadas exigem eventos autenticados de um módulo de cobrança configurado. Cobrança e repasses automáticos não estão habilitados.',
    'Search programs': 'Pesquisar programas',
    'Affiliate programs': 'Programas de afiliação',
    'New affiliate program': 'Novo programa de afiliação',
    'Create draft program': 'Criar programa em rascunho',
    'Program name': 'Nome do programa',
    'Payment account reference (not a credential)':
        'Referência da conta de pagamento (não é credencial)',
    'Save program': 'Salvar programa',
    'Program status': 'Situação do programa',
    'Activation requires an effective complete rule and a payment account reference. The account is frozen after the first recorded purchase.':
        'A ativação exige uma regra completa e vigente e a referência da conta de pagamento. A conta fica fixada após a primeira compra registrada.',
    'Versioned commission and attribution rules':
        'Regras versionadas de comissão e atribuição',
    'Attribution activity': 'Atividade de atribuição',
    Clicks: 'Cliques',
    Signups: 'Cadastros',
    'Register affiliate': 'Cadastrar afiliado',
    'Save affiliate': 'Salvar afiliado',
    'Affiliate name': 'Nome do afiliado',
    'Existing authorized user ID (optional)':
        'ID de usuário autorizado existente (opcional)',
    'Affiliate status': 'Situação do afiliado',
    'Edit affiliate': 'Editar afiliado',
    'Generate referral link': 'Gerar link de indicação',
    'Deactivate link': 'Desativar link',
    'Activate link': 'Ativar link',
    Commissions: 'Comissões',
    'Recording paid requires a real evidence reference. This records a reviewed status only and never transfers funds. SIMULATED results remain excluded from real totals. Refund adjustments are separate records requiring review.':
        'Registrar como paga exige uma referência de evidência real. Isso apenas registra a revisão e não transfere valores. Resultados SIMULATED não entram nos totais reais. Ajustes por reembolso são registros separados que exigem revisão.',
    'Commission status': 'Situação da comissão',
    'No commissions in this view.': 'Nenhuma comissão nesta visualização.',
    Affiliate: 'Afiliado',
    'Recent audit events': 'Eventos recentes de auditoria',
    'Only your authorized affiliate results appear here. Clicks and signups do not confirm purchases. Commission tracking does not transfer funds.':
        'Somente seus resultados autorizados aparecem aqui. Cliques e cadastros não confirmam compras. O acompanhamento de comissões não transfere valores.',
    'No affiliate association is available for your account.':
        'Nenhum vínculo de afiliação está disponível para sua conta.',
    'aiBlue sales': 'Vendas aiBlue',
    'Operator sales': 'Vendas do operador',
    'Affiliate program created as draft.':
        'Programa de afiliação criado em rascunho.',
    'Affiliate program saved.': 'Programa de afiliação salvo.',
    'New commission rule version saved. Historical purchases are unchanged.':
        'Nova versão da regra salva. Compras históricas foram preservadas.',
    'Affiliate saved.': 'Afiliado salvo.',
    'Referral link created.': 'Link de indicação criado.',
    'Referral link status saved. History retained.':
        'Situação do link salva. Histórico preservado.',
    'Commission status recorded. No funds were transferred.':
        'Situação da comissão registrada. Nenhum valor foi transferido.',
    'SIMULATED conversion recorded. Excluded from real financial totals.':
        'Conversão SIMULATED registrada. Excluída dos totais financeiros reais.',
    'Referral recorded. Registration still follows the existing account and invitation policy.':
        'Indicação registrada. O cadastro continua seguindo as políticas de conta e convite existentes.',
    'Complete an effective commission rule and payment account before activating this program.':
        'Complete uma regra de comissão vigente e a conta de pagamento antes de ativar o programa.',
    'This record changed. Reload to review the current version before saving again.':
        'O registro foi alterado. Recarregue para revisar a versão atual antes de salvar novamente.',
    'The payment account cannot change after a purchase has been recorded.':
        'A conta de pagamento não pode mudar após o registro de uma compra.',
    'This event key was already used for different information. No duplicate was recorded.':
        'Esta chave de evento já foi usada com informações diferentes. Nenhum registro duplicado foi criado.',
    'This commission transition is not permitted.':
        'Esta mudança de situação da comissão não é permitida.',
    'An existing affiliate account association cannot be replaced.':
        'O vínculo existente da conta do afiliado não pode ser substituído.',
    'The percentage must be between 0 and 100.':
        'O percentual deve estar entre 0 e 100.',
    'Use the decimal precision supported by the selected currency.':
        'Use a precisão decimal da moeda selecionada.',
    'Resize navigation sidebar': 'Redimensionar barra lateral de navegação',
    'Resize Canvas and chat': 'Redimensionar Canvas e chat',
    'Reset panel width': 'Restaurar largura do painel',
    'Drag to resize. Arrow keys: resize; Shift: larger steps; Home or double-click: reset.':
        'Arraste para redimensionar. Setas: ajustar; Shift: passos maiores; Home ou clique duplo: restaurar.',
    Support: 'Suporte',
    'Unreported modalities': 'Modalidades sem uso informado',
    'Native search fees': 'Tarifas da busca nativa',
    Storage: 'Armazenamento',
    'Payment fees': 'Taxas de pagamento',
    Taxes: 'Impostos',
    Infrastructure: 'Infraestrutura',
    Provider: 'Provedor',
    Held: 'Retido',
    'Unresolved accounting': 'Contabilização não resolvida',
    'BYOK · cost unknown': 'BYOK · custo desconhecido',
    'Usage and credits': 'Uso e créditos',
    Memory: 'Memória',
    'Credit pricing': 'Preços e créditos',
    'Credit accounting': 'Contabilização de créditos',
    'Activity reporting period': 'Período do relatório de atividade',
    'Available credits': 'Créditos disponíveis',
    Balance: 'Saldo',
    'Credits used': 'Créditos usados',
    'Credits are internal units, not money or proof of payment. Your provider token limits still apply.':
        'Créditos são unidades internas, não dinheiro nem comprovantes de pagamento. Os limites de tokens do provedor continuam valendo.',
    'Credits do not reset automatically. Manual plans have no subscription renewal unless explicitly configured later.':
        'Os créditos não são renovados automaticamente. Planos manuais não têm renovação de assinatura sem configuração futura explícita.',
    'Automatic credit debit explicitly enabled':
        'Débito automático de créditos autorizado explicitamente',
    'No automatic credit debit': 'Sem débito automático de créditos',
    'Pricing policy effective until': 'Política de preços vigente até',
    'Free · No credit wallet assigned. BYOK customers pay their provider directly.':
        'Free · Sem carteira de créditos atribuída. Clientes BYOK pagam diretamente ao provedor.',
    'No credit-engine activity in this period. Historical token accounting remains available to authorized administrators.':
        'Sem atividade do motor de créditos neste período. A contabilização histórica de tokens continua disponível aos administradores autorizados.',
    Synthetic: 'Sintético',
    byok: 'BYOK · provedor pago pelo cliente',
    licensed_hosted: 'Operação comercial aiBlue licenciada',
    custom_hosted: 'Política hospedada personalizada',
    settled: 'Liquidado',
    unpriced_byok: 'BYOK sem preço calculável',
    unresolved: 'Não resolvido',
    reserved: 'Reservado',
    'Publish a new rate version': 'Publicar nova versão de preços',
    'New rate card': 'Nova tabela de preços',
    'Enter verified prices for the exact API/model. Blank means unknown; zero must be explicit. All times are UTC. No exchange rate is assumed.':
        'Informe preços verificados para a API/modelo exatos. Vazio significa desconhecido; zero precisa ser explícito. Horários em UTC. Nenhum câmbio é presumido.',
    'Publish rate card': 'Publicar tabela de preços',
    'Exact API': 'API exata',
    'Exact API model ID': 'Identificador exato do modelo na API',
    'Currency (e.g. USD; no automatic conversion)':
        'Moeda (ex.: USD; sem conversão automática)',
    'Maximum input covered by this rate':
        'Entrada máxima coberta por este preço',
    'Covered service tier': 'Nível de serviço coberto',
    'Reasoning and modality breakdowns are subsets of reported totals. Uniform token prices must cover the reported modalities; do not add them again. This is configured covered cost, not a provider invoice.':
        'Raciocínio e modalidades são parcelas dos totais informados. Preços uniformes de tokens devem cobrir essas modalidades; não as some novamente. Este é o custo coberto configurado, não uma fatura do provedor.',
    'Official source reference (or synthetic fixture description)':
        'Referência oficial (ou descrição do teste sintético)',
    'Synthetic fixture only; cannot price a live execution':
        'Somente teste sintético; não pode precificar execução real',
    'Accepted response model IDs (one per line; blank uses requested ID)':
        'Identificadores aceitos na resposta (um por linha; vazio usa o solicitado)',
    'Effective from (UTC)': 'Vigente a partir de (UTC)',
    'Effective until / review deadline (UTC)':
        'Vigente até / prazo de revisão (UTC)',
    'Publish a new pricing policy version':
        'Publicar nova versão da política de preços',
    'New pricing policy': 'Nova política de preços',
    '300% markup means cost 1 → sale reference 4. It is not a guaranteed net margin. Credits, customer payments and Core license rights remain separate.':
        'Acréscimo de 300% significa custo 1 → referência de venda 4. Não é margem líquida garantida. Créditos, pagamentos e direitos de licença Core são distintos.',
    'Publish pricing policy': 'Publicar política de preços',
    'Policy name': 'Nome da política',
    'Operating mode': 'Modo de operação',
    'Community / self-hosted BYOK': 'Community / BYOK auto-hospedado',
    'Licensed aiBlue-operated commercial policy':
        'Política comercial de operação aiBlue licenciada',
    'Explicit custom hosted policy':
        'Política hospedada personalizada explícita',
    'Explicitly debit internal credits for covered usage':
        'Debitar explicitamente créditos internos pelo uso coberto',
    'Markup over covered variable cost (%)':
        'Acréscimo sobre o custo variável coberto (%)',
    'Pricing reference value per internal credit':
        'Valor de referência de preço por crédito interno',
    'Cost/sale rounding to currency nanounits':
        'Arredondamento de custo/venda em nanounidades da moeda',
    'Round up': 'Arredondar para cima',
    'Half up': 'Metade para cima',
    'The final credit debit always rounds up to an integer, once per provider attempt. Available balance excludes held reservations.':
        'O débito final é arredondado para o próximo inteiro, uma vez por tentativa do provedor. O saldo disponível exclui reservas retidas.',
    'Maximum credits per provider attempt':
        'Máximo de créditos por tentativa do provedor',
    'Explicit funding wallet scope': 'Escopo explícito da carteira de custeio',
    'Subsidize Free assignments: report cost but debit zero credits':
        'Subsidiar atribuições Free: informar custo e debitar zero créditos',
    'Excluded costs (do not claim these are covered)':
        'Custos excluídos (não declarar como cobertos)',
    'Reason for an explicit non-licensed pricing override':
        'Justificativa da exceção explícita de preços não licenciados',
    'Operator license reference (does not activate Core)':
        'Referência da licença do operador (não ativa o Core)',
    'I authorize this explicit pricing policy; provider spending still requires its existing separate authorization':
        'Autorizo esta política explícita de preços; gastos com o provedor continuam exigindo a autorização separada existente',
    'Unconfigured workspaces remain BYOK without automatic credit debit. Publishing a table does not activate it, charge a customer or grant a Core license.':
        'Workspaces não configurados continuam BYOK sem débito automático de créditos. Publicar uma tabela não a ativa, não cobra o cliente nem concede licença Core.',
    'Workspace policy and accounting': 'Política e contabilização do workspace',
    'Immutable rate versions': 'Versões imutáveis dos preços',
    'No provider price has been configured. Missing or expired prices cannot authorize credit debit.':
        'Nenhum preço de provedor foi configurado. Preços ausentes ou vencidos não autorizam débito de créditos.',
    'Operator configured': 'Configurado pelo operador',
    'New version': 'Nova versão',
    'Immutable pricing policies': 'Políticas imutáveis de preços',
    'Manage rate cards and pricing policies':
        'Gerenciar tabelas e políticas de preços',
    'Provider cost is calculated from frozen rates and reported usage. Sale values are references, not customer payments or guaranteed net margin.':
        'O custo é calculado pelos preços congelados e pelo uso informado. Valores de venda são referências, não pagamentos nem margem líquida garantida.',
    'Explicit workspace policy': 'Política explícita do workspace',
    'Selecting BYOK disables automatic debit only for subsequent executions. Existing reservations and frozen policies are preserved.':
        'Selecionar BYOK desativa o débito automático somente em execuções futuras. Reservas existentes e políticas congeladas são preservadas.',
    'Apply to subsequent executions': 'Aplicar às próximas execuções',
    'Pricing policy': 'Política de preços',
    'BYOK · no automatic debit': 'BYOK · sem débito automático',
    'I explicitly authorize this workspace policy selection':
        'Autorizo explicitamente esta política para o workspace',
    'Period cost and credit references':
        'Custos e referências de créditos no período',
    'No priced settlements in this period. Unknown cost is not zero.':
        'Sem liquidações precificadas neste período. Custo desconhecido não é zero.',
    Currency: 'Moeda',
    'Covered variable cost': 'Custo variável coberto',
    'Priced sale reference': 'Referência de venda precificada',
    'Consumed credit reference value (not payments)':
        'Valor de referência dos créditos consumidos (não pagamentos)',
    'Reference contribution (not net margin)':
        'Contribuição de referência (não margem líquida)',
    'Not applicable to BYOK': 'Não se aplica a BYOK',
    'Customer payments: unverified. Infrastructure, taxes, payment fees and other excluded costs are not inferred. No currency conversion is performed.':
        'Pagamentos: não verificados. Infraestrutura, impostos, taxas e outros custos excluídos não são inferidos. Nenhuma conversão de moeda é realizada.',
    'Unresolved credit accounting': 'Contabilização de créditos não resolvida',
    'These are new credit-engine records. Historical uncertain token reservations remain separate and untouched. Never regenerate to discover an earlier outcome.':
        'Estes são registros novos do motor de créditos. Reservas históricas incertas de tokens permanecem separadas e intactas. Nunca gere novamente para descobrir um resultado anterior.',
    'No unresolved credit-engine records.':
        'Sem registros não resolvidos no motor de créditos.',
    Input: 'Entrada',
    Output: 'Saída',
    Cache: 'Cache',
    'Reasoning subset': 'Parcela de raciocínio',
    'Review receipt without regeneration': 'Revisar recibo sem gerar novamente',
    'Provider usage receipt (numeric metadata only)':
        'Recibo de uso do provedor (somente metadados numéricos)',
    'Reliable receipt reference (required)':
        'Referência confiável do recibo (obrigatória)',
    'I have reliable receipt evidence; this does not authorize inventing missing usage':
        'Tenho evidência confiável do recibo; isto não autoriza inventar uso ausente',
    'Input per 1M tokens': 'Entrada por 1 milhão de tokens',
    'Cached input per 1M tokens': 'Entrada em cache por 1 milhão de tokens',
    '5-minute cache writes per 1M tokens':
        'Gravações em cache de 5 minutos por 1 milhão de tokens',
    '1-hour cache writes per 1M tokens':
        'Gravações em cache de 1 hora por 1 milhão de tokens',
    'Unknown cache TTL per 1M tokens':
        'Cache com duração desconhecida por 1 milhão de tokens',
    'Output per 1M tokens (includes reasoning)':
        'Saída por 1 milhão de tokens (inclui raciocínio)',
    'Native search per 1,000 billable calls':
        'Busca nativa por 1.000 chamadas faturáveis',
    'X posts per 1,000 fetched items':
        'Publicações do X por 1.000 itens obtidos',
    'X profiles per 1,000 fetched items': 'Perfis do X por 1.000 itens obtidos',
    'Transcription per reported audio second':
        'Transcrição por segundo de áudio informado',
    infrastructure: 'Infraestrutura',
    taxes: 'Impostos',
    payment_fees: 'Taxas de pagamento',
    storage: 'Armazenamento',
    native_search_fees: 'Tarifas da busca nativa',
    unreported_modalities: 'Modalidades sem uso informado',
    support: 'Suporte',
    'Rate card version published. Existing executions keep their frozen prices.':
        'Versão dos preços publicada. Execuções existentes mantêm seus preços congelados.',
    'Pricing policy version published. It does not activate a Core license or confirm a payment.':
        'Versão da política publicada. Isto não ativa licença Core nem confirma pagamento.',
    'Workspace credit policy updated for subsequent executions. Existing holds remain intact.':
        'Política de créditos atualizada para próximas execuções. Reservas existentes permanecem intactas.',
    'Credit receipt reviewed without repeating a provider request.':
        'Recibo de créditos revisado sem repetir a solicitação ao provedor.',
    usage_or_pricing_incomplete: 'Uso ou preços incompletos',
    provider_outcome_unknown: 'Resultado do provedor desconhecido',
    accounting_review_required: 'Revisão contábil necessária',
    funding_shortfall_or_policy_cap: 'Saldo insuficiente ou teto da política',

    'Effective capabilities in this workspace':
        'Permissões efetivas neste workspace',
    'Installation capabilities; additional workspace restrictions may apply.':
        'Permissões da instalação; podem existir restrições adicionais no workspace.',
    'Ask another administrator to suspend your workspace access.':
        'Peça a outro administrador para suspender seu acesso ao workspace.',
    'Credit history (latest 20)': 'Histórico de créditos (últimos 20)',
    Actor: 'Responsável',
    'Shared workspace quotas (not personal credit balances)':
        'Cotas compartilhadas do workspace (não são saldos pessoais de créditos)',
    'Project allowances (aggregate)': 'Limites dos projetos (agregado)',
    Allowance: 'Limite',
    Settled: 'Liquidado',
    Reserved: 'Reservado',
    Available: 'Disponível',

    Administration: 'Administração',
    Search: 'Buscar',
    Page: 'Página',
    Verified: 'Verificado',
    Unverified: 'Não verificado',
    'Send invitation': 'Enviar convite',
    Previous: 'Anterior',
    Next: 'Próxima',
    Created: 'Criado em',
    Version: 'Versão',
    Language: 'Idioma',
    Plan: 'Plano',

    Users: 'Usuários',
    users: 'usuários',
    'User details': 'Detalhes do usuário',
    'Workspace administration': 'Administração do workspace',
    'Installation administration': 'Administração da instalação',
    'Installation settings': 'Configurações da instalação',
    'Registration and profile fields': 'Cadastro e campos de perfil',
    'Plans and entitlements': 'Planos e permissões',
    'Manage access without deleting conversations, files or usage history.':
        'Gerencie o acesso sem apagar conversas, arquivos ou histórico de uso.',
    'Search users': 'Buscar usuários',
    'Account status': 'Estado da conta',
    'All statuses': 'Todos os estados',
    Active: 'Ativo',
    'Awaiting approval': 'Aguardando aprovação',
    Suspended: 'Suspenso',
    Role: 'Função',
    'All roles': 'Todas as funções',
    'Workspace administrator': 'Administrador do workspace',
    'Installation administrator': 'Administrador da instalação',
    'No users found.': 'Nenhum usuário encontrado.',
    'Last sign-in': 'Último acesso',
    'Not recorded': 'Não registrado',
    'Invite user': 'Convidar usuário',
    'An invitation grants member access only to the selected workspace.':
        'O convite concede acesso de membro somente ao workspace selecionado.',
    'No authorized workspace available.':
        'Nenhum workspace autorizado disponível.',
    'Recent invitations': 'Convites recentes',
    Accepted: 'Aceito',
    Expired: 'Expirado',
    'Pending invitation': 'Convite pendente',
    'New plan': 'Novo plano',
    'Free includes basic Community capabilities. Existing budgets and access permissions still apply.':
        'Free inclui as capacidades básicas Community. Os orçamentos e as permissões de acesso existentes continuam valendo.',
    'Plan name': 'Nome do plano',
    'Manual paid entitlement (no payment received)':
        'Permissão de plano pago concedida manualmente (sem pagamento recebido)',
    'Allow chat': 'Permitir chat',
    'Allow documents': 'Permitir documentos',
    'Allow knowledge': 'Permitir conhecimento',
    'Allow voice': 'Permitir ditado',
    'Allow sharing': 'Permitir compartilhamento',
    'Plans do not grant roles or workspace membership. Assignments are explicit, scoped and versioned. No checkout or payment collection is enabled.':
        'Planos não concedem funções ou acesso a workspaces. As atribuições têm escopo e versão explícitos. Não há checkout nem cobrança habilitados.',
    'Saving…': 'Salvando…',
    Choose: 'Escolher',
    'Phone (optional)': 'Telefone (opcional)',
    'Country code (optional, e.g. BR)': 'Código do país (opcional, ex.: BR)',
    'Account access': 'Acesso da conta',
    'Suspension blocks sign-in and future authenticated requests. It preserves records, MFA and historical usage. Workspace suspension affects only that workspace.':
        'A suspensão bloqueia o login e as próximas solicitações autenticadas. Preserva registros, MFA e uso histórico. A suspensão do workspace afeta somente aquele workspace.',
    'Reason (at least 8 characters)': 'Motivo (pelo menos 8 caracteres)',
    'Workspace memberships': 'Participação em workspaces',
    'Only workspaces you are authorized to manage are shown. Roles do not grant installation administration.':
        'Apenas os workspaces que você pode administrar são exibidos. Funções de workspace não concedem administração da instalação.',
    'Workspace role': 'Função no workspace',
    'Workspace access': 'Acesso ao workspace',
    'Plans and usage': 'Planos e uso',
    'Manual entitlements · No payment received. Unassigned scopes use Free. Existing provider, project and storage quotas remain enforced.':
        'Permissões manuais · Nenhum pagamento recebido. Escopos sem atribuição usam Free. As cotas existentes de provedor, projeto e armazenamento continuam valendo.',
    'Internal credits': 'Créditos internos',
    Allowed: 'Permitido',
    'Settled accounting units': 'Unidades contábeis liquidadas',
    'Held reservation units': 'Unidades de reserva retidas',
    'Monetary cost': 'Custo monetário',
    Unknown: 'Desconhecido',
    'Reservation units are estimates, not billed tokens. Detailed reconciliation remains in administrator diagnostics. Historical uncertain holds are preserved.':
        'Unidades de reserva são estimativas, não tokens faturados. A conciliação detalhada fica nos diagnósticos administrativos. As reservas históricas incertas são preservadas.',
    'Recent activity': 'Atividade recente',
    'Local activity only. No CRM synchronization or external transmission is configured.':
        'Atividade somente local. Nenhuma sincronização CRM ou transmissão externa está configurada.',
    Operation: 'Operação',
    'Assign plan': 'Atribuir plano',
    'Adjust internal credits': 'Ajustar créditos internos',
    'Entitlement scope': 'Escopo da permissão',
    Installation: 'Instalação',
    Tenant: 'Organização',
    'Authorized workspace / tenant': 'Workspace / organização autorizados',
    'Internal credits (signed adjustment)':
        'Créditos internos (ajuste positivo ou negativo)',
    'Reason for credit adjustment (at least 8 characters)':
        'Motivo do ajuste de créditos (pelo menos 8 caracteres)',
    'Internal credits are neither tokens nor money. This action does not change provider or project token allowances and does not charge a payment method.':
        'Créditos internos não são tokens nem dinheiro. Esta ação não altera os limites de tokens do provedor ou projeto e não cobra nenhum meio de pagamento.',
    'New profile field': 'Novo campo de perfil',
    'Stable field key (letters, numbers, underscore)':
        'Identificador estável (letras, números e sublinhado)',
    'Field label': 'Rótulo do campo',
    'Type (immutable after creation)': 'Tipo (imutável após a criação)',
    Text: 'Texto',
    Number: 'Número',
    'Yes / No': 'Sim / Não',
    Date: 'Data',
    Choice: 'Escolha',
    'Required on profile update': 'Obrigatório ao atualizar o perfil',
    Visibility: 'Visibilidade',
    'User and installation administrators':
        'Usuário e administradores da instalação',
    'User and authorized workspace administrators':
        'Usuário e administradores autorizados do workspace',
    'Installation administrators only': 'Somente administradores da instalação',
    'Choices (one per line; choice fields only)':
        'Opções (uma por linha; somente campos de escolha)',
    'Installation registration policy': 'Política de cadastro da instalação',
    'Registration never grants workspace membership or administrator roles. Approval and email verification remain separate requirements. Social sign-in only uses explicitly linked existing accounts.':
        'O cadastro nunca concede participação em workspace ou funções administrativas. Aprovação e verificação de e-mail são requisitos separados. O login social usa apenas contas existentes vinculadas explicitamente.',
    'Registration policy': 'Política de cadastro',
    'Invitation only': 'Somente convite',
    'Public registration with administrator approval':
        'Cadastro público com aprovação administrativa',
    'Public registration with email verification':
        'Cadastro público com verificação de e-mail',
    'Up to 20 typed profile fields. Visibility is enforced by the server; values are not included in CRM events. Required fields apply on the next profile update.':
        'Até 20 campos com tipos definidos. A visibilidade é aplicada no servidor; valores não entram nos eventos CRM. Campos obrigatórios se aplicam na próxima atualização de perfil.',
    'Create account': 'Criar conta',
    'Administrator approval and email verification are required. Workspace access requires an invitation.':
        'É necessário aprovação administrativa e verificação de e-mail. O acesso ao workspace exige convite.',
    'Verify your email to continue. Workspace access requires an invitation.':
        'Verifique seu e-mail para continuar. O acesso ao workspace exige convite.',
    'Password (at least 12 characters)': 'Senha (pelo menos 12 caracteres)',
    'Access your private workspace.': 'Acesse seu workspace privado.',
    'Starter project': 'Projeto inicial',
    'Starter credits per user': 'Créditos iniciais por usuário',
    'Public Chat setup saved.': 'Entrada pública no Chat salva.',
    'This account is suspended or awaiting approval. Contact your administrator. Your data has not been deleted.':
        'Esta conta está suspensa ou aguardando aprovação. Contate o administrador. Seus dados não foram apagados.',
    'Registration received. Await administrator approval. Workspace access requires an invitation.':
        'Cadastro recebido. Aguarde a aprovação administrativa. O acesso ao workspace exige convite.',
    'Profile updated.': 'Perfil atualizado.',
    'Account access updated.': 'Acesso da conta atualizado.',
    'Workspace access updated.': 'Acesso ao workspace atualizado.',
    'Invitation sent.': 'Convite enviado.',
    'Registration policy saved.': 'Política de cadastro salva.',
    'Profile field saved.': 'Campo de perfil salvo.',
    'Plan saved. Existing assignments retain their snapshot.':
        'Plano salvo. Atribuições existentes preservam a versão anterior.',
    'Manual entitlement recorded. No payment or token allowance changed.':
        'Permissão manual registrada. Nenhum pagamento ou limite de tokens foi alterado.',
    'Keep at least one active installation administrator with confirmed MFA.':
        'Mantenha pelo menos um administrador ativo da instalação com MFA confirmado.',
    'Update account access': 'Atualizar acesso da conta',
    'Update workspace access': 'Atualizar acesso ao workspace',
    'Record manual adjustment': 'Registrar ajuste manual',
    'Save plan': 'Salvar plano',
    'Save profile field': 'Salvar campo de perfil',
    'Save registration policy': 'Salvar política de cadastro',
    active: 'ativo',
    inactive: 'inativo',
    draft: 'rascunho',
    approved: 'aprovada',
    paid: 'paga',
    cancelled: 'cancelada',
    pending: 'aguardando aprovação',
    suspended: 'suspenso',
    installation_admin: 'administrador da instalação',
    admin: 'administrador do workspace',
    member: 'membro',
    chat: 'chat',
    documents: 'documentos',
    knowledge: 'conhecimento',
    voice: 'ditado',
    sharing: 'compartilhamento',
    'user.created': 'Usuário criado',
    'user.signed_in': 'Acesso registrado',
    'profile.updated': 'Perfil atualizado',
    'account.status_changed': 'Estado da conta alterado',
    'workspace.access_changed': 'Acesso ao workspace alterado',
    'plan.assigned': 'Plano atribuído',
    'credits.adjusted': 'Créditos ajustados',
    'profile_field.configured': 'Campo de perfil configurado',
    'registration_policy.changed': 'Política de cadastro alterada',
    'plan.configured': 'Plano configurado',

    'Continue with Google': 'Continuar com Google',
    'Continue with GitHub': 'Continuar com GitHub',
    'Or use your password': 'Ou use sua senha',
    'Connected accounts': 'Contas conectadas',
    'Connect a sign-in account deliberately. This does not grant access to email, files, repositories or workspaces.':
        'Vincule uma conta de acesso explicitamente. Isso não concede acesso a e-mails, arquivos, repositórios ou workspaces.',
    'Your password and MFA remain available. Account changes require recent password confirmation.':
        'Sua senha e MFA continuam disponíveis. Alterações exigem confirmação recente da senha.',
    Connected: 'Conectada',
    'Connected · Sign-in disabled':
        'Conectada · Acesso pelo provedor desativado',
    'Not connected': 'Não conectada',
    'Not configured or disabled': 'Não configurado ou desativado',
    'Connect account': 'Conectar conta',
    'Disconnect account': 'Desconectar conta',
    'User authentication': 'Autenticação de usuários',
    'Installation settings. Sign-in permissions are separate from connector access. Password login stays available.':
        'Configurações da instalação. Permissões de acesso são separadas dos conectores. O login por senha continua disponível.',
    'Enable sign-in': 'Habilitar acesso',
    'Client secret': 'Segredo do cliente',
    'Secret saved. Leave blank to preserve it.':
        'Segredo salvo. Deixe em branco para preservá-lo.',
    'No secret saved. Enter it only here; never in chat.':
        'Nenhum segredo salvo. Informe-o somente aqui, nunca no chat.',
    'Exact callback URLs': 'URLs exatas de retorno',
    'Planned hosting · Deployment and HTTPS not verified':
        'Hospedagem planejada · Deploy e HTTPS não verificados',
    'Local development': 'Desenvolvimento local',
    'Identity scopes: openid, profile, email. No Drive or Gmail access.':
        'Escopos de identidade: openid, profile, email. Sem acesso ao Drive ou Gmail.',
    'Identity scope: public profile only. No repository access or private email scope.':
        'Escopo de identidade: somente perfil público. Sem acesso a repositórios ou escopo de e-mail privado.',
    'Save authentication settings': 'Salvar configurações de autenticação',
    'Account connected.': 'Conta conectada.',
    'Account disconnected.': 'Conta desconectada.',
    'Authentication configuration saved.':
        'Configuração de autenticação salva.',
    'Keep at least one usable sign-in method. Confirm your password before making account changes.':
        'Mantenha pelo menos um método de acesso utilizável. Confirme sua senha antes de alterar as contas.',
    'This sign-in provider is unavailable. Use your password or contact the administrator.':
        'Este provedor de acesso está indisponível. Use sua senha ou contate o administrador.',
    'This sign-in request expired or was already used. Start again.':
        'Esta solicitação de acesso expirou ou já foi usada. Comece novamente.',
    'Authorization was cancelled. Your password login is still available.':
        'A autorização foi cancelada. Seu login por senha continua disponível.',
    'This provider account is not connected. Sign in with your password or accept your invitation, then connect it in Settings.':
        'Esta conta do provedor não está conectada. Entre com sua senha ou aceite seu convite e depois conecte a conta em Configurações.',
    'This identity is already connected. Disconnect your current identity first or use another provider account.':
        'Esta identidade já está conectada. Desconecte primeiro a identidade atual ou use outra conta do provedor.',
    'Provider authentication failed. No account was changed. Try starting again or use your password.':
        'A autenticação com o provedor falhou. Nenhuma conta foi alterada. Comece novamente ou use sua senha.',
    'Configuration changed. Refresh this page before saving.':
        'A configuração mudou. Atualize a página antes de salvar.',
    'Client ID and secret are required before enabling sign-in.':
        'Informe o ID e o segredo do cliente antes de habilitar o acesso.',
    Projects: 'Projetos',
    'Assistant marketplace': 'Catálogo de assistentes',
    'Global knowledge library': 'Biblioteca global',
    'More modules will be available in later increments.':
        'Mais módulos serão disponibilizados nas próximas etapas.',
    'Open projects': 'Abrir projetos',
    'Chat with published project intelligence and authorized sources.':
        'Converse com inteligência publicada e fontes autorizadas.',
    'Coming later': 'Em breve',
    Unavailable: 'Indisponível',
    'Main navigation': 'Navegação principal',
    'Choose a workspace or open your settings.':
        'Escolha um workspace ou abra suas configurações.',
    'Collapse sidebar': 'Recolher barra lateral',
    'Expand sidebar': 'Expandir barra lateral',
    'Open navigation': 'Abrir navegação',
    'Close navigation': 'Fechar navegação',
    'Private access · By invitation': 'Acesso privado · Por convite',
    'Welcome back': 'Boas-vindas de volta',
    'Access your private workspace. Accounts are invitation-only.':
        'Acesse seu workspace privado. Contas são criadas por convite.',
    'Forgot password?': 'Esqueceu sua senha?',
    'Remember me': 'Lembrar de mim',
    'Show password': 'Mostrar senha',
    'Hide password': 'Ocultar senha',
    'Your workspaces': 'Seus workspaces',
    'Open workspace': 'Abrir workspace',
    'No workspace access yet': 'Você ainda não tem acesso a um workspace',
    'Ask your administrator for an invitation to get started.':
        'Peça um convite ao administrador para começar.',
    'A shared space for your team. Manage access and prepare for what comes next.':
        'Um espaço compartilhado para sua equipe. Gerencie os acessos e prepare os próximos passos.',
    'Room for your next idea': 'Espaço para sua próxima ideia',
    'Chat, assistants and knowledge will live here. For now, you can organize your workspace and invite your team.':
        'Conversas, assistentes e conhecimento estarão aqui. Por enquanto, organize seu workspace e convide sua equipe.',
    'Chat is not available yet': 'O chat ainda não está disponível',
    'Workspace records': 'Registros do workspace',
    Members: 'Membros',
    Member: 'Membro',
    Administrator: 'Administrador',
    'Revoke access': 'Revogar acesso',
    'Revoke access?': 'Revogar acesso?',
    'This member will lose access to the tenant and its workspaces.':
        'Este membro perderá o acesso à organização e aos seus workspaces.',
    'Send a private invitation to join this workspace.':
        'Envie um convite privado para participar deste workspace.',
    'Workspace access is managed by your administrator.':
        'O acesso aos workspaces é gerenciado pelo administrador.',
    'Operator access': 'Acesso de operador',
    'Identity verified': 'Identidade verificada',
    'Your operator session meets the MFA and recent authentication requirements.':
        'Sua sessão de operador atende aos requisitos de MFA e autenticação recente.',
    'Installation controls will be added in future milestones.':
        'Os controles da instalação serão adicionados nas próximas etapas.',
    'Manage your two-factor authentication settings':
        'Gerencie a autenticação em duas etapas',
    'Setup key': 'Chave de configuração',
    'Copy setup key': 'Copiar chave de configuração',
    Close: 'Fechar',
    'Two-factor authentication enabled': 'Autenticação em duas etapas ativada',
    'Two-factor authentication is now enabled. Scan the QR code or enter the setup key in your authenticator app.':
        'A autenticação em duas etapas está ativada. Escaneie o QR ou informe a chave no seu aplicativo autenticador.',
    'Enter the 6-digit code from your authenticator app':
        'Informe o código de 6 dígitos do seu aplicativo autenticador',
    'To finish enabling two-factor authentication, scan the QR code or enter the setup key in your authenticator app':
        'Para concluir a ativação, escaneie o QR ou informe a chave no aplicativo autenticador',
    'View recovery codes': 'Ver códigos de recuperação',
    'Hide recovery codes': 'Ocultar códigos de recuperação',
    Copy: 'Copiar',
    Copied: 'Copiado',
    Loading: 'Carregando',
    Saved: 'Salvo',
    'Saved.': 'Salvo.',

    Password: 'Senha',
    'Confirm password': 'Confirmar senha',
    Email: 'E-mail',
    'Email address': 'E-mail',
    Name: 'Nome',
    Save: 'Salvar',
    Continue: 'Continuar',
    Back: 'Voltar',
    Confirm: 'Confirmar',
    Cancel: 'Cancelar',
    'Log out': 'Sair',
    'Log in': 'Entrar',
    'log in': 'entrar',
    'Or, return to': 'Ou volte para',
    'or you can': 'ou você pode',
    'Current password': 'Senha atual',
    'New password': 'Nova senha',
    Profile: 'Perfil',
    Security: 'Segurança',
    Appearance: 'Aparência',
    Settings: 'Configurações',
    'Profile settings': 'Configurações de perfil',
    'Security settings': 'Configurações de segurança',
    'Appearance settings': 'Configurações de aparência',
    'Update password': 'Atualizar senha',
    'Profile information': 'Informações do perfil',
    'Email verification': 'Verificação de e-mail',
    'Resend verification email': 'Reenviar e-mail de verificação',
    'Email password reset link': 'Enviar link de redefinição',
    'Reset password': 'Redefinir senha',
    'Forgot password': 'Esqueceu sua senha',
    'Confirm your password': 'Confirme sua senha',
    'Please verify your email address by clicking on the link we just emailed to you.':
        'Verifique seu e-mail. Use o botão abaixo para solicitar o link de verificação.',
    'A new verification link has been sent to the email address you provided during registration.':
        'Um novo link de verificação foi enviado ao seu e-mail.',
    'A new verification link has been sent to your email address.':
        'Um novo link de verificação foi enviado ao seu e-mail.',
    'Click here to re-send the verification email.':
        'Clique para reenviar o e-mail de verificação.',
    'Enter your email to receive a password reset link':
        'Informe seu e-mail para receber um link de redefinição',
    'Please enter your new password below': 'Informe sua nova senha abaixo',
    'This is a secure area of the application. Please confirm your password before continuing.':
        'Esta é uma área restrita. Confirme sua senha para continuar.',
    'Manage your profile and account settings':
        'Gerencie seu perfil e as configurações da conta',
    'Update your name and email address': 'Atualize seu nome e e-mail',
    'Ensure your account is using a long, random password to stay secure':
        'Use uma senha longa e aleatória para proteger sua conta',
    "Update your account's appearance settings":
        'Atualize a aparência da sua conta',
    'Two-factor authentication': 'Autenticação em duas etapas',
    'Two-Factor Authentication': 'Autenticação em duas etapas',
    'Authentication code': 'Código de autenticação',
    'Recovery code': 'Código de recuperação',
    'Enter recovery code': 'Informe um código de recuperação',
    'Enter the authentication code provided by your authenticator application.':
        'Informe o código gerado pelo seu aplicativo autenticador.',
    'Please confirm access to your account by entering one of your emergency recovery codes.':
        'Confirme o acesso com um dos seus códigos de recuperação.',
    'login using an authentication code':
        'entrar com um código de autenticação',
    'login using a recovery code': 'entrar com um código de recuperação',
    'Enable 2FA': 'Ativar autenticação em duas etapas',
    'Disable 2FA': 'Desativar autenticação em duas etapas',
    'Continue setup': 'Continuar configuração',
    Enabled: 'Ativada',
    Disabled: 'Desativada',
    'Enable two-factor authentication': 'Ativar autenticação em duas etapas',
    'Verify authentication code': 'Verificar código de autenticação',
    'When you enable two-factor authentication, you will be prompted for a secure pin during login. This pin can be retrieved from a TOTP-supported application on your phone.':
        'Ao ativar a autenticação em duas etapas, o login exigirá um código temporário gerado pelo aplicativo autenticador.',
    'You will be prompted for a secure, random pin during login, which you can retrieve from the TOTP-supported application on your phone.':
        'O login exigirá um código temporário do aplicativo autenticador.',
    'or, enter the code manually': 'ou informe o código manualmente',
    '2FA recovery codes': 'Códigos de recuperação',
    'Regenerate codes': 'Gerar novos códigos',
    'Recovery codes let you regain access if you lose your 2FA device. Store them in a secure password manager.':
        'Os códigos de recuperação permitem recuperar o acesso se perder seu autenticador. Guarde-os em um gerenciador de senhas seguro.',
    Warning: 'Atenção',
    'Delete account': 'Excluir conta',
    'Delete your account and all of its resources':
        'Exclua sua conta e os recursos associados',
    'Please proceed with caution, this cannot be undone.':
        'Prossiga com cuidado: esta ação não pode ser desfeita.',
    'Are you sure you want to delete your account?':
        'Tem certeza de que deseja excluir sua conta?',
    'Once your account is deleted, all of its resources and data will also be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.':
        'A exclusão da conta é permanente. Informe sua senha para confirmar a exclusão.',
    Light: 'Claro',
    Dark: 'Escuro',
    System: 'Sistema',
};
const sourceMessages: Record<string, string> = {
    transcription_duration_receipt_mismatch:
        'The provider receipt reports less audio than the supplied segment. Its known usage is recorded, but coverage requires review; later segments were not sent.',
    transcription_http_400:
        'The transcription provider rejected the request. Ask an administrator to review the supported audio and language settings. No automatic retry.',
    transcription_http_401:
        'The transcription provider did not authorize this request. Ask an administrator to review the saved connection.',
    transcription_http_403:
        'The transcription provider did not authorize this request. Ask an administrator to review the saved connection.',
    transcription_http_404:
        'The configured transcription model or endpoint was not available to this account. Ask an administrator to review it.',
    transcription_http_413:
        'The provider rejected the audio size. Review the prepared segment limits with an administrator.',
    transcription_http_422:
        'The provider rejected the audio or language parameters. Ask an administrator to review the configuration.',
    transcription_http_429:
        'The provider limited this request. Review account capacity before an explicit new action; nothing is retried automatically.',
    transcription_http_500:
        'The provider response did not establish a reliable outcome. Keep the reservation for review and do not resend.',
    transcription_http_502:
        'The provider response did not establish a reliable outcome. Keep the reservation for review and do not resend.',
    transcription_http_503:
        'The provider response did not establish a reliable outcome. Keep the reservation for review and do not resend.',
    transcription_response_invalid:
        'The provider returned an invalid transcript. Any known usage was preserved for accounting; do not automatically resend.',
    transcription_not_available:
        'No transcript is available for this operation.',
    transcription_cancelled:
        'The transcription was stopped before this segment was sent.',

    recording_state_queued: 'Queued',
    recording_state_ready: 'Ready — not yet sent',
    recording_state_preparing: 'Local audio preparation',
    recording_state_processing: 'Transcription in progress',
    recording_state_sending: 'Waiting for the provider receipt',
    recording_state_completed: 'Transcription received',
    recording_state_partial: 'Partial transcription',
    recording_state_failed: 'Processing failed',
    recording_state_reconciling:
        'Outcome uncertain — administrator review required',
    recording_state_cancelling: 'Stop requested',
    recording_state_cancelled: 'Stopped',
    recording_state_expired: 'Retention expired',
    transcription_not_configured:
        'Recording transcription is disabled. Ask an administrator to configure its separate spending policy in API Integrations.',
    transcription_worker_unavailable:
        'The offline audio processor or transcription worker is unavailable. Your draft is preserved; try preparation when the service is ready.',
    transcription_file_limit:
        'Use a supported audio file of at most 200,000,000 bytes. A recording must decode completely within 60 minutes.',
    transcription_audio_format_or_duration:
        'The audio could not be fully decoded within the supported format and 60-minute limit. Convert it to an audio-only supported format or split it; no provider request was sent.',
    transcription_language_unsupported:
        'Choose automatic detection or a language offered for this transcription model. No translation is performed.',
    transcription_not_ready:
        'The prepared recording is unavailable or expired. Check its status; no automatic provider retry.',
    transcription_expired:
        'The prepared recording is unavailable or expired. Check its status; no automatic provider retry.',
    transcription_preparation_failed:
        'The audio could not be fully decoded within the supported format and 60-minute limit. Convert it to an audio-only supported format or split it; no provider request was sent.',
    transcription_coverage_invalid:
        'Audio integrity or coverage validation failed before dispatch. Ask an administrator to review the recording.',
    transcription_source_integrity:
        'Audio integrity or coverage validation failed before dispatch. Ask an administrator to review the recording.',
    transcription_storage_boundary:
        'Audio integrity or coverage validation failed before dispatch. Ask an administrator to review the recording.',
    transcription_storage_limit:
        'This recording scope has reached its private storage limit. Wait for retention cleanup or ask an administrator to review capacity.',
    voice_no_speech:
        'The source has no detectable audio signal. Check the recording before transcribing.',
    voice_usage_unknown:
        'The provider did not return a usable usage receipt. Available text is preserved and the reservation remains for reconciliation; do not resend.',
    processing_outcome_unknown:
        'The provider did not return a usable usage receipt. Available text is preserved and the reservation remains for reconciliation; do not resend.',
    transcription_previous_segment_incomplete:
        'The previous segment did not complete. This later segment was not sent.',
    processing_budget_exhausted:
        'The configured transcription allowance cannot cover the whole recording, including overlap and rounding. Ask an administrator to review the exact reservation shown above.',
    processing_configuration_changed:
        'Provider configuration changed before dispatch. Review the saved integration; nothing is retried automatically.',

    csv_correct_invalid_rows:
        'Correct invalid rows and upload a new CSV before confirming.',
    csv_state_ready: 'Ready for invitation',
    csv_state_duplicate_skipped: 'Duplicate skipped',
    csv_state_already_scoped: 'Member or pending invitation in this workspace',
    csv_state_invalid: 'Invalid row',
    csv_state_queued: 'Queued',
    csv_state_sending: 'Send started — awaiting receipt',
    csv_state_sent: 'Email accepted by transport',
    csv_state_uncertain: 'Uncertain delivery outcome',
    csv_state_blocked: 'Send blocked',
    csv_authorization_expired:
        'Authorization expired or was revoked. No email was sent.',
    csv_delivery_uncertain:
        'Email delivery outcome could not be confirmed. Review before sending again.',
    csv_column_count: 'Incorrect number of columns.',
    csv_invalid_email: 'Invalid email address.',
    csv_name_too_long: 'Name exceeds 120 characters.',
    csv_member_only: 'Only the member role is accepted.',
    csv_duplicate_email: 'Repeated email in this file.',
    csv_policy_required: 'Choose a delimiter and duplicate policy.',
    csv_file_too_large: 'CSV exceeds 1 MiB.',
    csv_utf8_required: 'Use UTF-8 without null characters.',
    csv_rows_exceeded: 'CSV exceeds 500 rows.',
    csv_malformed_quotes: 'Invalid CSV quoting.',
    csv_header_required: 'CSV requires a header.',
    csv_columns_invalid: 'Use email and optionally name and role.',
    csv_rows_required: 'Include at least one row.',
    csv_line_endings: 'Use LF or CRLF line endings.',

    affiliate_scope_disabled:
        'Affiliation is disabled in this scope. An authorized administrator can enable it above.',
    affiliate_complete_rule_before_activation:
        'Complete an effective commission rule and payment account before activating this program.',
    affiliate_stale_version:
        'This record changed. Reload to review the current version before saving again.',
    affiliate_account_frozen_after_purchase:
        'The payment account cannot change after a purchase has been recorded.',
    affiliate_event_conflict:
        'This event key was already used for different information. No duplicate was recorded.',
    affiliate_transition_not_allowed:
        'This commission transition is not permitted.',
    affiliate_user_association_retained:
        'An existing affiliate account association cannot be replaced.',
    affiliate_percentage_range: 'The percentage must be between 0 and 100.',
    affiliate_currency_precision:
        'Use the decimal precision supported by the selected currency.',
};
export type LocaleCatalog = CatalogData;
export function useLocales() {
    const { catalog } = useContext(UiLocalizationContext);
    return (
        catalog?.languages ??
        Object.values(shippedLanguages).filter((l) => l.enabled)
    );
}
export function useT(namespace = 'community') {
    const { locale, catalog } = useContext(UiLocalizationContext);
    return useCallback(
        (
            value: string,
            legacyPortuguese?: string,
            variables?: Record<string, string | number>,
        ) => {
            const source = sourceMessages[value] ?? value;
            const translated = catalogText(
                catalog,
                namespace,
                value,
                legacyPortuguese,
            );
            const text =
                translated ??
                (locale === 'pt_BR'
                    ? (legacyPortuguese ?? pt[source] ?? source)
                    : source);
            return variables ? replaceVariables(text, variables) : text;
        },
        [locale, catalog, namespace],
    );
}

export function useLocale() {
    const { locale } = useContext(UiLocalizationContext);
    return intlLocale(locale);
}
