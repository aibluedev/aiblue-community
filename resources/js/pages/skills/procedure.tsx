import PlatformLayout from '@/platform/layout';
import SkillsFrontend from '@/platform/skills-frontend';
import { Head } from '@inertiajs/react';

export default function SkillsProcedurePage({
    frontendAssetBase,
    title,
    portuguese = false,
    embedded = false,
}: {
    frontendAssetBase?: string;
    title: string;
    portuguese?: boolean;
    embedded?: boolean;
}) {
    const content = (
        <SkillsFrontend
            assetBase={frontendAssetBase}
            entry="procedure"
            portuguese={portuguese}
        />
    );
    if (embedded) {
        return content;
    }

    return (
        <PlatformLayout>
            <Head title={title} />
            {content}
        </PlatformLayout>
    );
}
