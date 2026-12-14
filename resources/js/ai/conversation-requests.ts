// A cancelled request may still resolve in a transport/cache. Only the latest generation may commit.
export class ConversationRequests {
    private sequence = 0;
    private controller: AbortController | null = null;

    cancel() {
        this.sequence++;
        this.controller?.abort();
    }

    async load<T>(
        request: (signal: AbortSignal) => Promise<T>,
        receive: (value: T) => void,
        reject: (error: unknown) => void,
    ) {
        this.cancel();
        const sequence = this.sequence;
        const controller = new AbortController();
        this.controller = controller;
        try {
            const value = await request(controller.signal);
            if (sequence === this.sequence && !controller.signal.aborted)
                receive(value);
        } catch (error) {
            if (sequence === this.sequence && !controller.signal.aborted)
                reject(error);
        }
    }
}
