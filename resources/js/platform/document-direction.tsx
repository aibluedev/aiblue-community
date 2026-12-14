import { DirectionProvider } from '@radix-ui/react-direction';
import { useEffect, useState, type ReactNode } from 'react';

// PlatformLayout applies the validated page direction; Radix also needs direction
// context for submenu positioning and keyboard arrows during SPA locale changes.
export function DocumentDirection({ children }: { children: ReactNode }) {
    const read = (): 'ltr' | 'rtl' =>
        typeof document !== 'undefined' &&
        document.documentElement.dir === 'rtl'
            ? 'rtl'
            : 'ltr';
    const [direction, setDirection] = useState<'ltr' | 'rtl'>(read);
    useEffect(() => {
        const observer = new MutationObserver(() => setDirection(read()));
        observer.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['dir'],
        });
        return () => observer.disconnect();
    }, []);
    return <DirectionProvider dir={direction}>{children}</DirectionProvider>;
}
