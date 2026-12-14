import { useT } from '@/platform/i18n';
import { router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import OnboardingCover from '@/components/onboarding-cover';
import type { BrandConfiguration } from './branding-form';

export default function OnboardingCoverForm({
    brand,
}: {
    brand: BrandConfiguration;
}) {
    const t = useT();
    const [preview, setPreview] = useState<string | null>(null);
    const [resetting, setResetting] = useState(false);
    const form = useForm({
        version: brand.version,
        action: 'replace',
        onboarding_cover: null as File | null,
        public_assets_confirmed: false,
    });
    useEffect(() => {
        if (!form.data.onboarding_cover) {
            setPreview(null);
            return;
        }
        const url = URL.createObjectURL(form.data.onboarding_cover);
        setPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [form.data.onboarding_cover]);
    const clearCustom = (action: 'remove' | 'default') => {
        if (
            !window.confirm(
                t(
                    'Restore the default cover? Other identity settings will be retained.',
                    'Restaurar a capa padrão? As demais configurações de identidade serão preservadas.',
                ),
            )
        )
            return;
        setResetting(true);
        router.post(
            '/operator/installation/branding/cover',
            { version: brand.version, action },
            {
                preserveScroll: true,
                onError: (errors) => form.setError(errors),
                onFinish: () => setResetting(false),
            },
        );
    };
    return (
        <section
            className="space-y-4 border-t pt-6"
            aria-labelledby="onboarding-cover-title"
        >
            <header className="space-y-2">
                <h2 id="onboarding-cover-title" className="font-medium">
                    {t('Onboarding cover', 'Capa de boas-vindas')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Decorative image for sign-in and account setup. Access controls remain unchanged.',
                        'Imagem decorativa para entrar e criar a conta. Os controles de acesso permanecem inalterados.',
                    )}
                </p>
                <p className="text-xs text-muted-foreground">
                    {brand.onboarding_cover_customized
                        ? t('Custom cover', 'Capa personalizada')
                        : t('Default aiBlue cover', 'Capa padrão aiBlue')}
                </p>
            </header>
            <div className="grid min-w-0 gap-4 md:grid-cols-2">
                <div className="min-w-0 space-y-2">
                    <p className="text-sm font-medium">
                        {t('Desktop preview', 'Prévia no computador')}
                    </p>
                    <OnboardingCover
                        url={preview || brand.onboarding_cover.url}
                        preview={!!preview}
                        className="aspect-video rounded-lg"
                    />
                </div>
                <div className="min-w-0 space-y-2">
                    <p className="text-sm font-medium">
                        {t('Mobile preview', 'Prévia no celular')}
                    </p>
                    <div className="mx-auto w-full max-w-[390px] overflow-hidden rounded-lg border">
                        <OnboardingCover
                            url={preview || brand.onboarding_cover.url}
                            preview={!!preview}
                            className="h-20"
                        />
                        <div
                            className="space-y-2 bg-background p-4"
                            aria-hidden="true"
                        >
                            <div className="h-2 w-1/3 rounded bg-muted" />
                            <div className="h-8 rounded border" />
                            <div className="h-8 rounded border" />
                        </div>
                    </div>
                </div>
            </div>
            <p className="text-xs text-muted-foreground">
                {t(
                    'A wide image around 16:9 works best. Cropping does not change your original file.',
                    'Uma imagem larga, próxima de 16:9, funciona melhor. O recorte não altera seu arquivo original.',
                )}
            </p>
            <p className="text-xs text-muted-foreground">
                {t(
                    'An unavailable custom image falls back to the local default without blocking access.',
                    'Uma imagem personalizada indisponível usa o padrão local sem impedir o acesso.',
                )}
            </p>
            <form
                className="space-y-4"
                aria-busy={form.processing}
                onSubmit={(event) => {
                    event.preventDefault();
                    form.post('/operator/installation/branding/cover', {
                        forceFormData: true,
                        preserveScroll: true,
                    });
                }}
            >
                <div className="space-y-2">
                    <Label htmlFor="onboarding-cover-file">
                        {t(
                            'Cover image (PNG, JPEG or WebP)',
                            'Imagem da capa (PNG, JPEG ou WebP)',
                        )}
                    </Label>
                    <Input
                        id="onboarding-cover-file"
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        className="min-h-11"
                        onChange={(event) => {
                            const file = event.target.files?.[0] ?? null;
                            form.clearErrors('onboarding_cover');
                            if (file && file.size > 524288) {
                                form.setData('onboarding_cover', null);
                                form.setError(
                                    'onboarding_cover',
                                    'branding_image_size',
                                );
                                return;
                            }
                            form.setData('onboarding_cover', file);
                        }}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t(
                            '512 KiB; up to 2 MP / 2048 px per side.',
                            '512 KiB; até 2 MP / 2048 px por lado.',
                        )}
                    </p>
                </div>
                <label className="flex min-h-11 items-center gap-3 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.public_assets_confirmed}
                        onChange={(event) =>
                            form.setData(
                                'public_assets_confirmed',
                                event.target.checked,
                            )
                        }
                    />
                    {t(
                        'This image is public and contains no private information.',
                        'Esta imagem é pública e não contém informações privadas.',
                    )}
                </label>
                {Object.keys(form.errors).length > 0 && (
                    <p role="alert" className="text-sm text-destructive">
                        {form.errors.version
                            ? t(
                                  'Settings changed in another tab. Refresh and review before saving.',
                                  'As configurações mudaram em outra aba. Recarregue e revise antes de salvar.',
                              )
                            : t(
                                  'Review the image format, limits and public-use confirmation.',
                                  'Revise o formato, os limites e a confirmação de uso público da imagem.',
                              )}
                    </p>
                )}
                <Button
                    type="submit"
                    className="min-h-11"
                    disabled={
                        form.processing ||
                        resetting ||
                        !form.data.onboarding_cover ||
                        !form.data.public_assets_confirmed ||
                        !!form.errors.version
                    }
                >
                    {t('Replace cover', 'Substituir capa')}
                </Button>
            </form>
            <div className="flex flex-wrap gap-3">
                {brand.onboarding_cover_customized && (
                    <Button
                        variant="outline"
                        className="min-h-11"
                        disabled={resetting || form.processing}
                        onClick={() => clearCustom('remove')}
                    >
                        {t('Remove custom cover', 'Remover capa personalizada')}
                    </Button>
                )}
                <Button
                    variant="outline"
                    className="min-h-11"
                    disabled={
                        !brand.onboarding_cover_customized ||
                        resetting ||
                        form.processing
                    }
                    onClick={() => clearCustom('default')}
                >
                    {t('Restore default cover', 'Restaurar capa padrão')}
                </Button>
            </div>
        </section>
    );
}
