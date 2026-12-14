import { useState, type FormEvent } from 'react';
import { ApiError, api } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/platform/i18n';

type Meeting = {
    title: string;
    start: string;
    end: string;
    timeZone: string;
    allDay: boolean;
};
type Editable = Meeting & { id: string; etag: string };
type Prepared = {
    operation: string;
    action: 'create' | 'update';
    calendar: string;
    after: Meeting;
    recipients: string[];
    meet: boolean;
};
type Outcome = {
    operation: string;
    status: string;
    event?: {
        eventId: string;
        etag: string;
        conference?: { status: string; url?: string };
    };
};

export function CalendarPasswordConfirmation() {
    const t = useT();

    return (
        <p role="alert">
            <a
                className="underline"
                href="/user/confirm-password"
                target="_blank"
                rel="noopener noreferrer"
            >
                {t('navigation.confirm')}
            </a>
        </p>
    );
}

export default function CalendarWrite({
    path,
    calendar,
    timeZone,
    editable,
    guestEffects,
}: {
    path: string;
    calendar: string;
    timeZone: string;
    editable: Editable | null;
    guestEffects: boolean;
}) {
    const t = useT();
    const [draft, setDraft] = useState<Meeting>(
        editable ?? {
            title: '',
            start: '',
            end: '',
            timeZone,
            allDay: false,
        },
    );
    const [guests, setGuests] = useState('');
    const [meet, setMeet] = useState(false);
    const [prepared, setPrepared] = useState<Prepared | null>(null);
    const [outcome, setOutcome] = useState<Outcome | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<'password' | 'action' | null>(null);
    const write = async (step: 'prepare' | 'confirm' | 'recover') => {
        setBusy(true);
        setError(null);
        try {
            if (step === 'prepare') {
                const { title, start, end, timeZone, allDay } = draft;
                setPrepared(
                    await api<Prepared>(`${path}/write`, {
                        step,
                        calendar,
                        action: editable ? 'update' : 'create',
                        draft: {
                            title,
                            start,
                            end,
                            timeZone,
                            allDay,
                            ...(editable
                                ? { eventId: editable.id, etag: editable.etag }
                                : {}),
                        },
                        recipients: guests.split(/[\s,]+/).filter(Boolean),
                        meet,
                    }),
                );
            } else if (prepared) {
                setOutcome(
                    await api<Outcome>(`${path}/write`, {
                        step,
                        operation: prepared.operation,
                    }),
                );
            }
        } catch (failure) {
            setError(
                failure instanceof ApiError && failure.status === 423
                    ? 'password'
                    : 'action',
            );
        } finally {
            setBusy(false);
        }
    };
    const prepare = (event: FormEvent) => {
        event.preventDefault();
        void write('prepare');
    };
    const reset = () => {
        setPrepared(null);
        setOutcome(null);
        setError(null);
    };

    return (
        <section className="space-y-4 rounded-xl border p-4">
            <h2 className="text-lg font-semibold">
                {t(
                    editable
                        ? 'connectors.calendar_write_edit'
                        : 'connectors.calendar_write_create',
                )}
            </h2>
            {error === 'password' && <CalendarPasswordConfirmation />}
            {error === 'action' && (
                <p role="alert">{t('connectors.official_action_failed')}</p>
            )}
            {!prepared ? (
                <form className="space-y-3" onSubmit={prepare}>
                    <p>{t('connectors.calendar_write_format')}</p>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {(['title', 'start', 'end', 'timeZone'] as const).map(
                            (field) => (
                                <label key={field}>
                                    {t(
                                        `connectors.calendar_write_field_${field}`,
                                    )}
                                    <Input
                                        required
                                        value={draft[field]}
                                        dir={field === 'title' ? 'auto' : 'ltr'}
                                        onChange={(event) =>
                                            setDraft({
                                                ...draft,
                                                [field]: event.target.value,
                                            })
                                        }
                                    />
                                </label>
                            ),
                        )}
                    </div>
                    <label className="flex gap-2">
                        <input
                            type="checkbox"
                            checked={draft.allDay}
                            disabled={!!editable}
                            onChange={(event) =>
                                setDraft({
                                    ...draft,
                                    allDay: event.target.checked,
                                })
                            }
                        />
                        {t('connectors.calendar_all_day')}
                    </label>
                    {guestEffects && !editable && (
                        <fieldset className="space-y-2">
                            <label className="block">
                                {t('connectors.calendar_write_recipients')}
                                <Input
                                    value={guests}
                                    dir="ltr"
                                    onChange={(event) =>
                                        setGuests(event.target.value)
                                    }
                                />
                            </label>
                            <label className="flex gap-2">
                                <input
                                    type="checkbox"
                                    checked={meet}
                                    onChange={(event) =>
                                        setMeet(event.target.checked)
                                    }
                                />
                                {t('connectors.calendar_write_meet')}
                            </label>
                        </fieldset>
                    )}
                    <Button disabled={busy} type="submit">
                        {t('connectors.calendar_write_review')}
                    </Button>
                </form>
            ) : (
                <div className="space-y-2" aria-live="polite">
                    <p>
                        {prepared.calendar} · {prepared.after.title}
                    </p>
                    <p>
                        <bdi>{prepared.after.start}</bdi> —{' '}
                        <bdi>{prepared.after.end}</bdi> ·{' '}
                        <bdi>{prepared.after.timeZone}</bdi>
                    </p>
                    <p>
                        {t('connectors.calendar_write_notify')}{' '}
                        {prepared.recipients.length
                            ? prepared.recipients.join(', ')
                            : t('connectors.calendar_write_no_guests')}
                    </p>
                    {prepared.meet && (
                        <p>{t('connectors.calendar_write_meet')}</p>
                    )}
                    {!outcome && (
                        <Button
                            disabled={busy}
                            onClick={() => void write('confirm')}
                        >
                            {t('connectors.calendar_write_confirm')}
                        </Button>
                    )}
                    {outcome && (
                        <>
                            <p role="status">
                                {t(
                                    `connectors.calendar_write_state_${outcome.status}`,
                                )}
                            </p>
                            {outcome.event && (
                                <p>
                                    <bdi>{outcome.event.eventId}</bdi> ·{' '}
                                    <bdi>{outcome.event.etag}</bdi>
                                </p>
                            )}
                            {outcome.event?.conference && (
                                <p>
                                    {t(
                                        `connectors.calendar_write_meet_${outcome.event.conference.status}`,
                                    )}
                                </p>
                            )}
                            {outcome.event?.conference?.url && (
                                <a
                                    className="underline"
                                    href={outcome.event.conference.url}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    {t('connectors.calendar_write_open_meet')}
                                </a>
                            )}
                            {(outcome.status === 'uncertain' ||
                                outcome.status === 'dispatching' ||
                                outcome.event?.conference?.status ===
                                    'pending') && (
                                <Button
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => void write('recover')}
                                >
                                    {t('connectors.calendar_write_recover')}
                                </Button>
                            )}
                            {(outcome.status === 'confirmed' ||
                                outcome.status === 'conflict') && (
                                <Button
                                    variant="outline"
                                    disabled={busy}
                                    onClick={reset}
                                >
                                    {t('connectors.calendar_write_new_draft')}
                                </Button>
                            )}
                        </>
                    )}
                    <p className="text-xs text-muted-foreground">
                        {prepared.operation}
                    </p>
                </div>
            )}
        </section>
    );
}
