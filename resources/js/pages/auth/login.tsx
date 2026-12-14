import { Form, Head, Link } from '@inertiajs/react';
import { ArrowRight, LockKeyhole } from 'lucide-react';
import InputError from '@/components/input-error';
import IdentityProviderIcon from '@/components/identity-provider-icon';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useWords } from '@/platform/layout';
import AuthSimpleLayout from '@/layouts/auth/auth-simple-layout';
import { useT } from '@/platform/i18n';
export default function Login({
    status,
    canResetPassword,
    canRegister,
    socialProviders = [],
    identityError,
}: {
    status?: string;
    canResetPassword: boolean;
    canRegister?: boolean;
    socialProviders?: string[];
    identityError?: string;
}) {
    const translateUi = useT();
    const t = useWords();
    const tr = useT();
    return (
        <AuthSimpleLayout>
            <Head title={t.login} />
            <div className="mb-8">
                <div className="mb-5 flex size-11 items-center justify-center rounded-xl border bg-muted">
                    <LockKeyhole className="size-5 text-muted-foreground" />
                </div>
                <h1 className="page-title mb-3">{tr('Welcome back')}</h1>
                <p className="page-description">
                    {tr(
                        canRegister
                            ? 'Access your private workspace.'
                            : 'Access your private workspace. Accounts are invitation-only.',
                    )}
                </p>
            </div>
            {identityError && (
                <p
                    role="alert"
                    className="status-message mb-5 text-destructive"
                >
                    {tr(identityError)}
                </p>
            )}
            {canRegister && (
                <Link className="mb-5 block text-sm underline" href="/register">
                    {tr('Create account')}
                </Link>
            )}
            {socialProviders.length > 0 && (
                <div className="mb-6 space-y-3">
                    {socialProviders.map((provider) => (
                        <Form
                            key={provider}
                            action={`/auth/${provider}/redirect`}
                            method="post"
                        >
                            {({ processing }) => (
                                <Button
                                    variant="outline"
                                    type="submit"
                                    className="h-11 w-full"
                                    disabled={processing}
                                    aria-busy={processing}
                                >
                                    {processing ? (
                                        <Spinner />
                                    ) : (
                                        <IdentityProviderIcon
                                            provider={provider}
                                        />
                                    )}
                                    {tr(
                                        provider === 'google'
                                            ? 'Continue with Google'
                                            : 'Continue with GitHub',
                                    )}
                                </Button>
                            )}
                        </Form>
                    ))}
                    <p className="text-center text-xs text-muted-foreground">
                        {tr('Or use your password')}
                    </p>
                </div>
            )}
            <Form
                action="/login"
                method="post"
                resetOnSuccess={['password']}
                className="space-y-5"
            >
                {({ errors, processing }) => (
                    <>
                        <div className="field-stack">
                            <Label htmlFor="email">{tr('Email address')}</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="email"
                                required
                                autoFocus
                                aria-invalid={Boolean(errors.email)}
                                aria-describedby={
                                    errors.email ? 'email-error' : undefined
                                }
                                placeholder={translateUi('you@example.com')}
                            />
                            <InputError
                                id="email-error"
                                message={errors.email}
                            />
                        </div>
                        <div className="field-stack">
                            <div className="flex items-center justify-between gap-3">
                                <Label htmlFor="password">
                                    {tr('Password')}
                                </Label>
                                {canResetPassword && (
                                    <Link
                                        href="/forgot-password"
                                        className="text-xs text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                                    >
                                        {tr('Forgot password?')}
                                    </Link>
                                )}
                            </div>
                            <PasswordInput
                                id="password"
                                name="password"
                                autoComplete="current-password"
                                required
                                aria-invalid={Boolean(errors.password)}
                                aria-describedby={
                                    errors.password
                                        ? 'password-error'
                                        : undefined
                                }
                            />
                            <InputError
                                id="password-error"
                                message={errors.password}
                            />
                        </div>
                        <div className="flex items-center gap-2.5">
                            <Checkbox id="remember" name="remember" />
                            <Label
                                htmlFor="remember"
                                className="font-normal text-muted-foreground"
                            >
                                {tr('Remember me')}
                            </Label>
                        </div>
                        <Button
                            type="submit"
                            className="h-11 w-full"
                            disabled={processing}
                            aria-busy={processing}
                            data-test="login-button"
                        >
                            {processing ? <Spinner /> : null}
                            {t.login}
                            {!processing && <ArrowRight />}
                        </Button>
                    </>
                )}
            </Form>
            {status && (
                <p role="status" className="status-message mt-5">
                    {status}
                </p>
            )}
        </AuthSimpleLayout>
    );
}
