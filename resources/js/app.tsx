import LocalizationBoundary from '@/platform/localization-boundary';
import { createInertiaApp } from '@inertiajs/react';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { DocumentDirection } from '@/platform/document-direction';
import { initializeTheme } from '@/hooks/use-appearance';
import { initializeChatTypographyHistory } from '@/hooks/use-chat-typography';
import AppLayout from '@/layouts/app-layout';
import AuthLayout from '@/layouts/auth-layout';
import SettingsLayout from '@/layouts/settings/layout';

const appName =
    document.querySelector<HTMLMetaElement>('meta[name="application-name"]')
        ?.content ||
    import.meta.env.VITE_APP_NAME ||
    'aiBlue Platform';

const stopChatTypographyHistory = initializeChatTypographyHistory();
import.meta.hot?.dispose(stopChatTypographyHistory);

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name) => {
        switch (true) {
            case name === 'auth/login':
            case name === 'auth/chat-onboarding':
            case name.startsWith('platform'):
            case name.startsWith('management/'):
            case name.startsWith('participation/'):
            case name.startsWith('installation/'):
            case name.startsWith('privacy/'):
            case name.startsWith('ai/'):
            case name.startsWith('skills/'):
            case name.startsWith('documents/'):
            case name.startsWith('connectors'):
            case name.startsWith('extensions/'):
            case name === 'welcome':
                return LocalizationBoundary;
            case name.startsWith('auth/'):
                return [LocalizationBoundary, AuthLayout];
            case name.startsWith('settings/'):
                return [LocalizationBoundary, AppLayout, SettingsLayout];
            default:
                return [LocalizationBoundary, AppLayout];
        }
    },
    strictMode: true,
    withApp(app) {
        return (
            <DocumentDirection>
                <TooltipProvider delayDuration={0}>
                    {app}
                    <Toaster />
                </TooltipProvider>
            </DocumentDirection>
        );
    },
    progress: {
        color: 'var(--brand)',
    },
});

// This will set light / dark mode on load...
initializeTheme();
