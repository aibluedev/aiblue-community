import { useT } from '@/platform/i18n';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { googlePresentationAttributeAllowed } from './google-presentation-policy';
import { searchPresentationState } from './search-presentation-state';

/** Google suggestions have their own strictly validated, scoped DOM. Never execute provider scripts. */
export default function SearchPresentation({
    html,
    children,
    historyText = '',
    expiresAt,
    pending = false,
    citations = [],
}: {
    html: string | null;
    pt: boolean;
    children?: ReactNode;
    historyText?: string;
    expiresAt?: number | null;
    pending?: boolean;
    citations?: { url: string; title: string }[];
}) {
    const translateUi = useT();
    const host = useRef<HTMLDivElement>(null);
    const [acceptedHtml, setAcceptedHtml] = useState<string | null>(null);
    const [expired, setExpired] = useState(false);
    useEffect(() => {
        setExpired(!!expiresAt && expiresAt * 1000 <= Date.now());
        if (!expiresAt) return;
        const timer = setTimeout(
            () => setExpired(true),
            Math.max(0, expiresAt * 1000 - Date.now()),
        );
        return () => clearTimeout(timer);
    }, [expiresAt]);
    const { liveHtml, valid } = searchPresentationState(
        html,
        acceptedHtml,
        expiresAt,
        expired,
        Date.now(),
    );
    useEffect(() => {
        setAcceptedHtml(null);
        if (!host.current) return;
        const root =
            host.current.shadowRoot ??
            host.current.attachShadow({ mode: 'open' });
        root.replaceChildren();
        if (!liveHtml) return;
        const doc = new DOMParser().parseFromString(liveHtml, 'text/html');
        const allowed = new Set([
            'DIV',
            'SPAN',
            'A',
            'STYLE',
            'SVG',
            'PATH',
            'G',
            'CIRCLE',
            'RECT',
            'IMG',
        ]);
        let safe = liveHtml.length <= 64000;
        for (const el of doc.querySelectorAll('*')) {
            if (['HTML', 'HEAD', 'BODY'].includes(el.tagName)) continue;
            if (!allowed.has(el.tagName.toUpperCase())) {
                safe = false;
                break;
            }
            for (const attr of el.attributes) {
                if (!googlePresentationAttributeAllowed(attr.name, attr.value))
                    safe = false;
                if (
                    ['href', 'src'].includes(attr.name) &&
                    !/^https:\/\//i.test(attr.value)
                )
                    safe = false;
                if (
                    attr.name === 'src' &&
                    !/^https:\/\/[^/]*\b(gstatic\.com|google\.com)\//i.test(
                        attr.value,
                    )
                )
                    safe = false;
            }
            if (
                el.tagName === 'STYLE' &&
                /\\|@(?!media|supports)|image-set|https?:|\/\/|url\s*\(|expression\s*\(/i.test(
                    el.textContent ?? '',
                )
            )
                safe = false;
            if (
                el.getAttribute('style') &&
                /\\|@(?!media|supports)|image-set|https?:|\/\/|url\s*\(|expression\s*\(/i.test(
                    el.getAttribute('style')!,
                )
            )
                safe = false;
            if (
                ['fill', 'stroke'].some((a) =>
                    /url\s*\(|\\/i.test(el.getAttribute(a) ?? ''),
                )
            )
                safe = false;
            if (el.tagName === 'A') {
                el.setAttribute('target', '_blank');
                el.setAttribute('rel', 'noopener noreferrer');
            }
        }
        if (!safe) {
            setAcceptedHtml(null);
            return;
        }
        setAcceptedHtml(liveHtml);
        for (const node of [...doc.head.childNodes, ...doc.body.childNodes])
            root.append(document.importNode(node, true));
    }, [liveHtml]);
    return (
        <section
            className="mt-4 [contain:content]"
            aria-label={translateUi(
                'Google Search suggestions',
                'Sugestões do Google Search',
            )}
        >
            {!valid && (
                <>
                    {historyText && (
                        <div className="whitespace-pre-wrap text-foreground">
                            {historyText}
                        </div>
                    )}
                    <p
                        role="status"
                        className="mt-2 text-sm text-muted-foreground"
                    >
                        {pending && !liveHtml
                            ? translateUi(
                                  'Waiting for search presentation. Generation is still in progress.',
                                  'Aguardando a apresentação da pesquisa. A execução está em andamento.',
                              )
                            : translateUi(
                                  'Original Google suggestions are unavailable for display. The local delivery-buffer lifetime is application policy, not generation expiry. Available text is shown as history only, without links. Execution and usage status are separate; nothing is resent automatically.',
                                  'As sugestões originais do Google não estão disponíveis para exibição. O prazo do buffer local é uma política do aplicativo, não uma expiração da geração. O texto disponível é mostrado somente como histórico, sem links. Confira separadamente o estado da execução e do uso; nada será reenviado automaticamente.',
                              )}
                    </p>
                </>
            )}
            {valid && children}
            {valid && citations.length > 0 && (
                <ul
                    aria-label={translateUi(
                        'Google search sources',
                        'Fontes da pesquisa Google',
                    )}
                    className="my-2 flex flex-wrap gap-2 text-xs"
                >
                    {[
                        ...new Map(
                            citations
                                .filter((c) =>
                                    /^https?:\/\/[^\s<>]+$/i.test(c.url),
                                )
                                .map((c) => [c.url, c]),
                        ).values(),
                    ].map((c) => (
                        <li key={c.url}>
                            <a
                                className="underline"
                                href={c.url}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                {c.title}
                            </a>
                        </li>
                    ))}
                </ul>
            )}
            <div ref={host} />
        </section>
    );
}
