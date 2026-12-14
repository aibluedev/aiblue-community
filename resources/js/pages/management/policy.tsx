import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { StarterOptions } from '@/credits/free-simulator';
import PublicStarterWizard from '@/credits/public-starter-wizard';
import { validStarterCredits } from '@/credits/public-starter';
import { useT } from '@/platform/i18n';
import {
    ActionForm,
    Field,
    ManagementShell,
    Select,
    Toggle,
    type Definition,
} from './shared';
function FieldEditor({ field }: { field?: Definition }) {
    const t = useT();
    return (
        <section className="surface space-y-4 p-5">
            <h2 className="font-medium">
                {field?.label ?? t('New profile field')}
            </h2>
            <ActionForm
                action="/operator/profile-fields"
                resetOnSuccess={!field}
                label="Save profile field"
                transform={(d) => ({
                    ...d,
                    required: d.required === '1',
                    active: d.active === '1',
                })}
            >
                {field && (
                    <input type="hidden" name="version" value={field.version} />
                )}
                <Field
                    name="key"
                    label="Stable field key (letters, numbers, underscore)"
                    value={field?.key}
                    required
                    maxLength={40}
                />
                <Field
                    name="label"
                    label="Field label"
                    value={field?.label}
                    required
                    maxLength={80}
                />
                <Select
                    name="type"
                    label="Type (immutable after creation)"
                    value={field?.type ?? 'text'}
                    choices={[
                        ['text', 'Text'],
                        ['number', 'Number'],
                        ['boolean', 'Yes / No'],
                        ['date', 'Date'],
                        ['select', 'Choice'],
                    ]}
                />
                <Toggle
                    name="required"
                    label="Required on profile update"
                    checked={field?.required}
                />
                <Toggle
                    name="active"
                    label="Active"
                    checked={field?.active ?? true}
                />
                <Select
                    name="visibility"
                    label="Visibility"
                    value={field?.visibility ?? 'self'}
                    choices={[
                        ['self', 'User and installation administrators'],
                        [
                            'workspace',
                            'User and authorized workspace administrators',
                        ],
                        ['admin', 'Installation administrators only'],
                    ]}
                />
                <label className="block space-y-2 text-sm">
                    <span>
                        {t('Choices (one per line; choice fields only)')}
                    </span>
                    <textarea
                        name="options_text"
                        className="min-h-24 w-full rounded-md border bg-background p-3"
                        defaultValue={field?.options.join('\n') ?? ''}
                    />
                </label>
            </ActionForm>
        </section>
    );
}
export default function Policy({
    policy,
    fields,
    publicChat,
}: {
    policy: { registration_policy: string; version: number };
    fields: Definition[];
    publicChat: StarterOptions;
}) {
    const [starterStep, setStarterStep] = useState(0);
    const page = usePage();
    const query = new URL(page.url, 'https://local.invalid').searchParams;
    const proposedProject = query.get('draft_project');
    const proposedCredits = query.get('draft_credits') ?? '';
    const supportedDraft = publicChat.projects.some(
        (project) => project.id === proposedProject,
    );
    const [starterProject, setStarterProject] = useState(
        (supportedDraft ? proposedProject : publicChat.selection) ?? '',
    );
    const [starterCredits, setStarterCredits] = useState(
        supportedDraft &&
            /^\d{1,10}$/.test(proposedCredits) &&
            Number(proposedCredits) <= 1000000000
            ? proposedCredits
            : String(publicChat.credits ?? ''),
    );
    const translateUi = useT();
    const t = useT();
    return (
        <ManagementShell title={translateUi('Registration and profile fields')}>
            <section className="surface space-y-4 p-5">
                <h2 className="font-medium">
                    {t('Installation registration policy')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Email verification activates the account. Chat access can be configured below for public registrations. Invitations and administrator approval keep their existing access rules.',
                        'A verificação do e-mail ativa a conta. Para cadastros públicos, configure abaixo o acesso ao Chat. Convites e aprovação administrativa seguem as regras de acesso atuais.',
                    )}
                </p>
                <ActionForm
                    key={policy.version}
                    action="/operator/user-policy"
                    method="put"
                    label="Save registration policy"
                >
                    <input
                        name="version"
                        type="hidden"
                        value={policy.version}
                    />
                    <Select
                        name="registration_policy"
                        label="Registration policy"
                        value={policy.registration_policy}
                        choices={[
                            ['invitation', 'Invitation only'],
                            [
                                'approval',
                                'Public registration with administrator approval',
                            ],
                            [
                                'verified',
                                'Public registration with email verification',
                            ],
                        ]}
                    />
                </ActionForm>
            </section>
            {policy.registration_policy === 'verified' && (
                <section id="public-chat" className="surface space-y-4 p-5">
                    <h2 className="font-medium">
                        {t('Public Chat setup', 'Entrada pública no Chat')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Choose a project intended for public sign-ups. Each eligible verified user sets up MFA and receives a one-time credit allowance. Set up an enabled model and metered workspace credits first.',
                            'Escolha um projeto destinado a cadastros públicos. Cada pessoa elegível confirma o e-mail, configura o MFA e recebe uma franquia de créditos uma única vez. Configure primeiro um modelo habilitado e o débito de créditos no workspace.',
                        )}
                    </p>
                    <ActionForm
                        key={publicChat.version}
                        action="/operator/user-policy/public-chat"
                        method="put"
                        onSuccess={() => setStarterStep(0)}
                        submitDisabled={
                            starterStep !== 3 ||
                            (!!starterProject &&
                                !validStarterCredits(starterCredits))
                        }
                    >
                        <input
                            name="version"
                            type="hidden"
                            value={publicChat.version}
                        />
                        <PublicStarterWizard
                            options={publicChat}
                            project={starterProject}
                            credits={starterCredits}
                            onProject={setStarterProject}
                            onCredits={setStarterCredits}
                            onStepChange={setStarterStep}
                        />
                    </ActionForm>
                </section>
            )}
            <p className="text-sm text-muted-foreground">
                {t(
                    'Up to 20 typed profile fields. Visibility is enforced by the server; values are not included in CRM events. Required fields apply on the next profile update.',
                )}
            </p>
            {fields.map((f) => (
                <FieldEditor key={`${f.key}:${f.version}`} field={f} />
            ))}
            <FieldEditor />
        </ManagementShell>
    );
}
