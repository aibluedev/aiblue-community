type Status = {
    state: string;
    cancel_requested?: boolean;
    display_state?: string;
    error_code?: string | null;
};
export function isGenerating(run: Status | null | undefined): boolean {
    return (
        !!run &&
        !run.cancel_requested &&
        ['queued', 'running', 'cancelling'].includes(run.state)
    );
}
export function isStopped(run: Status | null | undefined): boolean {
    return (
        !!run &&
        (run.cancel_requested === true ||
            run.state === 'cancelled' ||
            run.display_state === 'stopped')
    );
}

export function isInterrupted(run: Status | null | undefined): boolean {
    return (
        !!run &&
        !isStopped(run) &&
        (run.state === 'reconciling' ||
            run.error_code === 'operator_resolved_unknown_outcome')
    );
}

type Message = { id: string; role: string; content: string; run_id: string };
type DisplayMessage = Message & { partial?: boolean };

export function chatMessages(
    messages: Message[],
    runs: (Status & { id: string; output: string })[],
): DisplayMessage[] {
    const saved = new Set(
        messages
            .filter((message) => message.role === 'assistant')
            .map((message) => message.run_id),
    );
    const partial = new Map(
        runs
            .filter(
                (run) => isInterrupted(run) && run.output && !saved.has(run.id),
            )
            .map((run): [string, DisplayMessage] => [
                run.id,
                {
                    id: `partial-${run.id}`,
                    role: 'assistant',
                    content: run.output,
                    run_id: run.id,
                    partial: true,
                },
            ]),
    );
    return messages.flatMap((message) => {
        const answer =
            message.role === 'user' ? partial.get(message.run_id) : undefined;
        return answer ? [message, answer] : [message];
    });
}
