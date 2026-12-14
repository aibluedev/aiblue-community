import { Form, Head, usePage } from '@inertiajs/react';
import { Unlink } from 'lucide-react';
import IdentityProviderIcon from '@/components/identity-provider-icon';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useT } from '@/platform/i18n';

export default function ConnectedAccounts({
    accounts,
    identityError,
}: {
    accounts: { provider: string; available: boolean; connected: boolean }[];
    identityError?: string;
}) {
    const t = useT();
    const { status } = usePage().props;
    return (
        <>
            <Head title={t('Connected accounts')} />
            <div className="space-y-6">
                <div>
                    <h1 className="text-xl font-semibold">
                        {t('Connected accounts')}
                    </h1>
                    <p className="mt-2 text-sm text-muted-foreground">
                        {t(
                            'Connect a sign-in account deliberately. This does not grant access to email, files, repositories or workspaces.',
                        )}
                    </p>
                </div>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Your password and MFA remain available. Account changes require recent password confirmation.',
                    )}
                </p>
                {identityError && (
                    <p role="alert" className="status-message text-destructive">
                        {t(identityError)}
                    </p>
                )}
                {typeof status === 'string' && status && (
                    <p role="status" className="status-message">
                        {t(status)}
                    </p>
                )}
                {accounts.map(({ provider, available, connected }) => (
                    <section
                        key={provider}
                        className="surface flex flex-wrap items-center justify-between gap-4 p-4"
                    >
                        <div>
                            <h2 className="font-medium">
                                {provider === 'google' ? 'Google' : 'GitHub'}
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    connected
                                        ? available
                                            ? 'Connected'
                                            : 'Connected · Sign-in disabled'
                                        : available
                                          ? 'Not connected'
                                          : 'Not configured or disabled',
                                )}
                            </p>
                        </div>
                        <Form
                            action={`/settings/connected-accounts/${provider}`}
                            method={connected ? 'delete' : 'post'}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={
                                        processing || (!connected && !available)
                                    }
                                    aria-busy={processing}
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : connected ? (
                                        <Unlink />
                                    ) : (
                                        <IdentityProviderIcon
                                            provider={provider}
                                        />
                                    )}
                                    {t(
                                        connected
                                            ? 'Disconnect account'
                                            : 'Connect account',
                                    )}
                                </Button>
                            )}
                        </Form>
                    </section>
                ))}
            </div>
        </>
    );
}
