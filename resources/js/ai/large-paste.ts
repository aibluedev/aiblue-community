/** UTF-16 matches the textarea's maxlength; never trim or normalize clipboard text. */
export const COMPOSER_LIMIT = 6000;
export function needsPasteAttachment(
    text: string,
    draft: string,
    selectionStart: number,
    selectionEnd: number,
): boolean {
    return (
        text.length > COMPOSER_LIMIT ||
        text.split(/\r\n|\r|\n/).length >= 200 ||
        draft.length - (selectionEnd - selectionStart) + text.length >
            COMPOSER_LIMIT
    );
}
export function pastedTextFile(text: string, id: string): File {
    return new File([text], `pasted-text-${id}.md`, {
        type: 'text/markdown;charset=utf-8',
        endings: 'transparent',
    });
}
