import * as Dialog from '@radix-ui/react-dialog';
import { useEffect, useRef, type CSSProperties } from 'react';
import { useSidebar } from '@/components/ui/sidebar';
import PanelResizer from '@/components/ui/panel-resizer';
import { usePanelWidth } from '@/hooks/use-panel-width';
import { CANVAS_SPLIT_MIN, canvasBounds, clampWidth } from '@/lib/panel-width';
import { useT } from '@/platform/i18n';
import Canvas from './canvas';

export default function CanvasDock(props: React.ComponentProps<typeof Canvas>) {
    const { viewport, width: sidebarWidth, open, setCanvasOpen } = useSidebar();
    const t = useT();
    const split = viewport >= CANVAS_SPLIT_MIN;
    const available = viewport - (open ? sidebarWidth : 64);
    const initial = Math.round(available * 0.48);
    const [preferredWidth, setWidth] = usePanelWidth('canvas', 480);
    const bounds = canvasBounds(available);
    const width = clampWidth(preferredWidth, bounds.min, bounds.max);
    const panel = useRef<HTMLDivElement>(null);
    useEffect(() => {
        setCanvasOpen(true);
        return () => setCanvasOpen(false);
    }, [setCanvasOpen]);
    useEffect(() => {
        if (split || !panel.current) return;
        // Keep the same editor mounted across viewport changes. Switching Radix's
        // modal content implementation would remount it and discard editing state.
        const previousFocus = document.activeElement as HTMLElement | null;
        const inert: { element: HTMLElement; previous: boolean }[] = [];
        let child: HTMLElement = panel.current;
        while (child.parentElement && child.parentElement !== document.body) {
            for (const sibling of child.parentElement.children) {
                if (sibling !== child && sibling instanceof HTMLElement) {
                    inert.push({ element: sibling, previous: sibling.inert });
                    sibling.inert = true;
                }
            }
            child = child.parentElement;
        }
        panel.current
            .querySelector<HTMLButtonElement>('#canvas-close')
            ?.focus({ preventScroll: true });
        return () => {
            for (const entry of inert) entry.element.inert = entry.previous;
            if (previousFocus?.isConnected)
                previousFocus.focus({ preventScroll: true });
        };
    }, [split]);
    return (
        <aside
            className="canvas-dock"
            data-split={split}
            style={{ '--canvas-width': `${width}px` } as CSSProperties}
        >
            <Dialog.Root open modal={false}>
                {!split && (
                    <Dialog.Overlay className="fixed inset-0 z-50 bg-overlay" />
                )}
                <Dialog.Content
                    ref={panel}
                    id="platform-canvas-panel"
                    aria-modal={!split || undefined}
                    className="h-full min-h-0 min-w-0 outline-none"
                    onKeyDown={(event) => {
                        if (
                            split ||
                            event.key !== 'Tab' ||
                            !panel.current?.contains(event.target as Node)
                        )
                            return;
                        const elements = Array.from(
                            panel.current.querySelectorAll<HTMLElement>(
                                'button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), a[href], [tabindex="0"]',
                            ),
                        ).filter(
                            (element) => element.getClientRects().length > 0,
                        );
                        const first = elements[0],
                            last = elements.at(-1);
                        if (
                            event.shiftKey &&
                            document.activeElement === first
                        ) {
                            event.preventDefault();
                            last?.focus();
                        } else if (
                            !event.shiftKey &&
                            document.activeElement === last
                        ) {
                            event.preventDefault();
                            first?.focus();
                        }
                    }}
                    onEscapeKeyDown={(e) => {
                        e.preventDefault();
                        document.getElementById('canvas-close')?.click();
                    }}
                    onInteractOutside={(e) => e.preventDefault()}
                    onCloseAutoFocus={(e) => e.preventDefault()}
                >
                    <Dialog.Title className="sr-only">Canvas</Dialog.Title>
                    <Dialog.Description className="sr-only">
                        {props.pt
                            ? 'Editor de documento independente. Use Fechar Canvas para salvar antes de sair.'
                            : 'Independent document editor. Use Close Canvas to save before leaving.'}
                    </Dialog.Description>
                    <Canvas {...props} />
                    {split && (
                        <PanelResizer
                            label={t('Resize Canvas and chat')}
                            controls="platform-canvas-panel"
                            width={width}
                            min={bounds.min}
                            max={bounds.max}
                            initial={initial}
                            edge="end"
                            onResize={setWidth}
                        />
                    )}
                </Dialog.Content>
            </Dialog.Root>
        </aside>
    );
}
