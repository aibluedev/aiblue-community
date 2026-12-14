export type ComposerKey = {
    key: string;
    shiftKey: boolean;
    isComposing: boolean;
    keyCode: number;
};
/** Mobile keeps a newline key; send always remains an accessible explicit button. */
export function shouldSendOnEnter(
    key: ComposerKey,
    desktop: boolean,
    overlayOpen: boolean,
): boolean {
    return (
        desktop &&
        !overlayOpen &&
        key.key === 'Enter' &&
        !key.shiftKey &&
        !key.isComposing &&
        key.keyCode !== 229
    );
}
