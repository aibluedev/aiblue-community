import { useEffect, useState } from 'react';
import { PANEL_WIDTH_VERSION, storedWidth } from '@/lib/panel-width';

export function usePanelWidth(panel: 'sidebar' | 'canvas', fallback: number) {
    const key = `${PANEL_WIDTH_VERSION}:${panel}`;
    const [preferred, setPreferred] = useState(() => {
        try {
            return storedWidth(localStorage.getItem(key), fallback);
        } catch {
            return fallback;
        }
    });
    useEffect(() => {
        const timer = window.setTimeout(() => {
            try {
                localStorage.setItem(key, String(Math.round(preferred)));
            } catch {
                /* Resizing still works for this visit if browser storage is unavailable. */
            }
        }, 150);
        return () => window.clearTimeout(timer);
    }, [preferred, key]);
    useEffect(() => {
        const changed = (event: StorageEvent) => {
            if (event.key === key)
                setPreferred(storedWidth(event.newValue, fallback));
        };
        window.addEventListener('storage', changed);
        return () => window.removeEventListener('storage', changed);
    }, [key, fallback]);
    return [preferred, setPreferred] as const;
}

export function useViewportWidth() {
    const [width, setWidth] = useState(() =>
        typeof window === 'undefined' ? 1280 : window.innerWidth,
    );
    useEffect(() => {
        const resized = () => setWidth(window.innerWidth);
        window.addEventListener('resize', resized);
        return () => window.removeEventListener('resize', resized);
    }, []);
    return width;
}

export function useRTL() {
    const [rtl, setRTL] = useState(
        () =>
            typeof document !== 'undefined' &&
            document.documentElement.dir === 'rtl',
    );
    useEffect(() => {
        const update = () => setRTL(document.documentElement.dir === 'rtl');
        const observer = new MutationObserver(update);
        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['dir'],
        });
        update();
        return () => observer.disconnect();
    }, []);
    return rtl;
}
