import { useEffect, useRef, useState } from 'react';
import { RotateCcw } from 'lucide-react';
import { clampWidth, keyboardWidth, widthDelta } from '@/lib/panel-width';
import { useT } from '@/platform/i18n';

/** Pointer capture + window listeners cover release outside the hit target and interrupted drags. */
export default function PanelResizer({ label, controls, width, min, max, initial, edge, onResize, onDragging }: {
    label: string;
    controls: string;
    width: number;
    min: number;
    max: number;
    initial: number;
    edge: 'start' | 'end';
    onResize: (width: number) => void;
    onDragging?: (active: boolean) => void;
}) {
    const t = useT();
    const [dragging, setDragging] = useState(false);
    const cleanup = useRef<(() => void) | null>(null);
    const latest = useRef({ width, min, max, onResize, onDragging });
    latest.current = { width, min, max, onResize, onDragging };
    useEffect(() => () => cleanup.current?.(), []);
    useEffect(() => { cleanup.current?.(); }, [min, max, edge]);
    const reset = () => onResize(clampWidth(initial, min, max));
    const hint = t('Drag to resize. Arrow keys: resize; Shift: larger steps; Home or double-click: reset.');
    return (
        <div className="panel-resize-control" data-edge={edge} data-dragging={dragging || undefined}>
            <div
                className="panel-resize-handle"
                role="separator"
                aria-orientation="vertical"
                aria-label={label}
                aria-controls={controls}
                aria-valuemin={min}
                aria-valuemax={max}
                aria-valuenow={width}
                aria-valuetext={`${width} px`}
                title={`${label}. ${hint}`}
                tabIndex={0}
                onDoubleClick={reset}
                onKeyDown={(event) => {
                    if (event.altKey || event.metaKey || event.ctrlKey) return;
                    const next = keyboardWidth(event.key, width, min, max, initial, edge, getComputedStyle(event.currentTarget).direction === 'rtl', event.shiftKey);
                    if (next !== null) { event.preventDefault(); onResize(next); }
                }}
                onPointerDown={(event) => {
                    if (!event.isPrimary || event.button !== 0) return;
                    cleanup.current?.();
                    event.preventDefault();
                    const handle = event.currentTarget;
                    handle.focus({ preventScroll: true });
                    const pointer = event.pointerId, startX = event.clientX, startWidth = width;
                    const rtl = getComputedStyle(handle).direction === 'rtl';
                    const selection = document.body.style.userSelect, cursor = document.body.style.cursor;
                    document.body.style.userSelect = 'none';
                    document.body.style.cursor = 'col-resize';
                    setDragging(true);
                    latest.current.onDragging?.(true);
                    const move = (e: PointerEvent) => {
                        if (e.pointerId !== pointer) return;
                        const current = latest.current;
                        current.onResize(clampWidth(startWidth + widthDelta(e.clientX - startX, edge, rtl), current.min, current.max));
                    };
                    const finish = () => {
                        window.removeEventListener('pointermove', move);
                        window.removeEventListener('pointerup', released);
                        window.removeEventListener('pointercancel', released);
                        window.removeEventListener('blur', finish);
                        handle.removeEventListener('lostpointercapture', finish);
                        cleanup.current = null;
                        if (handle.hasPointerCapture(pointer)) handle.releasePointerCapture(pointer);
                        document.body.style.userSelect = selection;
                        document.body.style.cursor = cursor;
                        setDragging(false);
                        latest.current.onDragging?.(false);
                    };
                    const released = (e: PointerEvent) => { if (e.pointerId === pointer) finish(); };
                    cleanup.current = finish;
                    window.addEventListener('pointermove', move);
                    window.addEventListener('pointerup', released);
                    window.addEventListener('pointercancel', released);
                    window.addEventListener('blur', finish);
                    handle.addEventListener('lostpointercapture', finish);
                    handle.setPointerCapture(pointer);
                }}
            >
                <span className="sr-only">{hint}</span>
            </div>
            <button type="button" className="panel-resize-reset" onClick={reset} aria-label={t('Reset panel width')} title={t('Reset panel width')}>
                <RotateCcw className="size-3.5" aria-hidden="true" />
            </button>
        </div>
    );
}
