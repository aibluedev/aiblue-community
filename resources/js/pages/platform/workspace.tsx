import { Head, Link, useForm, usePage, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    Check,
    Folder,
    LockKeyhole,
    MailPlus,
    MessageSquare,
    Users,
} from 'lucide-react';
import { useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import PlatformLayout, { useWords } from '@/platform/layout';
import { useT } from '@/platform/i18n';
import { choosingConnectorProject } from '@/connectors/navigation';
import { PersonalOverview } from '@/analytics/personal-overview';
import type { PersonalOverviewV1 } from '@/analytics/contracts';
type Workspace = { id: string; tenant_id: string; name: string };
type Member = { id: number; name: string; role: string };
export default function WorkspacePage({
    workspaces,
    activeWorkspace,
    records,
    canInvite,
    members,
    overview,
}: {
    workspaces: Workspace[];
    activeWorkspace: Workspace | null;
    records: { id: string; title: string; kind: string }[];
    canInvite: boolean;
    members: Member[];
    overview?: PersonalOverviewV1;
}) {
    const translateUi = useT();
    const t = useWords();
    const tr = useT();
    const page = usePage();
    const forConnectors =
        !activeWorkspace && choosingConnectorProject(page.url);
    const form = useForm({ email: '' });
    const { status } = page.props;
    const revokeTrigger = useRef<HTMLButtonElement | null>(null);
    const [revoking, setRevoking] = useState<Member | null>(null);
    const [removing, setRemoving] = useState(false);
    if (overview) {
        return (
            <PlatformLayout analyticsMode>
                <PersonalOverview view={overview} />
            </PlatformLayout>
        );
    }

    return (
        <PlatformLayout>
            <Head
                title={
                    forConnectors
                        ? tr('connectors.choose_workspace')
                        : (activeWorkspace?.name ?? t.workspace)
                }
            />
            <div className="reading-width">
                {activeWorkspace && (
                    <Button
                        variant="ghost"
                        size="sm"
                        className="mb-6 -ml-3 text-muted-foreground"
                        asChild
                    >
                        <Link href="/dashboard">
                            <ArrowLeft />
                            {t.back}
                        </Link>
                    </Button>
                )}
                <header className="mb-9 space-y-3">
                    <div className="flex items-center gap-2 text-xs text-muted-foreground">
                        <LockKeyhole className="size-3.5" />
                        {t.private}
                    </div>
                    <h1 className="page-title">
                        {forConnectors
                            ? tr('connectors.choose_workspace')
                            : (activeWorkspace?.name ?? t.welcome)}
                    </h1>
                    <p className="page-description">
                        {forConnectors
                            ? tr('connectors.project_scope_notice')
                            : activeWorkspace
                              ? tr(
                                    'A shared space for your team. Manage access and prepare for what comes next.',
                                )
                              : t.intro}
                    </p>
                </header>
                {!activeWorkspace && (
                    <>
                        <div className="mb-3 flex items-center justify-between">
                            <h2 className="text-sm font-medium">
                                {tr('Your workspaces')}
                            </h2>
                            <span className="text-xs text-muted-foreground">
                                {workspaces.length}
                            </span>
                        </div>
                        <div className="grid gap-3">
                            {workspaces.map((w) => (
                                <Link
                                    key={w.id}
                                    href={`/tenants/${w.tenant_id}/workspaces/${w.id}${forConnectors ? '/projects?entry=connectors' : ''}`}
                                    className="group surface flex items-center gap-4 p-5 transition-colors hover:border-input hover:bg-muted"
                                >
                                    <span className="flex size-11 shrink-0 items-center justify-center rounded-lg bg-secondary">
                                        <Folder className="size-5 text-muted-foreground" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <h3 className="truncate font-medium">
                                            {w.name}
                                        </h3>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {tr('Open workspace')}
                                        </p>
                                    </div>
                                    <ArrowRight className="size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-1" />
                                </Link>
                            ))}
                            {!workspaces.length && (
                                <div className="surface p-8 text-center">
                                    <Users className="mx-auto mb-4 size-6 text-muted-foreground" />
                                    <h3 className="font-medium">
                                        {tr('No workspace access yet')}
                                    </h3>
                                    <p className="mt-2 text-sm text-muted-foreground">
                                        {tr(
                                            'Ask your administrator for an invitation to get started.',
                                        )}
                                    </p>
                                </div>
                            )}
                        </div>
                    </>
                )}
                {activeWorkspace && (
                    <>
                        <section className="surface mb-10 p-7 sm:p-9">
                            <MessageSquare className="mb-5 size-6 text-brand" />
                            <h2 className="mb-3 text-xl font-medium">
                                {tr('Projects')}
                            </h2>
                            <p className="mb-6 text-sm leading-6 text-muted-foreground">
                                {tr(
                                    'Chat with published project intelligence and authorized sources.',
                                )}
                            </p>
                            <Button asChild>
                                <Link
                                    href={`/tenants/${activeWorkspace.tenant_id}/workspaces/${activeWorkspace.id}/projects`}
                                >
                                    {tr('Open projects')}
                                    <ArrowRight />
                                </Link>
                            </Button>
                        </section>
                        {records.length > 0 && (
                            <section className="mb-10">
                                <h2 className="mb-3 text-sm font-medium">
                                    {tr('Workspace records')}
                                </h2>
                                <ul className="divide-y rounded-xl border">
                                    {records.map((r) => (
                                        <li
                                            key={r.id}
                                            className="flex items-center gap-3 px-4 py-3 text-sm"
                                        >
                                            <Folder className="size-4 text-muted-foreground" />
                                            <span className="min-w-0 break-words">
                                                {r.title}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}
                        {canInvite && (
                            <div className="space-y-9">
                                <section aria-labelledby="members-title">
                                    <div className="mb-4 flex items-center gap-2">
                                        <Users className="size-4 text-muted-foreground" />
                                        <h2
                                            id="members-title"
                                            className="font-medium"
                                        >
                                            {tr('Members')}
                                        </h2>
                                        <Badge
                                            variant="secondary"
                                            className="ml-auto"
                                        >
                                            {members.length}
                                        </Badge>
                                    </div>
                                    <ul className="divide-y">
                                        {members.map((member) => (
                                            <li
                                                key={member.id}
                                                className="flex flex-wrap items-center gap-3 py-4"
                                            >
                                                <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-secondary text-sm">
                                                    {member.name.charAt(0)}
                                                </span>
                                                <div className="min-w-0 flex-1">
                                                    <p className="truncate text-sm font-medium">
                                                        {member.name}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {tr(
                                                            member.role ===
                                                                'admin'
                                                                ? 'Administrator'
                                                                : 'Member',
                                                        )}
                                                    </p>
                                                </div>
                                                {member.role === 'member' && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        className="text-destructive"
                                                        onClick={(event) => {
                                                            revokeTrigger.current =
                                                                event.currentTarget;
                                                            setRevoking(member);
                                                        }}
                                                    >
                                                        {tr('Revoke access')}
                                                    </Button>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                                <section
                                    className="surface p-5 sm:p-6"
                                    aria-labelledby="invite-title"
                                >
                                    <div className="mb-5 flex gap-3">
                                        <MailPlus className="mt-0.5 size-5 shrink-0 text-muted-foreground" />
                                        <div>
                                            <h2
                                                id="invite-title"
                                                className="font-medium"
                                            >
                                                {t.invite}
                                            </h2>
                                            <p className="mt-1 text-sm text-muted-foreground">
                                                {tr(
                                                    'Send a private invitation to join this workspace.',
                                                )}
                                            </p>
                                        </div>
                                    </div>
                                    <form
                                        onSubmit={(e) => {
                                            e.preventDefault();
                                            form.post(
                                                `/tenants/${activeWorkspace.tenant_id}/workspaces/${activeWorkspace.id}/invitations`,
                                                {
                                                    onSuccess: () =>
                                                        form.reset(),
                                                },
                                            );
                                        }}
                                        aria-busy={form.processing}
                                    >
                                        <div className="field-stack">
                                            <Label htmlFor="invite-email">
                                                {tr('Email address')}
                                            </Label>
                                            <div className="flex flex-col gap-3 sm:flex-row">
                                                <Input
                                                    id="invite-email"
                                                    type="email"
                                                    autoComplete="email"
                                                    required
                                                    placeholder={translateUi(
                                                        'colleague@example.com',
                                                    )}
                                                    value={form.data.email}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'email',
                                                            e.target.value,
                                                        )
                                                    }
                                                    aria-invalid={Boolean(
                                                        form.errors.email,
                                                    )}
                                                    aria-describedby="invite-email-error"
                                                />
                                                <Button
                                                    type="submit"
                                                    className="h-11"
                                                    disabled={form.processing}
                                                >
                                                    {form.processing ? (
                                                        <Spinner />
                                                    ) : (
                                                        <MailPlus />
                                                    )}
                                                    {t.send}
                                                </Button>
                                            </div>
                                            <InputError
                                                id="invite-email-error"
                                                message={form.errors.email}
                                            />
                                        </div>
                                        {typeof status === 'string' && (
                                            <p
                                                role="status"
                                                className="status-message mt-4 flex items-center gap-2"
                                            >
                                                <Check className="size-4" />
                                                {status}
                                            </p>
                                        )}
                                    </form>
                                </section>
                            </div>
                        )}
                    </>
                )}
                {!activeWorkspace && (
                    <p className="mt-8 flex items-start gap-2 text-xs leading-relaxed text-muted-foreground">
                        <LockKeyhole className="mt-0.5 size-3.5 shrink-0" />
                        {tr(
                            'Workspace access is managed by your administrator.',
                        )}
                    </p>
                )}
            </div>
            <Dialog
                open={Boolean(revoking)}
                onOpenChange={(open) => {
                    if (!open && !removing) setRevoking(null);
                }}
            >
                <DialogContent
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        revokeTrigger.current?.focus();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{tr('Revoke access?')}</DialogTitle>
                        <DialogDescription>
                            {tr(
                                'This member will lose access to the tenant and its workspaces.',
                            )}{' '}
                            {revoking?.name}
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            disabled={removing}
                            onClick={() => setRevoking(null)}
                        >
                            {tr('Cancel')}
                        </Button>
                        <Button
                            variant="destructive"
                            disabled={removing}
                            onClick={() => {
                                if (!activeWorkspace || !revoking) return;
                                setRemoving(true);
                                router.delete(
                                    `/tenants/${activeWorkspace.tenant_id}/workspaces/${activeWorkspace.id}/members`,
                                    {
                                        data: { user_id: revoking.id },
                                        onSuccess: () => setRevoking(null),
                                        onFinish: () => setRemoving(false),
                                    },
                                );
                            }}
                        >
                            {removing && <Spinner />}
                            {tr('Revoke access')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </PlatformLayout>
    );
}
