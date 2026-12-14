import { CHAT_TEXT_PRESETS, chatTextSize } from '@/ai/chat-typography';
import type { ChatTextSize } from '@/ai/chat-typography';
import { router, usePage } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

type Preference = {
    account: number;
    size: ChatTextSize;
    saving: boolean;
    fromWrite: boolean;
};

let preference: Preference | null = null;
let stopTypographyHistory: (() => void) | undefined;
const listeners = new Set<() => void>();

function subscribe(listener: () => void) {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

function publish(value: Preference | null) {
    preference = value;
    listeners.forEach((listener) => listener());
}

export function initializeChatTypographyHistory(
    navigation: Pick<typeof router, 'on'> = router,
): () => void {
    stopTypographyHistory?.();
    if (typeof window === 'undefined') return () => {};

    const reconcile = (
        props: {
            auth?: { user?: { id: number; chat_text_size?: unknown } | null };
        },
        serverPage: boolean,
    ) => {
        if (!props.auth) return;
        const user = props.auth.user;
        if (preference && user?.id !== preference.account) {
            publish(null);
        }
        if (!serverPage || !user || preference?.fromWrite) return;
        const size = chatTextSize(user.chat_text_size);
        if (preference?.size !== size) {
            publish({
                account: user.id,
                size,
                saving: false,
                fromWrite: false,
            });
        }
    };
    const unsubscribeSuccess = navigation.on('success', (event) =>
        reconcile(event.detail.page.props, true),
    );
    const unsubscribeNavigate = navigation.on('navigate', (event) =>
        reconcile(event.detail.page.props, event.detail.type !== 'history'),
    );
    const stop = () => {
        if (stopTypographyHistory !== stop) return;
        unsubscribeSuccess();
        unsubscribeNavigate();
        stopTypographyHistory = undefined;
    };
    stopTypographyHistory = stop;
    return stop;
}

async function saveSize(account: number, size: ChatTextSize) {
    if (preference?.account === account && preference.saving) return;
    const previous = preference?.account === account ? preference : null;
    const change = { account, size, saving: true, fromWrite: true };
    publish(change);

    try {
        const csrf = document.cookie
            .split('; ')
            .find((value) => value.startsWith('XSRF-TOKEN='))
            ?.slice('XSRF-TOKEN='.length);
        const response = await fetch('/settings/appearance/chat-text-size', {
            method: 'PATCH',
            credentials: 'same-origin',
            redirect: 'error',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-XSRF-TOKEN': decodeURIComponent(csrf ?? ''),
            },
            body: JSON.stringify({
                chat_text_size: size,
                expected_account_id: account,
            }),
        });
        if (!response.ok || (await response.json()).chat_text_size !== size) {
            throw new Error('Text size could not be saved');
        }
        if (preference === change) publish({ ...change, saving: false });
    } catch (error) {
        if (preference === change) publish(previous);
        throw error;
    }
}

export function useChatTypography() {
    const { auth } = usePage().props;
    const account = auth.user?.id;
    const saved = useSyncExternalStore(
        subscribe,
        () => preference,
        () => null,
    );
    // A same-account history entry can contain older server props. The most
    // recent write in this tab takes precedence until the account changes.
    const current = saved?.account === account ? saved : null;
    const size = current?.size ?? chatTextSize(auth.user?.chat_text_size);

    return {
        size,
        style: CHAT_TEXT_PRESETS[size],
        saving: current?.saving ?? false,
        save: (next: ChatTextSize) => {
            if (!account)
                return Promise.reject(new Error('Authentication required'));
            return saveSize(account, next);
        },
    };
}
