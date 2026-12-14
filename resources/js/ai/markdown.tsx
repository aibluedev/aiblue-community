import { useChatTypography } from '@/hooks/use-chat-typography';
import CodeBlock from '@/components/code-block';
import RichPresentation from '@/components/chat/rich-response/presentation';
import { richRemark } from '@/lib/rich-response/remark';
import { RichValidationCache, type RichBlock } from '@/lib/rich-response/parse';
import { useLocale } from '@/platform/i18n';
import {
    isValidElement,
    memo,
    useCallback,
    useRef,
    type ReactNode,
} from 'react';
import Markdown from 'react-markdown';
import remarkGfm from 'remark-gfm';

/** No raw HTML, remote images, protocol-relative links, custom plugins or executable code. */
function SafeMarkdown({
    children,
    assistant = false,
}: {
    children: string;
    assistant?: boolean;
}) {
    const { style } = useChatTypography();
    const locale = useLocale();
    const renderBody = useCallback(
        (body: string) => <SafeMarkdown>{body}</SafeMarkdown>,
        [],
    );
    const validation = useRef<{
        source: string;
        assistant: boolean;
        cache: RichValidationCache;
    } | null>(null);
    validation.current ??= {
        source: children,
        assistant,
        cache: new RichValidationCache(),
    };
    if (
        !children.startsWith(validation.current.source) ||
        assistant !== validation.current.assistant
    ) {
        validation.current.cache.clear();
    }
    validation.current.source = children;
    validation.current.assistant = assistant;
    const admitted = new Map<number, RichBlock>();
    const plugin = richRemark(
        children,
        assistant,
        (index, block) => {
            admitted.set(index, block);
        },
        validation.current.cache,
    );
    return (
        <div className="chat-markdown" style={style}>
            <Markdown
                skipHtml
                remarkPlugins={[remarkGfm, plugin]}
                urlTransform={(url) =>
                    /^https?:\/\//i.test(url) || /^#[\w-]+$/.test(url)
                        ? url
                        : ''
                }
                components={{
                    code: ({ node: _node, ...props }) => <code {...props} />,
                    pre: ({ children: content }) => {
                        // Explicitly registered AST indices only, never a class or model-supplied attribute.
                        const child = isValidElement<{
                            node?: { properties?: { dataRichIndex?: unknown } };
                            children?: ReactNode;
                        }>(content)
                            ? content
                            : null;
                        const index =
                            child?.props.node?.properties?.dataRichIndex;
                        const block =
                            typeof index === 'number'
                                ? admitted.get(index)
                                : undefined;
                        return block ? (
                            <RichPresentation
                                block={block}
                                locale={locale}
                                markdown={renderBody}
                            />
                        ) : (
                            <CodeBlock>{content}</CodeBlock>
                        );
                    },
                    img: ({ alt }) => (
                        <span className="text-muted-foreground">
                            [{alt || 'image'}]
                        </span>
                    ),
                    a: ({ href, children }) =>
                        href ? (
                            <a
                                href={href}
                                target="_blank"
                                rel="noopener noreferrer"
                                referrerPolicy="no-referrer"
                            >
                                {children}
                            </a>
                        ) : (
                            <span>{children}</span>
                        ),
                    table: ({ children }) => (
                        <div className="max-w-full overflow-x-auto">
                            <table>{children}</table>
                        </div>
                    ),
                }}
            >
                {children}
            </Markdown>
        </div>
    );
}

/** Unchanged history does not reparse when a different message receives a token. */
export default memo(SafeMarkdown);
