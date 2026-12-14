import { useT } from '@/platform/i18n';
import { useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import { api, base, type Workspace } from '@/ai/api';
import ProviderSettings, { type Credential } from '@/ai/provider-settings';
import { Button } from '@/components/ui/button';
import PlatformLayout from '@/platform/layout';
import VoiceSettings, { type VoiceAvailability } from '@/ai/voice-settings';
export default function Integrations({
    workspace,
    credentials,
    voice,
    recording,
    allowUnlisted,
}: {
    workspace: Workspace;
    credentials: Credential[];
    voice: VoiceAvailability;
    recording: VoiceAvailability;
    allowUnlisted: boolean;
}) {
    const translateUi = useT();
    const pt = usePage().props.locale === 'pt_BR';
    const [sharing, setSharing] = useState(allowUnlisted),
        [savingSharing, setSavingSharing] = useState(false),
        [sharingStatus, setSharingStatus] = useState('');
    return (
        <PlatformLayout>
            <Head
                title={translateUi('API Integrations', 'Integrações de API')}
            />
            <div className="mx-auto max-w-3xl space-y-6">
                <Button variant="ghost" asChild>
                    <Link href={`${base(workspace)}/chat`}>
                        {translateUi('Back to chat', 'Voltar ao chat')}
                    </Link>
                </Button>
                <h1 className="text-2xl font-medium">
                    {translateUi('API Integrations', 'Integrações de API')}
                </h1>
                <p className="text-sm leading-6 text-muted-foreground">
                    {translateUi(
                        'Workspace administration · MFA and recent password confirmation.',
                        'Administração do workspace · MFA e confirmação recente de senha.',
                    )}
                </p>
                <section className="space-y-3 rounded-xl border p-4">
                    <h2>
                        {translateUi(
                            'Workspace sharing',
                            'Compartilhamento do workspace',
                        )}
                    </h2>
                    <label className="flex items-start gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={sharing}
                            onChange={(e) => setSharing(e.target.checked)}
                        />
                        {translateUi(
                            'Allow unlisted links: anyone with the link can read the shared snapshot.',
                            'Permitir links não listados: qualquer pessoa com o link poderá ler a cópia compartilhada.',
                        )}
                    </label>
                    <Button
                        disabled={savingSharing}
                        onClick={async () => {
                            setSavingSharing(true);
                            try {
                                await api(`${base(workspace)}/sharing-policy`, {
                                    allow_unlisted: sharing,
                                });
                                setSharingStatus(
                                    translateUi(
                                        'Policy saved.',
                                        'Política salva.',
                                    ),
                                );
                            } catch {
                                setSharingStatus(
                                    translateUi(
                                        'Save failed. Check your authorization.',
                                        'Falha ao salvar. Verifique sua autorização.',
                                    ),
                                );
                            } finally {
                                setSavingSharing(false);
                            }
                        }}
                    >
                        {translateUi(
                            'Save sharing policy',
                            'Salvar política de compartilhamento',
                        )}
                    </Button>
                    <p role="status" className="text-sm">
                        {sharingStatus}
                    </p>
                </section>
                <VoiceSettings workspace={workspace} initial={voice} pt={pt} />
                <VoiceSettings
                    workspace={workspace}
                    initial={recording}
                    pt={pt}
                    kind="recording"
                />
                {credentials.map((credential) => (
                    <ProviderSettings
                        key={credential.provider}
                        workspace={workspace}
                        credential={credential}
                    />
                ))}
            </div>
        </PlatformLayout>
    );
}
