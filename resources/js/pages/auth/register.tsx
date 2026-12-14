import { Form, Head, Link, usePage } from '@inertiajs/react';
import IdentityProviderIcon from '@/components/identity-provider-icon';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { TermsField } from '@/privacy/public-controls';
import { useT } from '@/platform/i18n';
export default function Register({
    registrationMode,
    socialProviders = [],
    identityError,
    completion,
    publicChatOffer,
}: {
    registrationMode: string;
    publicChatOffer?: {
        state: 'ready' | 'not_configured' | 'unavailable';
        authentication: { email: boolean; mfa: boolean };
    };
    socialProviders?: string[];
    identityError?: string;
    completion?: { name: string; email: string | null };
}) {
    const t = useT();
    const { locale } = usePage().props;
    const title = completion
        ? t('Complete your account', 'Complete sua conta')
        : t('Create account');
    return (
        <>
            <Head title={title} />
            <h1 className="page-title">{title}</h1>
            <p className="page-description">
                {registrationMode === 'approval'
                    ? t(
                          'Administrator approval and email verification are required. Workspace access requires an invitation.',
                      )
                    : publicChatOffer?.state === 'ready'
                      ? t(
                            'Verify your email and complete MFA to open the configured starter Chat offer.',
                            'Confirme seu e-mail e conclua o MFA para abrir a oferta inicial de Chat configurada.',
                        )
                      : t(
                            'You can create your account. Starter Chat is not currently ready on this installation; registration does not promise immediate access to a private project.',
                            'Você pode criar sua conta. O Chat inicial ainda não está pronto nesta instalação; o cadastro não promete acesso imediato a um projeto privado.',
                        )}
            </p>
            {identityError && (
                <p role="alert" className="status-message text-destructive">
                    {t(identityError)}
                </p>
            )}
            {!completion && socialProviders.length > 0 && (
                <div className="space-y-3">
                    {socialProviders.map((provider) => (
                        <Form
                            action={`/auth/${provider}/register`}
                            method="post"
                            key={provider}
                        >
                            {({ processing }) => (
                                <Button
                                    type="submit"
                                    variant="outline"
                                    className="h-11 w-full"
                                    disabled={processing}
                                    aria-busy={processing}
                                >
                                    <IdentityProviderIcon provider={provider} />
                                    {t(
                                        provider === 'google'
                                            ? 'Continue with Google'
                                            : 'Continue with GitHub',
                                    )}
                                </Button>
                            )}
                        </Form>
                    ))}
                    <p className="text-center text-xs text-muted-foreground">
                        {t(
                            'Or register with email',
                            'Ou cadastre-se com e-mail',
                        )}
                    </p>
                </div>
            )}
            {completion && (
                <p className="page-description">
                    {t(
                        'Create your aiBlue security password. You can continue signing in with Google or GitHub. This password protects sensitive operations and helps you recover your account.',
                        'Crie sua senha de segurança aiBlue. Você poderá continuar entrando com Google ou GitHub. Esta senha protege operações sensíveis e ajuda na recuperação da sua conta.',
                    )}
                </p>
            )}
            <Form
                action={completion ? '/register/complete' : '/register'}
                method="post"
                className="space-y-5"
            >
                {({ processing, errors }) => (
                    <>
                        <input
                            type="hidden"
                            name="language"
                            value={String(locale)}
                        />
                        {[
                            ['name', 'Name', 'text'],
                            ['email', 'Email address', 'email'],
                            [
                                'password',
                                'Password (at least 12 characters)',
                                'password',
                            ],
                            [
                                'password_confirmation',
                                'Confirm password',
                                'password',
                            ],
                        ].map(([name, label, type]) => (
                            <div className="space-y-2" key={name}>
                                <Label htmlFor={name}>
                                    {name === 'password' && completion
                                        ? t(
                                              'aiBlue security password (at least 12 characters)',
                                              'Senha de segurança aiBlue (mínimo de 12 caracteres)',
                                          )
                                        : t(label)}
                                </Label>
                                <Input
                                    id={name}
                                    name={name}
                                    defaultValue={
                                        name === 'name'
                                            ? completion?.name
                                            : name === 'email'
                                              ? (completion?.email ?? '')
                                              : undefined
                                    }
                                    type={type}
                                    autoComplete={
                                        type === 'password'
                                            ? 'new-password'
                                            : name
                                    }
                                    required
                                />
                                <InputError message={errors[name]} />
                            </div>
                        ))}
                        <TermsField />
                        <Button disabled={processing}>
                            {t('Create account')}
                        </Button>
                    </>
                )}
            </Form>
            <Link className="text-sm underline" href="/login">
                {t('Sign in')}
            </Link>
        </>
    );
}
