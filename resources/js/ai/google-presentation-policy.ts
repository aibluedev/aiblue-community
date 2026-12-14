/** Restricted attribute surface for the isolated provider widget; never event handlers. */
export function googlePresentationAttributeAllowed(
    name: string,
    value: string,
): boolean {
    if (/^(fill-rule|clip-rule)$/i.test(name))
        return /^(nonzero|evenodd|inherit)$/i.test(value);
    return /^(class|style|href|src|target|rel|role|aria-[a-z-]+|alt|title|width|height|viewBox|xmlns|d|fill|stroke|stroke-width|cx|cy|r|x|y|rx|ry|opacity)$/i.test(
        name,
    );
}
