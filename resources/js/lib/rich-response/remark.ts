import {
    richCandidates,
    type MarkdownNode,
    type RichBlock,
    type RichValidationCache,
} from './parse';

/** Reuses react-markdown's existing root AST; no second Markdown parser or recursive expansion. */
export function richRemark(
    source: string,
    assistant: boolean,
    register: (index: number, block: RichBlock) => void,
    cache?: RichValidationCache,
) {
    return function plugin() {
        return function transform(root: MarkdownNode) {
            if (!assistant) return;
            const candidates = richCandidates(source, root, 'assistant', cache);
            for (const [index, candidate] of candidates.entries()) {
                const node = root.children?.find(
                    (child) => child.position?.start.offset === candidate.start,
                ) as
                    | (MarkdownNode & {
                          data?: { hProperties?: Record<string, unknown> };
                      })
                    | undefined;
                if (!node) continue;
                node.data ??= {};
                node.data.hProperties ??= {};
                node.data.hProperties.dataRichIndex = index;
                register(index, candidate.block);
            }
        };
    };
}
