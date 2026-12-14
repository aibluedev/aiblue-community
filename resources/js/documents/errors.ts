import { humanError } from '@/ai/api';
export function documentError(e: unknown, pt: boolean): string {
    const code = e instanceof Error ? e.message : 'request_failed';
    const messages: Record<string, [string, string]> = {
        document_selection_not_in_response: [
            'This selection is not part of the response. Select its text again or convert the full response.',
            'A seleção não corresponde à resposta. Selecione o texto novamente ou converta a resposta inteira.',
        ],
        document_changed_in_another_tab: [
            'Another tab changed this document. Your draft is preserved. Compare/reload the server version or save a separate copy.',
            'Outra aba alterou este documento. Seu rascunho foi preservado. Compare/carregue a versão do servidor ou salve uma cópia separada.',
        ],
        save_document_before_attaching: [
            'Save this working copy to Documents before attaching or publishing it. It remains private.',
            'Salve este rascunho em Documentos antes de anexar ou publicar. Ele continua privado.',
        ],
        document_not_requested: [
            'This response was not requested as a document. Use Open in Canvas after it completes.',
            'Esta resposta não foi solicitada como documento. Use Abrir no Canvas após a conclusão.',
        ],
        document_request_conflict: [
            'This save key belongs to different content. Keep your draft and reload the document status.',
            'Esta chave de salvamento pertence a outro conteúdo. Mantenha o rascunho e carregue o estado do documento.',
        ],
        document_text_limit: [
            'Editable text is limited to 128 KB of UTF-8. Split the document; no text was truncated.',
            'O texto editável tem limite de 128 KB em UTF-8. Divida o documento; nenhum texto foi cortado.',
        ],
        document_generation_incomplete: [
            'The generation did not produce a complete document. The response remains in Chat.',
            'A geração não produziu um documento completo. A resposta permanece no Chat.',
        ],
        document_generation_empty: [
            'The completed response contains no document text.',
            'A resposta concluída não contém texto de documento.',
        ],
        document_export_failed: [
            'This revision could not be converted. The saved Markdown remains available.',
            'Não foi possível converter esta revisão. O Markdown salvo continua disponível.',
        ],
        document_export_unavailable: [
            'The document converter is unavailable. Try again later.',
            'O conversor de documentos está indisponível. Tente novamente mais tarde.',
        ],
        document_export_busy: [
            'The converter is processing another revision. Try again shortly.',
            'O conversor está processando outra revisão. Tente novamente em instantes.',
        ],
        document_export_unsupported_text: [
            'This revision contains text the selected format cannot represent. Export Markdown to keep the exact text.',
            'Esta revisão contém texto que o formato selecionado não pode representar. Exporte Markdown para manter o texto exato.',
        ],
        document_storage_limit: [
            'This project has reached its retained revision storage limit. Contact the administrator; nothing was deleted.',
            'Este projeto atingiu o limite de armazenamento das versões. Contate o administrador; nada foi excluído.',
        ],
        document_count_limit: [
            'This project has reached its document limit, including private drafts and trash.',
            'Este projeto atingiu o limite de documentos, incluindo rascunhos privados e lixeira.',
        ],
        document_revision_limit: [
            'This document has reached its retained revision limit. Save a separate document to continue.',
            'Este documento atingiu o limite de versões retidas. Salve um documento separado para continuar.',
        ],
        document_folder_unavailable_or_cycle: [
            'That folder is unavailable or would create a cycle. Choose an active folder in this project.',
            'Esta pasta está indisponível ou criaria um ciclo. Escolha uma pasta ativa deste projeto.',
        ],
        document_folder_depth_limit: [
            'Folders support up to eight levels. Choose a shallower parent folder.',
            'As pastas permitem até oito níveis. Escolha uma pasta superior menos profunda.',
        ],
        document_folder_limit: [
            'This project has reached its folder limit.',
            'Este projeto atingiu o limite de pastas.',
        ],
        invalid_folder_name: [
            'Use a folder name without slashes or traversal segments.',
            'Use um nome de pasta sem barras ou segmentos de caminho.',
        ],
        uploaded_file_is_not_editable: [
            'Uploaded originals are read-only. Create a separate editable document; PDF/binary editing is unavailable.',
            'Os originais enviados são somente leitura. Crie um documento editável separado; edição de PDF/binários indisponível.',
        ],
        document_integrity_failed: [
            'This stored version failed its integrity check. Ask an administrator to inspect storage; it was not exported.',
            'Esta versão falhou na verificação de integridade. Peça ao administrador para conferir o armazenamento; ela não foi exportada.',
        ],
        save_document_to_project_before_publishing: [
            'Save/share this draft to the project before explicitly publishing it as knowledge.',
            'Salve/compartilhe este rascunho no projeto antes de publicá-lo explicitamente como conhecimento.',
        ],
        grounded_result_document_reuse_unavailable: [
            'Google-grounded output has reuse restrictions and cannot be collected into this project library. You can copy the individual response.',
            'Resultados fundamentados pelo Google têm restrições de reutilização e não podem ser coletados nesta biblioteca. Você pode copiar a resposta individual.',
        ],
        response_not_completed: [
            'Wait for the assistant response to complete before creating a document.',
            'Aguarde a conclusão da resposta antes de criar um documento.',
        ],
        document_upload_preparation_pending: [
            'Wait for the uploaded original to finish text preparation before attaching or publishing it.',
            'Aguarde o término da preparação do original antes de anexar ou publicar.',
        ],
        document_upload_preparation_failed: [
            'The original is preserved, but extraction failed. Replace it before attaching or publishing.',
            'O original foi preservado, mas a extração falhou. Substitua-o antes de anexar ou publicar.',
        ],
        document_has_no_text: [
            'Add nonempty text before attaching or publishing this document.',
            'Adicione texto antes de anexar ou publicar este documento.',
        ],
        document_copy_failed: [
            'Could not access the clipboard. Select the response text and copy it manually.',
            'Não foi possível acessar a área de transferência. Selecione o texto e copie manualmente.',
        ],
        document_link_invalid: [
            'Use a complete http:// or https:// link.',
            'Use um link completo http:// ou https://.',
        ],
        'Failed to fetch': [
            'Connection failed. Your draft stays on this device and the last accepted revision remains on the server. Retry saving when connected.',
            'Falha de conexão. O rascunho fica neste dispositivo e a última versão aceita permanece no servidor. Tente salvar quando houver conexão.',
        ],
    };
    return messages[code]?.[pt ? 1 : 0] ?? humanError(code, pt);
}
