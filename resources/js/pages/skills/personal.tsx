import { Button } from '@/components/ui/button';
import PlatformLayout from '@/platform/layout';
import SkillsFrontend from '@/platform/skills-frontend';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

export default function SkillsPage({
    frontendAssetBase,
    workspaceEnableUrl,
    enabled = false,
    configure = false,
    pt = false,
}: {
    frontendAssetBase?: string;
    workspaceEnableUrl?: string;
    enabled?: boolean;
    configure?: boolean;
    pt?: boolean;
}) {
    const [enabling, setEnabling] = useState(false);
    const pagePath = usePage().url.split('?')[0].replace(/\/$/, '');
    const enableUrl =
        !enabled &&
        configure &&
        !frontendAssetBase &&
        pagePath.startsWith('/') &&
        !pagePath.startsWith('//') &&
        !pagePath.includes('\\') &&
        workspaceEnableUrl === pagePath + '/personal'
            ? workspaceEnableUrl
            : null;

    function enableWorkspace() {
        if (!enableUrl || enabling) {
            return;
        }

        router.post(
            enableUrl,
            { operation: 'workspace_enable', search: null },
            {
                preserveScroll: true,
                onStart: () => setEnabling(true),
                onFinish: () => setEnabling(false),
            },
        );
    }

    return (
        <PlatformLayout>
            <Head title="Skills" />
            {enableUrl ? (
                <Button
                    type="button"
                    disabled={enabling}
                    onClick={enableWorkspace}
                >
                    {pt
                        ? 'Habilitar Skills neste workspace'
                        : 'Enable Skills in this workspace'}
                </Button>
            ) : (
                <SkillsFrontend
                    assetBase={frontendAssetBase}
                    entry="personal"
                    portuguese={pt}
                />
            )}
        </PlatformLayout>
    );
}
