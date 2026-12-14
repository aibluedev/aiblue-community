import { api, ApiError } from '@/ai/api';
import SafeMarkdown from '@/ai/markdown';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    ChevronDown,
    FileText,
    MessageSquare,
    MoreHorizontal,
    Plus,
    Search,
    Sparkles,
} from 'lucide-react';
import {
    createElement,
    Fragment,
    type ComponentType,
    useEffect,
    useRef,
    useState,
} from 'react';

const host = {
    React: { createElement, Fragment, useEffect, useRef, useState },
    Inertia: { Head, Link, router, usePage },
    icons: {
        ArrowLeft,
        ChevronDown,
        FileText,
        MessageSquare,
        MoreHorizontal,
        Plus,
        Search,
        Sparkles,
    },
    ui: {
        Button,
        Input,
        DropdownMenu,
        DropdownMenuContent,
        DropdownMenuItem,
        DropdownMenuTrigger,
    },
    ai: { api, ApiError, SafeMarkdown },
};

const entries = {
    personal: { module: 'personal.mjs', stylesheet: 'utilities.css' },
    procedure: { module: 'procedure.mjs', stylesheet: 'procedure.css' },
} as const;

type LoadedPage = { base: string; Component: ComponentType | null };
type PackageModule = {
    createSkillsPage?: (runtime: typeof host) => ComponentType;
};

function admitBase(pagePath: string, base: string | undefined) {
    if (
        !base ||
        !pagePath.startsWith('/') ||
        pagePath.startsWith('//') ||
        pagePath.includes('\\')
    ) {
        return null;
    }

    const prefix = pagePath.replace(/\/$/, '') + '/frontend/';
    if (
        !base.startsWith(prefix) ||
        !/^[a-f0-9]{64}\/$/.test(base.slice(prefix.length))
    ) {
        return null;
    }

    return base;
}

export default function SkillsFrontend({
    assetBase,
    entry,
    portuguese,
}: {
    assetBase?: string;
    entry: keyof typeof entries;
    portuguese: boolean;
}) {
    const pagePath = usePage().url.split('?')[0];
    const base = admitBase(pagePath, assetBase);
    const [loaded, setLoaded] = useState<LoadedPage | null>(null);

    useEffect(() => {
        if (!base) {
            return;
        }

        let disposed = false;
        const style = document.createElement('link');
        style.rel = 'stylesheet';
        style.href = base + entries[entry].stylesheet;

        const ready = new Promise<void>((resolve, reject) => {
            style.addEventListener('load', () => resolve(), { once: true });
            style.addEventListener(
                'error',
                () => reject(new Error('skills_stylesheet_unavailable')),
                { once: true },
            );
        });

        document.head.append(style);
        const moduleUrl = base + entries[entry].module;

        void Promise.all([
            import(/* @vite-ignore */ moduleUrl) as Promise<PackageModule>,
            ready,
        ])
            .then(([module]) => {
                if (disposed) {
                    return;
                }
                if (typeof module.createSkillsPage !== 'function') {
                    throw new Error('skills_page_factory_unavailable');
                }
                setLoaded({ base, Component: module.createSkillsPage(host) });
            })
            .catch(() => {
                if (!disposed) {
                    style.remove();
                    setLoaded({ base, Component: null });
                }
            });

        return () => {
            disposed = true;
            style.remove();
        };
    }, [base, entry]);

    if (!assetBase) {
        return null;
    }
    if (!base || (loaded?.base === base && !loaded.Component)) {
        return (
            <p role="alert">
                {portuguese
                    ? 'Conteúdo do Skills indisponível.'
                    : 'Skills content unavailable.'}
            </p>
        );
    }

    const Component = loaded?.base === base ? loaded.Component : null;
    return Component ? (
        <Component />
    ) : (
        <p role="status">
            {portuguese ? 'Carregando Skills…' : 'Loading Skills…'}
        </p>
    );
}
