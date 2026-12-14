import SafeMarkdown from '@/ai/markdown';

/** Completed response card only. Canonical text remains intact; existing rich renderer validates fences. */
export default function ResponsePreview({ content }: { content: string }) {
    if (/^ {0,3}(?:`{3,}|~{3,})aiblue-rich[\t ]*$/m.test(content)) {
        return (
            <div className="max-h-28 overflow-hidden text-sm text-muted-foreground">
                <SafeMarkdown assistant>{content}</SafeMarkdown>
            </div>
        );
    }
    return (
        <p className="line-clamp-3 text-sm whitespace-pre-wrap text-muted-foreground">
            {content.slice(0, 500)}
        </p>
    );
}
