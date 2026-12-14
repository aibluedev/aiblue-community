import { Head, Link } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { api, base, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useLocale, useT } from '@/platform/i18n';
import PlatformLayout from '@/platform/layout';

export default function CalendarAvailability({
    workspace,
    project,
    calendars,
}: {
    workspace: Workspace;
    project: { id: string };
    calendars: { id: string; name: string }[];
}) {
    const t = useT();
    const locale = useLocale();
    const path = `${base(workspace)}/projects/${project.id}/connectors`;
    const [pending, setPending] = useState(false);
    const [error, setError] = useState(false);
    const [result, setResult] = useState<
        { start: string; end: string }[] | null
    >(null);
    const title = t('Calendar availability', 'Disponibilidade na agenda');
    const day = (offset: number) =>
        new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);
    const format = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'UTC',
    });
    const check = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const fields = new FormData(event.currentTarget);
        const from = fields.get('from');
        const to = fields.get('to');
        setResult(null);
        if (
            typeof from !== 'string' ||
            typeof to !== 'string' ||
            !from ||
            !to
        ) {
            setError(true);
            return;
        }
        setPending(true);
        setError(false);
        try {
            const data = await api<{ busy: { start: string; end: string }[] }>(
                `${path}/official/google_calendar/availability`,
                {
                    calendar: fields.get('calendar'),
                    from: `${from}T00:00:00Z`,
                    to: `${to}T00:00:00Z`,
                    timeZone: 'UTC',
                },
            );
            setResult(data.busy);
        } catch {
            setError(true);
        } finally {
            setPending(false);
        }
    };

    return (
        <PlatformLayout>
            <Head title={title} />
            <main className="mx-auto w-full max-w-2xl space-y-5 p-4 sm:p-8">
                <Link className="underline" href={path}>
                    {t('connectors.title')}
                </Link>
                <h1 className="text-2xl font-semibold">{title}</h1>
                {calendars.length === 0 ? (
                    <p>
                        {t(
                            'Ask the project manager to connect a calendar.',
                            'Peça ao responsável pelo projeto para conectar uma agenda.',
                        )}
                    </p>
                ) : (
                    <form
                        onSubmit={check}
                        className="surface space-y-4 rounded-xl border p-5"
                    >
                        <label className="grid gap-1">
                            {t('Calendar', 'Agenda')}
                            <select
                                name="calendar"
                                className="rounded-md border bg-background p-2"
                            >
                                {calendars.map((calendar) => (
                                    <option
                                        key={calendar.id}
                                        value={calendar.id}
                                    >
                                        {calendar.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label>
                                {t('From (UTC)', 'De (UTC)')}
                                <Input
                                    name="from"
                                    type="date"
                                    defaultValue={day(0)}
                                    required
                                />
                            </label>
                            <label>
                                {t('Until (UTC)', 'Até (UTC)')}
                                <Input
                                    name="to"
                                    type="date"
                                    defaultValue={day(7)}
                                    required
                                />
                            </label>
                        </div>
                        <Button disabled={pending}>
                            {t(
                                'Check availability',
                                'Consultar disponibilidade',
                            )}
                        </Button>
                    </form>
                )}
                {error && (
                    <p role="alert">
                        {t(
                            'Availability could not be checked.',
                            'Não foi possível consultar a disponibilidade.',
                        )}
                    </p>
                )}
                {result && (
                    <section
                        aria-live="polite"
                        className="surface rounded-xl border p-5"
                    >
                        <h2 className="font-semibold">
                            {t('Busy times (UTC)', 'Horários ocupados (UTC)')}
                        </h2>
                        {result.length === 0 ? (
                            <p>
                                {t(
                                    'No busy times in this period.',
                                    'Nenhum horário ocupado neste período.',
                                )}
                            </p>
                        ) : (
                            <ul className="list-inside list-disc">
                                {result.map(({ start, end }, index) => (
                                    <li key={index}>
                                        {format.format(new Date(start))} ·{' '}
                                        {format.format(new Date(end))}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>
                )}
            </main>
        </PlatformLayout>
    );
}
