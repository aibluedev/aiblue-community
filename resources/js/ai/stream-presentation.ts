/** Presentation of received text only; never buffers receipts, Stop or dispatch. */
export class StreamPresentation {
    static readonly catchUpMs = 240;

    private received: string;
    private shown: string;
    private deadline: number | null = null;
    private sampledAt: number;

    constructor(text: string, now: number) {
        this.received = this.shown = text;
        this.sampledAt = now;
    }

    receive(text: string, now: number, immediate = false): string {
        if (immediate || !text.startsWith(this.received)) {
            this.received = this.shown = text;
            this.deadline = null;
            this.sampledAt = now;
            return this.shown;
        }
        this.received = text;
        if (this.shown !== text && this.deadline === null) {
            this.sampledAt = now;
            this.deadline = now + StreamPresentation.catchUpMs;
        }
        return this.shown;
    }

    advance(now: number): string {
        if (this.deadline === null) return this.shown;
        const elapsed = Math.max(0, now - this.sampledAt);
        const remainingMs = Math.max(0, this.deadline - this.sampledAt);
        const fraction =
            remainingMs === 0 ? 1 : Math.min(1, elapsed / remainingMs);
        const before = this.shown.length;
        let end =
            before + Math.floor((this.received.length - before) * fraction);
        // Do not split a UTF-16 surrogate pair at the display boundary.
        if (
            end > 0 &&
            end < this.received.length &&
            /[\uD800-\uDBFF]/u.test(this.received[end - 1])
        )
            end--;
        this.shown = this.received.slice(0, end);
        // Retain fractional time when no character could be displayed yet.
        if (fraction === 1 || end > before) this.sampledAt = now;
        if (this.shown === this.received) this.deadline = null;
        return this.shown;
    }

    pending(): boolean {
        return this.shown !== this.received;
    }
}
