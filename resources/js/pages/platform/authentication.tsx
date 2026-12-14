import { Form, Head, usePage } from '@inertiajs/react';
import { ShieldCheck } from 'lucide-react';
import InputError from '@/components/input-error';
import IdentityProviderIcon from '@/components/identity-provider-icon';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

type Provider = {
    provider: string;
    enabled: boolean;
    client_id: string;
    secret_saved: boolean;
    version: string | null;
    callbacks: { url: string; planned: boolean }[];
};
export default function Authentication({
    providers,
}: {
    providers: Provider[];
}) {
    const t = useT();
    const { status } = usePage().props;
    return (
        <PlatformLayout>
            <Head title={t('User authentication')} />
            <div className="reading-width space-y-6">
                <div>
                    <h1 className="page-title flex items-center gap-3">
                        <ShieldCheck />
                        {t('User authentication')}
                    </h1>
                    <p className="page-description mt-3">
                        {t(
                            'Installation settings. Sign-in permissions are separate from connector access. Password login stays available.',
                        )}
                    </p>
                </div>
                {typeof status === 'string' && status && (
                    <p role="status" className="status-message">
                        {t(status)}
                    </p>
                )}
                {providers.map((p) => (
                    <section className="surface p-5 sm:p-6" key={p.provider}>
                        <h2 className="mb-4 flex items-center gap-2 text-lg font-medium">
                            <IdentityProviderIcon provider={p.provider} />
                            {p.provider === 'google' ? 'Google' : 'GitHub'}
                        </h2>
                        <Form
                            action={`/operator/authentication/${p.provider}`}
                            method="put"
                            transform={(data) => ({
                                ...data,
                                enabled: data.enabled === '1',
                            })}
                            resetOnSuccess={['client_secret']}
                            className="space-y-4"
                        >
                            {({ processing, errors }) => (
                                <>
                                    <input
                                        type="hidden"
                                        name="version"
                                        value={p.version ?? ''}
                                    />
                                    <div className="flex items-center gap-3">
                                        <input
                                            id={`${p.provider}-enabled`}
                                            name="enabled"
                                            type="checkbox"
                                            value="1"
                                            defaultChecked={p.enabled}
                                            className="size-4 accent-primary"
                                        />
                                        <Label
                                            htmlFor={`${p.provider}-enabled`}
                                        >
                                            {t('Enable sign-in')}
                                        </Label>
                                    </div>
                                    <div className="field-stack">
                                        <Label htmlFor={`${p.provider}-id`}>
                                            {t('Client ID', 'ID do cliente')}
                                        </Label>
                                        <Input
                                            id={`${p.provider}-id`}
                                            name="client_id"
                                            defaultValue={p.client_id}
                                            autoComplete="off"
                                            aria-invalid={Boolean(
                                                errors.client_id,
                                            )}
                                        />
                                        <InputError
                                            message={errors.client_id}
                                        />
                                    </div>
                                    <div className="field-stack">
                                        <Label htmlFor={`${p.provider}-secret`}>
                                            {t('Client secret')}
                                        </Label>
                                        <PasswordInput
                                            id={`${p.provider}-secret`}
                                            name="client_secret"
                                            autoComplete="new-password"
                                            aria-invalid={Boolean(
                                                errors.client_secret,
                                            )}
                                        />
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                p.secret_saved
                                                    ? 'Secret saved. Leave blank to preserve it.'
                                                    : 'No secret saved. Enter it only here; never in chat.',
                                            )}
                                        </p>
                                        <InputError
                                            message={errors.client_secret}
                                        />
                                    </div>
                                    <InputError
                                        message={
                                            errors.enabled || errors.version
                                                ? t(
                                                      errors.enabled ||
                                                          errors.version,
                                                  )
                                                : undefined
                                        }
                                    />
                                    <div className="space-y-2 rounded-lg border p-3">
                                        <h3 className="text-sm font-medium">
                                            {t('Exact callback URLs')}
                                        </h3>
                                        {p.callbacks.map((c) => (
                                            <div key={c.url}>
                                                <code className="block text-xs break-all select-all">
                                                    {c.url}
                                                </code>
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        c.planned
                                                            ? 'Planned hosting · Deployment and HTTPS not verified'
                                                            : 'Local development',
                                                    )}
                                                </p>
                                            </div>
                                        ))}
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {t(
                                            p.provider === 'google'
                                                ? 'Identity scopes: openid, profile, email. No Drive or Gmail access.'
                                                : 'Identity scope: public profile only. No repository access or private email scope.',
                                        )}
                                    </p>
                                    <Button
                                        type="submit"
                                        disabled={processing}
                                        aria-busy={processing}
                                    >
                                        {processing && <Spinner />}
                                        {t('Save authentication settings')}
                                    </Button>
                                </>
                            )}
                        </Form>
                    </section>
                ))}
            </div>
        </PlatformLayout>
    );
}
