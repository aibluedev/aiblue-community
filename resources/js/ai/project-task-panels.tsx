import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';

type Panel = { title: string; url: string };

export function ProjectTaskPanels({
    panels,
    closeLabel,
}: {
    panels: Panel[];
    closeLabel: string;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const [panel, setPanel] = useState<Panel | null>(null);
    if (!panels.length) return null;

    return (
        <>
            {panels.map((action) => (
                <Button
                    key={action.url}
                    variant="outline"
                    size="sm"
                    onClick={() => {
                        setPanel(action);
                        dialog.current?.showModal();
                    }}
                >
                    {action.title}
                </Button>
            ))}
            <dialog
                ref={dialog}
                onClose={() => setPanel(null)}
                aria-label={panel?.title}
                className="fixed inset-0 m-auto w-[min(64rem,96vw)] overflow-hidden rounded-xl border bg-background p-0 text-foreground shadow-xl backdrop:bg-black/55"
            >
                <div className="flex items-center justify-between border-b px-4 py-2">
                    <strong>{panel?.title}</strong>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => dialog.current?.close()}
                    >
                        {closeLabel}
                    </Button>
                </div>
                {panel && (
                    <iframe
                        title={panel.title}
                        src={panel.url}
                        className="block h-[min(75dvh,50rem)] w-full border-0"
                    />
                )}
            </dialog>
        </>
    );
}
