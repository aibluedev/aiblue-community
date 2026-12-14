import { Head, Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import PlatformLayout from '@/platform/layout';
import { useT } from '@/platform/i18n';
export default function Welcome() {
    const translateUi = useT();
    const t = useT();
    return (
        <PlatformLayout authMode>
            <Head title={translateUi('aiBlue Platform')} />
            <h1 className="page-title mb-4">aiBlue Platform</h1>
            <p className="page-description mb-6">
                {t(
                    'Access your private workspace. Accounts are invitation-only.',
                )}
            </p>
            <Button asChild>
                <Link href="/login">{t('Log in')}</Link>
            </Button>
        </PlatformLayout>
    );
}
