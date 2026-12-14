import OnboardingCoverForm from './onboarding-cover-form';
import { useT } from '@/platform/i18n';
import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

export type BrandConfiguration = {
    version: string;
    name: string;
    description: string;
    primary: string | null;
    accent: string | null;
    logo_url: string | null;
    favicon_url: string;
    customized: boolean;
    onboarding_cover: { url: string; digest: string; mime: string };
    onboarding_cover_customized: boolean;
};

function ImagePreview({
    file,
    saved,
    label,
}: {
    file: File | null;
    saved: string | null;
    label: string;
}) {
    const [preview, setPreview] = useState<string | null>(null);
    useEffect(() => {
        if (!file) {
            setPreview(null);
            return;
        }
        const url = URL.createObjectURL(file);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [file]);
    return preview || saved ? (
        <img
            src={preview || saved!}
            alt={label}
            className="size-12 rounded-lg border object-contain"
        />
    ) : null;
}

export default function BrandingForm({
    brand,
}: {
    brand: BrandConfiguration;
    pt: boolean;
}) {
    const translateUi = useT();
    const t = translateUi;
    const form = useForm({
        version: brand.version,
        name: brand.name,
        description: brand.description,
        primary: brand.primary || '#262626',
        accent: brand.accent || '#2563eb',
        logo: null as File | null,
        favicon: null as File | null,
        remove_logo: false,
        remove_favicon: false,
        public_assets_confirmed: false,
    });
    const [resetting, setResetting] = useState(false);
    const errorLabels: Record<string, string> = {
        name: t('Application name', 'Nome da aplicação'),
        description: t('Short public description', 'Descrição pública curta'),
        primary: t('Primary color', 'Cor primária'),
        accent: t('Accent color', 'Cor de destaque'),
        logo: 'Logo',
        favicon: 'Favicon',
        public_assets_confirmed: t(
            'Public identity confirmation',
            'Confirmação de identidade pública',
        ),
    };
    return (
        <section className="surface space-y-5 p-5 sm:p-7">
            <header className="space-y-2">
                <h2 className="font-medium">
                    {t('Installation identity', 'Identidade da instalação')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Applies to this installation, including sign-in. Project instructions, permissions and accounting remain separate.',
                        'Aplica-se a esta instalação, inclusive ao login. Instruções dos projetos, permissões e contabilidade permanecem separadas.',
                    )}
                </p>
            </header>
            <form
                className="space-y-5"
                aria-busy={form.processing}
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/operator/installation/branding', {
                        forceFormData: true,
                        preserveScroll: true,
                    });
                }}
            >
                <div className="space-y-2">
                    <Label htmlFor="brand-name">
                        {t('Application name', 'Nome da aplicação')}
                    </Label>
                    <Input
                        id="brand-name"
                        value={form.data.name}
                        maxLength={80}
                        required
                        onChange={(e) => form.setData('name', e.target.value)}
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="brand-description">
                        {t(
                            'Short public description',
                            'Descrição pública curta',
                        )}
                    </Label>
                    <Input
                        id="brand-description"
                        value={form.data.description}
                        maxLength={240}
                        onChange={(e) =>
                            form.setData('description', e.target.value)
                        }
                    />
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Use only public information. Private chat and documents remain excluded from metadata and search indexing.',
                            'Use apenas informações públicas. Chat e documentos privados ficam fora dos metadados e da indexação de busca.',
                        )}
                    </p>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    {(['primary', 'accent'] as const).map((key) => (
                        <div key={key} className="space-y-2">
                            <Label htmlFor={`brand-${key}`}>
                                {key === 'primary'
                                    ? t('Primary color', 'Cor primária')
                                    : t('Accent color', 'Cor de destaque')}
                            </Label>
                            <Input
                                id={`brand-${key}`}
                                type="color"
                                className="w-20"
                                value={form.data[key]}
                                onChange={(e) =>
                                    form.setData(key, e.target.value)
                                }
                            />
                        </div>
                    ))}
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    {(['logo', 'favicon'] as const).map((key) => (
                        <div key={key} className="space-y-2">
                            <Label htmlFor={`brand-${key}`}>
                                {key === 'logo'
                                    ? t(
                                          'Logo (PNG, JPEG or WebP)',
                                          'Logo (PNG, JPEG ou WebP)',
                                      )
                                    : 'Favicon (PNG)'}
                            </Label>
                            <Input
                                id={`brand-${key}`}
                                type="file"
                                accept={
                                    key === 'logo'
                                        ? 'image/png,image/jpeg,image/webp'
                                        : 'image/png'
                                }
                                onChange={(e) =>
                                    form.setData(
                                        key,
                                        e.target.files?.[0] || null,
                                    )
                                }
                            />
                            <p className="text-xs text-muted-foreground">
                                {key === 'logo'
                                    ? t(
                                          '512 KiB; up to 2 MP / 2048 px per side.',
                                          '512 KiB; até 2 MP / 2048 px por lado.',
                                      )
                                    : t(
                                          '512 KiB; square, 16–256 px.',
                                          '512 KiB; quadrado, 16–256 px.',
                                      )}
                            </p>
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data[`remove_${key}`]}
                                    onChange={(e) =>
                                        form.setData(
                                            `remove_${key}`,
                                            e.target.checked,
                                        )
                                    }
                                />
                                {t(
                                    'Remove saved image',
                                    'Remover imagem salva',
                                )}
                            </label>
                        </div>
                    ))}
                </div>
                <div
                    className="space-y-3 rounded-lg border p-4"
                    aria-label={t('Identity preview', 'Prévia da identidade')}
                >
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Preview · colors are adjusted for contrast after saving in both themes.',
                            'Prévia · as cores são ajustadas para contraste após salvar, nos dois temas.',
                        )}
                    </p>
                    <div className="flex items-center gap-3">
                        <ImagePreview
                            file={form.data.logo}
                            saved={
                                form.data.remove_logo ? null : brand.logo_url
                            }
                            label={t('Logo preview', 'Prévia do logo')}
                        />
                        <strong className="break-words">
                            {form.data.name}
                        </strong>
                        <ImagePreview
                            file={form.data.favicon}
                            saved={
                                form.data.remove_favicon
                                    ? null
                                    : brand.favicon_url
                            }
                            label={t('Favicon preview', 'Prévia do favicon')}
                        />
                    </div>
                    <p className="text-sm break-words">
                        {form.data.description}
                    </p>
                    <div className="flex gap-2" aria-hidden="true">
                        <span
                            className="size-6 rounded-full border"
                            style={{ backgroundColor: form.data.primary }}
                        />
                        <span
                            className="size-6 rounded-full border"
                            style={{ backgroundColor: form.data.accent }}
                        />
                    </div>
                </div>
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        className="mt-1"
                        required
                        checked={form.data.public_assets_confirmed}
                        onChange={(e) =>
                            form.setData(
                                'public_assets_confirmed',
                                e.target.checked,
                            )
                        }
                    />
                    {t(
                        'I authorize the name, description and selected images to be publicly visible as this installation’s identity.',
                        'Autorizo a exibição pública do nome, descrição e imagens selecionadas como identidade desta instalação.',
                    )}
                </label>
                {Object.entries(form.errors).map(([key]) => (
                    <p
                        key={key}
                        role="alert"
                        className="text-sm text-destructive"
                    >
                        {key === 'version'
                            ? t(
                                  'Settings changed in another tab. Your draft is preserved; refresh and review before saving.',
                                  'As configurações mudaram em outra aba. Seu rascunho foi preservado; recarregue e revise antes de salvar.',
                              )
                            : `${t('Review the field:', 'Revise o campo:')} ${errorLabels[key] || t('Installation identity', 'Identidade da instalação')}. ${t('Use the stated formats and limits.', 'Use os formatos e limites indicados.')}`}
                    </p>
                ))}
                <Button
                    disabled={form.processing || !!form.errors.version}
                    type="submit"
                >
                    {form.processing
                        ? t('Saving…', 'Salvando…')
                        : t(
                              'Save installation identity',
                              'Salvar identidade da instalação',
                          )}
                </Button>
            </form>
            <OnboardingCoverForm brand={brand} />
            {brand.customized && (
                <div className="space-y-2 border-t pt-4">
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={resetting}
                            onChange={(e) => setResetting(e.target.checked)}
                        />
                        {t(
                            'Restore the default aiBlue identity. Retain currency and private historical assets.',
                            'Restaurar a identidade padrão aiBlue. Preservar moeda e imagens históricas privadas.',
                        )}
                    </label>
                    <Button
                        variant="outline"
                        disabled={!resetting || form.processing}
                        onClick={() =>
                            router.post(
                                '/operator/installation/branding/reset',
                                { version: brand.version },
                                { onError: (errors) => form.setError(errors) },
                            )
                        }
                    >
                        {t('Reset identity', 'Restaurar identidade')}
                    </Button>
                </div>
            )}
        </section>
    );
}
