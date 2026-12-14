import type { FormDataConvertible } from '@inertiajs/core';
import { Form, Head, Link, usePage } from '@inertiajs/react';
import { useId, type ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/platform/layout';
import { useT, useLocales } from '@/platform/i18n';

export type Workspace = { id: string; tenant_id: string; name: string };
export type Definition = {
    key: string;
    label: string;
    type: string;
    required: boolean;
    visibility: string;
    active: boolean;
    options: string[];
    version: number;
};
export type Custom = {
    definitions: Definition[];
    values: Record<string, string | number | boolean | null>;
};
export type Plan = {
    id: string;
    name: string;
    version: number;
    manual_paid: boolean;
    capabilities: Record<string, boolean>;
    is_free?: boolean;
};
export const capabilities = [
    'chat',
    'documents',
    'knowledge',
    'voice',
    'sharing',
];
export const root = (w?: Workspace | null) =>
    w
        ? `/tenants/${w.tenant_id}/workspaces/${w.id}/administration/users`
        : '/operator/users';

export function ManagementShell({
    title,
    workspace,
    children,
}: {
    title: string;
    workspace?: Workspace | null;
    children: ReactNode;
}) {
    const t = useT();
    const { status } = usePage().props;
    return (
        <PlatformLayout>
            <Head title={t(title)} />
            <div className="reading-width space-y-6">
                <header className="space-y-3">
                    <p className="text-sm text-muted-foreground">
                        {workspace
                            ? `${t('Workspace administration')} · ${workspace.name}`
                            : t('Installation administration')}
                    </p>
                    <h1 className="page-title">{t(title)}</h1>
                    <nav
                        aria-label={t('Administration')}
                        className="flex flex-wrap gap-4 text-sm"
                    >
                        {workspace && (
                            <Link
                                className="underline"
                                href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/administration/teams`}
                            >
                                {t('Project teams', 'Equipes de projetos')}
                            </Link>
                        )}
                        <Link className="underline" href={root(workspace)}>
                            {t('Users')}
                        </Link>
                        <Link
                            className="underline"
                            href={
                                workspace
                                    ? `/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/administration/affiliates`
                                    : '/operator/affiliates'
                            }
                        >
                            {t('Affiliates')}
                        </Link>
                        {!workspace && (
                            <>
                                <Link
                                    className="underline"
                                    href="/operator/user-policy"
                                >
                                    {t('Registration and profile fields')}
                                </Link>
                                <Link
                                    className="underline"
                                    href="/operator/plans"
                                >
                                    {t('Plans and entitlements')}
                                </Link>
                                <Link
                                    className="underline"
                                    href="/operator/credit-economics"
                                >
                                    {t('AI costs', 'Custos de IA')}
                                </Link>
                            </>
                        )}
                    </nav>
                </header>
                {typeof status === 'string' && (
                    <p role="status" className="status-message">
                        {t(status)}
                    </p>
                )}
                {children}
            </div>
        </PlatformLayout>
    );
}
export function ActionForm({
    action,
    method = 'post',
    children,
    label = 'Save',
    resetOnSuccess = false,
    onSuccess,
    transform,
    submitDisabled = false,
}: {
    action: string;
    submitDisabled?: boolean;
    method?: 'post' | 'put' | 'delete';
    children: ReactNode;
    label?: string;
    resetOnSuccess?: boolean;
    onSuccess?: () => void;
    transform?: (
        data: Record<string, unknown>,
    ) => Record<string, FormDataConvertible>;
}) {
    const t = useT();
    return (
        <Form
            action={action}
            method={method}
            transform={transform}
            resetOnSuccess={resetOnSuccess}
            onSuccess={onSuccess}
            options={{ preserveScroll: true }}
            className="space-y-4"
        >
            {({ processing, errors, recentlySuccessful }) => (
                <>
                    {children}
                    {Object.keys(errors).length > 0 && (
                        <div
                            role="alert"
                            className="space-y-1 text-sm text-destructive"
                        >
                            {Object.entries(errors).map(([key, message]) => (
                                <p key={key}>{t(message)}</p>
                            ))}
                        </div>
                    )}
                    <div className="flex items-center gap-3">
                        <Button
                            disabled={processing || submitDisabled}
                            aria-busy={processing}
                        >
                            {t(processing ? 'Saving…' : label)}
                        </Button>
                        {recentlySuccessful && (
                            <span
                                role="status"
                                className="text-sm text-success"
                            >
                                {t('Saved')}
                            </span>
                        )}
                    </div>
                </>
            )}
        </Form>
    );
}
export function Field({
    name,
    label,
    value,
    type = 'text',
    required,
    maxLength,
}: {
    name: string;
    label: string;
    value?: string | number | null;
    type?: string;
    required?: boolean;
    maxLength?: number;
}) {
    const t = useT();
    const id = useId();
    return (
        <div className="space-y-2">
            <Label htmlFor={id}>{t(label)}</Label>
            <Input
                id={id}
                name={name}
                type={type}
                defaultValue={value ?? ''}
                required={required}
                maxLength={maxLength}
            />
        </div>
    );
}
export function Select({
    name,
    label,
    value,
    choices,
    onChange,
}: {
    name: string;
    label: string;
    value?: string;
    choices: [string, string][];
    onChange?: (value: string) => void;
}) {
    const t = useT();
    const id = useId();
    return (
        <div className="space-y-2">
            <Label htmlFor={id}>{t(label)}</Label>
            <select
                id={id}
                name={name}
                defaultValue={value}
                onChange={(event) => onChange?.(event.target.value)}
                className="h-10 w-full rounded-md border bg-background px-3 text-sm"
            >
                {choices.map(([key, title]) => (
                    <option key={key} value={key}>
                        {t(title)}
                    </option>
                ))}
            </select>
        </div>
    );
}
export function Toggle({
    name,
    label,
    checked = false,
}: {
    name: string;
    label: string;
    checked?: boolean;
}) {
    const t = useT();
    return (
        <label className="flex items-center gap-3 text-sm">
            <input type="hidden" name={name} value="0" />
            <input
                className="size-4 accent-brand"
                name={name}
                type="checkbox"
                value="1"
                defaultChecked={checked}
            />
            {t(label)}
        </label>
    );
}
export function CustomFields({ custom }: { custom: Custom }) {
    return (
        <>
            {custom.definitions.map((f) =>
                f.type === 'boolean' ? (
                    <Toggle
                        key={f.key}
                        name={`custom[${f.key}]`}
                        label={f.label}
                        checked={custom.values[f.key] === true}
                    />
                ) : f.type === 'select' ? (
                    <Select
                        key={f.key}
                        name={`custom[${f.key}]`}
                        label={f.label + (f.required ? ' *' : '')}
                        value={String(custom.values[f.key] ?? '')}
                        choices={[
                            ['', 'Choose'],
                            ...f.options.map((o) => [o, o] as [string, string]),
                        ]}
                    />
                ) : (
                    <Field
                        key={f.key}
                        name={`custom[${f.key}]`}
                        label={f.label}
                        required={f.required}
                        value={String(custom.values[f.key] ?? '')}
                        type={
                            f.type === 'number'
                                ? 'number'
                                : f.type === 'date'
                                  ? 'date'
                                  : 'text'
                        }
                        maxLength={500}
                    />
                ),
            )}
        </>
    );
}
export function PersonalFields({
    personal,
    custom,
}: {
    personal: {
        phone?: string | null;
        country?: string | null;
        language?: string;
        management_version?: number;
    };
    custom: Custom;
}) {
    const locales = useLocales();
    const choices = locales.map(
        (l) => [l.locale, l.native_name] as [string, string],
    );
    if (
        personal.language &&
        !locales.some((l) => l.locale === personal.language)
    )
        choices.push([personal.language, personal.language]);
    return (
        <>
            <input
                type="hidden"
                name="management_version"
                value={personal.management_version}
            />
            <Field
                name="phone"
                label="Phone (optional)"
                value={personal.phone}
                type="tel"
                maxLength={40}
            />
            <Field
                name="country"
                label="Country code (optional, e.g. BR)"
                value={personal.country}
                maxLength={2}
            />
            <Select
                name="language"
                label="Language"
                value={personal.language ?? 'pt_BR'}
                choices={choices}
            />
            <CustomFields custom={custom} />
        </>
    );
}
