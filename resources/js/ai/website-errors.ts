/** Public, localized recovery only. Never echo an arbitrary HTTP/worker message. */
export function websiteError(code: string, pt: boolean): string {
    const t = (en: string, br: string) => (pt ? br : en);
    if (
        [
            'private_or_reserved_destination',
            'peer_address_mismatch',
            'unsupported_address_family',
        ].includes(code)
    )
        return t(
            'This address is not an allowed public destination. Choose a public website URL.',
            'Este endereço não é um destino público permitido. Escolha a URL de um site público.',
        );
    if (
        code.startsWith('robots_') ||
        ['site_noindex_restriction', 'http_access_denied'].includes(code)
    )
        return t(
            'The site restricts access or indexing within this crawl. Use an allowed page; access restrictions will not be bypassed.',
            'O site restringe acesso ou indexação nesta coleta. Use uma página permitida; as restrições de acesso serão respeitadas.',
        );
    if (
        [
            'page_byte_limit',
            'crawl_byte_limit',
            'crawl_text_limit',
            'html_node_limit',
        ].includes(code)
    )
        return t(
            'The page or collection exceeds its processing limit. Reduce the selected scope or choose a smaller page.',
            'A página ou coleta excede seu limite de processamento. Reduza o escopo selecionado ou escolha uma página menor.',
        );
    if (
        [
            'outside_selected_site',
            'outside_selected_path',
            'unsafe_redirect',
            'redirect_limit',
        ].includes(code)
    )
        return t(
            'A redirect or page is outside the permitted site/path or HTTPS policy. Use a direct URL within the selected scope.',
            'Um redirecionamento ou página está fora do site/caminho permitido ou da política HTTPS. Use uma URL direta dentro do escopo selecionado.',
        );
    if (
        ['website_settings_changed', 'website_request_id_reused'].includes(code)
    )
        return t(
            'The source changed in another request. Your input was preserved. Reload and review before trying again.',
            'A fonte mudou em outra solicitação. Seu texto foi preservado. Recarregue e revise antes de tentar novamente.',
        );
    if (code === 'website_already_exists_restore_instead')
        return t(
            'This website source already exists. Inspect it below or restore it from trash.',
            'Esta fonte de site já existe. Confira abaixo ou restaure-a da lixeira.',
        );
    if (code === 'website_preparation_in_progress')
        return t(
            'Preparation is still in progress. No second collection was started.',
            'A preparação ainda está em andamento. Uma segunda coleta não foi iniciada.',
        );
    if (
        ['website_preview_unavailable', 'website_selection_invalid'].includes(
            code,
        )
    )
        return t(
            'The selected preview is no longer usable. Refresh the source and explicitly choose its pages again. Nothing was sent to a model.',
            'A prévia selecionada não está mais disponível. Atualize a fonte e escolha as páginas novamente. Nada foi enviado a um modelo.',
        );
    if (code === 'website_source_limit')
        return t(
            'This project reached its website-source limit. Review existing sources or ask an administrator to review the configured limit.',
            'Este projeto atingiu seu limite de fontes de sites. Revise as fontes existentes ou peça ao administrador para conferir o limite configurado.',
        );
    if (
        [
            'website_worker_unavailable',
            'website_worker_receipt_invalid',
            'website_ingestion_failed',
            'website_indexing_failed',
            'website_worker_failed',
        ].includes(code)
    )
        return t(
            'Website preparation could not finish. Ask an administrator to check the website processor. An existing successful index is retained.',
            'A preparação do site não pôde terminar. Peça ao administrador para conferir o processador de sites. Um índice bem-sucedido existente é preservado.',
        );
    if (
        [
            'no_static_text',
            'unsupported_public_page_type',
            'unsupported_content_encoding',
            'unsupported_or_invalid_text_encoding',
        ].includes(code)
    )
        return t(
            'Readable static HTML/text was not obtained. Choose a supported public page; authenticated and JavaScript-only pages are unsupported.',
            'Não foi obtido HTML/texto estático legível. Escolha uma página pública compatível; páginas autenticadas ou dependentes de JavaScript não são suportadas.',
        );
    if (
        [
            'dns_unavailable',
            'http_transport_failed',
            'http_not_successful',
            'crawl_time_limit',
            'website_fetch_failed',
        ].includes(code)
    )
        return t(
            'The website fetch did not finish successfully. Review the URL and source status before explicitly refreshing it.',
            'A leitura do site não terminou com sucesso. Confira a URL e o estado da fonte antes de atualizá-la explicitamente.',
        );
    return t(
        'The website source was not updated. Review the public URL, scope, permission and stated limits. Your input was preserved.',
        'A fonte de site não foi atualizada. Revise a URL pública, o escopo, a permissão e os limites informados. Seu texto foi preservado.',
    );
}
