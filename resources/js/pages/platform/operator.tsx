import { Head, Link, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Check, ShieldCheck } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import PlatformLayout, { useWords } from '@/platform/layout';
import { useT } from '@/platform/i18n';
export default function Operator() {
    const t = useWords();
    const tr = useT();
    const { operatorWorkspaces } = usePage<{
        operatorWorkspaces: {
            id: string;
            tenant_id: string;
            name: string;
            billing_url: string | null;
        }[];
    }>().props;
    return (
        <PlatformLayout>
            <Head title={t.operator} />
            <div className="reading-width">
                <div className="mb-8 space-y-3">
                    <Badge variant="secondary">
                        <ShieldCheck className="size-3" />
                        {tr('Local administrator')}
                    </Badge>
                    <h1 className="page-title">{t.operator}</h1>
                    <p className="page-description">{t.operatorInfo}</p>
                </div>
                <p className="mb-6 text-sm text-muted-foreground">
                    {tr(
                        'This installation does not grant aiBlue central authority, license issuance or official release signing.',
                    )}
                </p>
                <section className="surface p-6 sm:p-8">
                    <div className="mb-4 flex items-center gap-3">
                        <span className="flex size-10 items-center justify-center rounded-full bg-success-subtle text-success">
                            <Check className="size-5" />
                        </span>
                        <h2 className="font-medium">
                            {tr('Identity verified')}
                        </h2>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {tr(
                            'Your operator session meets the MFA and recent authentication requirements.',
                        )}
                    </p>
                    <div className="mt-6 flex flex-wrap gap-3 border-t pt-5 text-sm text-muted-foreground">
                        <Button variant="outline" asChild>
                            <Link href="/operator/workspaces">
                                {tr('Workspaces', 'Workspaces')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href="/operator/users">{tr('Users')}</Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href="/operator/plans">
                                {tr('Plans and entitlements')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href="/operator/installation">
                                {tr('Installation settings')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href="/operator/authentication">
                                {tr('User authentication')}
                            </Link>
                        </Button>
                    </div>
                    <details className="mt-5 text-sm">
                        <summary className="cursor-pointer text-muted-foreground">
                            {tr('Advanced settings', 'Configurações avançadas')}
                        </summary>
                        <div className="mt-3">
                            <Button variant="outline" asChild>
                                <Link href="/operator/credit-economics">
                                    {tr('AI costs', 'Custos de IA')}
                                </Link>
                            </Button>
                        </div>
                    </details>
                </section>
                <section className="surface mt-6 space-y-4 p-6">
                    <h2 className="font-medium">
                        {tr('Authorized workspaces')}
                    </h2>
                    {operatorWorkspaces.map((workspace) => (
                        <div
                            key={workspace.id}
                            className="space-y-3 border-t pt-4"
                        >
                            <h3>{workspace.name}</h3>
                            <div className="flex flex-wrap gap-3">
                                <Button
                                    variant="outline"
                                    asChild
                                    className="h-auto min-h-11 whitespace-normal"
                                >
                                    <Link
                                        href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/extensions/access`}
                                    >
                                        {tr(
                                            'Licenses and access',
                                            'Licenças e acesso',
                                        )}
                                    </Link>
                                </Button>
                                {workspace.billing_url && (
                                    <Button variant="outline" asChild>
                                        <Link href={workspace.billing_url}>
                                            {tr('Payments', 'Pagamentos')}
                                        </Link>
                                    </Button>
                                )}
                                <Button variant="outline" asChild>
                                    <Link
                                        href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/integrations`}
                                    >
                                        {tr('API Integrations')}
                                    </Link>
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link
                                        href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/administration/users`}
                                    >
                                        {tr('Users and roles')}
                                    </Link>
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link
                                        href={`/tenants/${workspace.tenant_id}/workspaces/${workspace.id}/core-rights`}
                                    >
                                        {tr('Core rights and workspace')}
                                    </Link>
                                </Button>
                            </div>
                        </div>
                    ))}
                </section>
            </div>
        </PlatformLayout>
    );
}
