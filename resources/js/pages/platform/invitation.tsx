import { TermsField } from '@/privacy/public-controls';
import type { TermsPresentation } from '@/privacy/types';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Mail } from 'lucide-react';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PlatformLayout, { useWords } from '@/platform/layout';
import { useT } from '@/platform/i18n';
export default function Invitation({
    token,
    scope,
}: {
    token: string;
    scope?: { workspace: string; project: string | null; role: string | null };
}) {
    const t = useWords();
    const tr = useT();
    const decline = useForm({});
    const { auth, termsPresentation } = usePage<{
        auth: { user: unknown };
        termsPresentation?: TermsPresentation;
    }>().props;
    const form = useForm({
        name: '',
        password: '',
        password_confirmation: '',
        terms_accepted: false,
        terms_proof:
            termsPresentation && !termsPresentation.unavailable
                ? termsPresentation.proof
                : '',
    });
    const invitationDescription = auth.user
        ? tr(
              'Review the invitation and accept using your signed-in account.',
              'Confira o convite e aceite usando sua conta conectada.',
          )
        : scope?.project
          ? tr(
                'Create your account or sign in with the invited email to join this project.',
                'Crie sua conta ou entre com o e-mail convidado para participar deste projeto.',
            )
          : t.invited;
    return (
        <PlatformLayout authMode>
            <Head title={t.accept} />
            <div className="mb-8">
                <Mail className="mb-5 size-6 text-brand" />
                <h1 className="page-title mb-3">{t.accept}</h1>
                <p className="page-description">{invitationDescription}</p>
                {scope && (
                    <div className="mt-4 space-y-2 text-sm">
                        <p>
                            {tr('Workspace')}: {scope.workspace}
                        </p>
                        {scope.project && (
                            <>
                                <p>
                                    {tr('Project')}: {scope.project} ·{' '}
                                    {tr(
                                        scope.role === 'manager'
                                            ? 'Project manager'
                                            : 'Participant',
                                    )}
                                </p>
                                <p>
                                    {tr(
                                        'Only this project is granted. Other projects, workspace administration and spending permissions are excluded.',
                                        'O acesso concedido é somente a este projeto. Outros projetos, administração do workspace e permissões de gasto ficam excluídos.',
                                    )}
                                </p>
                            </>
                        )}
                    </div>
                )}
            </div>
            {!auth.user && (
                <Link
                    className="text-sm text-brand underline-offset-4 hover:underline"
                    href="/login"
                >
                    {t.signin}
                </Link>
            )}
            <form
                className="mt-6 space-y-5"
                aria-busy={form.processing}
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform((data) => ({
                        ...data,
                        terms_proof:
                            termsPresentation && !termsPresentation.unavailable
                                ? termsPresentation.proof
                                : '',
                    }));
                    form.post(`/invitations/${token}`);
                }}
            >
                {!auth.user &&
                    (
                        ['name', 'password', 'password_confirmation'] as const
                    ).map((key, i) => (
                        <div className="field-stack" key={key}>
                            <Label htmlFor={key}>
                                {[t.name, t.password, t.confirm][i]}
                            </Label>
                            {i === 0 ? (
                                <Input
                                    id={key}
                                    autoComplete="name"
                                    required
                                    value={form.data[key]}
                                    aria-invalid={Boolean(form.errors[key])}
                                    aria-describedby={`${key}-error`}
                                    onChange={(e) =>
                                        form.setData(key, e.target.value)
                                    }
                                />
                            ) : (
                                <PasswordInput
                                    id={key}
                                    autoComplete="new-password"
                                    required
                                    minLength={12}
                                    value={form.data[key]}
                                    aria-invalid={Boolean(form.errors[key])}
                                    aria-describedby={`${key}-error`}
                                    onChange={(e) =>
                                        form.setData(key, e.target.value)
                                    }
                                />
                            )}
                            <InputError
                                id={`${key}-error`}
                                message={form.errors[key]}
                            />
                        </div>
                    ))}
                {Object.entries(form.errors)
                    .filter(
                        ([k]) =>
                            ![
                                'name',
                                'password',
                                'password_confirmation',
                            ].includes(k),
                    )
                    .map(([k, v]) => (
                        <InputError key={k} message={v} />
                    ))}
                <TermsField
                    value={form.data.terms_accepted}
                    onChange={(checked) =>
                        form.setData('terms_accepted', checked)
                    }
                />
                <Button
                    type="submit"
                    className="h-11 w-full"
                    disabled={form.processing}
                >
                    {form.processing && <Spinner />}
                    {t.accept}
                </Button>
            </form>
            {auth.user && (
                <Button
                    variant="outline"
                    className="mt-4"
                    disabled={decline.processing || form.processing}
                    onClick={() =>
                        decline.post(`/invitations/${token}/decline`)
                    }
                >
                    {tr('Decline invitation', 'Recusar convite')}
                </Button>
            )}
        </PlatformLayout>
    );
}
