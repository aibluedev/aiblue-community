import { useT } from '@/platform/i18n';
import { Form, Head } from '@inertiajs/react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { store } from '@/routes/password/confirm';

export default function ConfirmPassword() {
    const t = useT();
    return (
        <>
            <Head title={t('Confirm password')} />

            <p className="page-description">
                {t(
                    'Confirm your aiBlue security password to continue with this sensitive operation.',
                    'Confirme sua senha de segurança da aiBlue para continuar com esta operação sensível.',
                )}
            </p>
            <Form {...store.form()} resetOnSuccess={['password']}>
                {({ processing, errors }) => (
                    <div className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="password">{t('Password')}</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                placeholder={t('Password')}
                                autoComplete="current-password"
                                autoFocus
                            />

                            <InputError message={errors.password} />
                        </div>

                        <div className="flex items-center">
                            <Button
                                className="w-full"
                                disabled={processing}
                                data-test="confirm-password-button"
                            >
                                {processing && <Spinner />}
                                {t('Confirm password')}
                            </Button>
                        </div>
                    </div>
                )}
            </Form>
            <p className="page-description">
                {t(
                    'Forgot your aiBlue password? Sign out and choose Forgot password on the sign-in page.',
                    'Esqueceu sua senha aiBlue? Saia da conta e selecione Esqueceu a senha na página de login.',
                )}
            </p>
        </>
    );
}

ConfirmPassword.layout = {
    title: 'Confirm password',
    description:
        'This is a secure area of the application. Please confirm your password before continuing.',
};
