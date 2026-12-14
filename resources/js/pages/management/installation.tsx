import { useT } from '@/platform/i18n';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import PlatformLayout from '@/platform/layout';
import BrandingForm, { type BrandConfiguration } from './branding-form';

type Commercial = {
    version: string;
    default_currency: string;
    currencies: Record<string, number>;
    examples: { currency: string; pt_BR: string; en: string }[];
};

function CurrencyForm({ commercial }: { commercial: Commercial; pt: boolean }) {
    const translateUi = useT();
    const t = translateUi;
    const form = useForm({
        version: commercial.version,
        default_currency: commercial.default_currency,
    });
    return (
        <form
            className="surface space-y-5 p-5 sm:p-7"
            onSubmit={(e) => {
                e.preventDefault();
                form.put('/operator/installation/currency', {
                    preserveScroll: true,
                    onSuccess: (page) => {
                        const next = page.props.commercial as Commercial;
                        const saved = {
                            version: next.version,
                            default_currency: next.default_currency,
                        };
                        form.setData(saved);
                        form.setDefaults(saved);
                    },
                });
            }}
            aria-busy={form.processing}
        >
            <div className="space-y-2">
                <Label htmlFor="installation-currency">
                    {t(
                        'Default currency for future commercial configuration',
                        'Moeda padrão para configuração comercial futura',
                    )}
                </Label>
                <select
                    id="installation-currency"
                    className="rounded-lg border bg-background px-3 py-2 text-foreground focus-visible:ring-2 focus-visible:ring-ring"
                    value={form.data.default_currency}
                    onChange={(e) =>
                        form.setData('default_currency', e.target.value)
                    }
                    aria-describedby="currency-description currency-effective"
                    aria-invalid={!!form.errors.default_currency}
                >
                    {Object.entries(commercial.currencies).map(
                        ([code, digits]) => (
                            <option key={code} value={code}>
                                {code} · {digits}{' '}
                                {t('decimal places', 'casas decimais')}
                            </option>
                        ),
                    )}
                </select>
                <p
                    id="currency-effective"
                    className="text-sm text-muted-foreground"
                >
                    {t('Saved default:', 'Padrão salvo:')}{' '}
                    {commercial.default_currency}
                </p>
            </div>
            <p
                id="currency-description"
                className="text-sm text-muted-foreground"
            >
                {t(
                    'Independent of language and country. Changing this default does not convert historical amounts, change provider costs or credits, or enable payments.',
                    'Independente do idioma e do país. Alterar este padrão não converte valores históricos, não muda custos de provedores ou créditos e não habilita pagamentos.',
                )}
            </p>
            {form.errors.version && (
                <p role="alert" className="text-sm text-destructive">
                    {t(
                        'Another administrator changed these settings. Your selection was preserved. Refresh and review before saving.',
                        'Outro administrador alterou estas configurações. Sua seleção foi preservada. Recarregue e revise antes de salvar.',
                    )}
                </p>
            )}
            {form.errors.default_currency && (
                <p role="alert" className="text-sm text-destructive">
                    {t(
                        'Choose one of the supported currencies.',
                        'Escolha uma das moedas compatíveis.',
                    )}
                </p>
            )}
            <Button
                type="submit"
                disabled={
                    form.processing || !form.isDirty || !!form.errors.version
                }
            >
                {form.processing
                    ? t('Saving…', 'Salvando…')
                    : t('Save default currency', 'Salvar moeda padrão')}
            </Button>
        </form>
    );
}

export default function Installation({
    commercial,
    brandConfiguration,
}: {
    commercial: Commercial;
    brandConfiguration: BrandConfiguration;
}) {
    const translateUi = useT();
    const page = usePage();
    const pt = page.props.locale === 'pt_BR';
    const t = translateUi;
    return (
        <PlatformLayout>
            <Head
                title={t(
                    'Installation settings',
                    'Configurações da instalação',
                )}
            />
            <div className="reading-width space-y-6">
                <header className="space-y-3">
                    <Link href="/operator" className="text-sm underline">
                        {t('Administration', 'Administração')}
                    </Link>
                    <h1 className="page-title">
                        {t(
                            'Installation settings',
                            'Configurações da instalação',
                        )}
                    </h1>
                    <p className="page-description">
                        {t(
                            'Operator defaults for this installation. Personal settings and tenant accounting stay separate.',
                            'Padrões do operador para esta instalação. Configurações pessoais e contabilidade dos tenants permanecem separadas.',
                        )}
                    </p>
                </header>
                {page.props.status === 'installation_currency_updated' && (
                    <p role="status" className="text-sm text-success">
                        {t(
                            'Default saved. Historical values were preserved.',
                            'Padrão salvo. Valores históricos foram preservados.',
                        )}
                    </p>
                )}
                {page.props.status === 'installation_branding_updated' && (
                    <p role="status" className="text-sm text-success">
                        {t(
                            'Installation identity saved.',
                            'Identidade da instalação salva.',
                        )}
                    </p>
                )}
                <BrandingForm brand={brandConfiguration} pt={pt} />
                <CurrencyForm commercial={commercial} pt={pt} />
                <section className="surface space-y-3 p-5 sm:p-7">
                    <h2 className="font-medium">
                        {t('Precision examples', 'Exemplos de precisão')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Synthetic examples with the same 1,234,567 minor units, not prices or exchange-rate comparisons. No currency conversion or cash-rounding policy is applied.',
                            'Exemplos sintéticos com as mesmas 1.234.567 unidades mínimas, não são preços nem comparação cambial. Não há conversão de moeda ou regra de arredondamento de numerário.',
                        )}
                    </p>
                    <ul className="space-y-2 text-sm">
                        {commercial.examples.map((e) => (
                            <li key={e.currency}>{pt ? e.pt_BR : e.en}</li>
                        ))}
                    </ul>
                </section>
            </div>
        </PlatformLayout>
    );
}
