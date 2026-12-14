import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { ApiError, api, base, type Workspace } from '@/ai/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import CalendarWrite, {
    CalendarPasswordConfirmation,
} from '@/connectors/calendar-write';
import ProviderMark from '@/connectors/provider-mark';
import PlatformLayout from '@/platform/layout';
import { useT, useLocale } from '@/platform/i18n';

type Calendar = {
    id: string;
    name: string;
    timeZone: string;
    accessRole?: 'reader' | 'writer' | 'owner';
};
type Event = {
    id: string;
    title: string;
    start: string;
    end: string;
    allDay: boolean;
    timeZone: string;
    recurringEventId: string | null;
    etag: string | null;
};
type Result = {
    items?: Event[];
    busy?: { start: string; end: string }[];
    next?: string | null;
    incomplete?: boolean;
};
export default function OfficialConnector({
    workspace,
    project,
    provider,
    entitled,
    configured,
    canManage,
    account,
    callback,
    customerAccess,
    writeEnabled = false,
    guestEffectsEnabled = false,
    scheduling,
}: {
    workspace: Workspace;
    project: { id: string };
    provider: string;
    entitled: boolean;
    configured: boolean;
    canManage: boolean;
    account: { status: string; selection: Calendar[] } | null;
    callback: string | null;
    customerAccess?: {
        plans: Record<string, string>;
        enabled: string[];
    } | null;
    writeEnabled?: boolean;
    guestEffectsEnabled?: boolean;
    scheduling?: { href: string; label: string } | null;
}) {
    const t = useT();
    const locale = useLocale();
    const path = `${base(workspace)}/projects/${project.id}/connectors/official/${provider}`;
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<
        'password' | 'official_action_failed' | 'action_failed' | null
    >(null);
    const [choices, setChoices] = useState<Calendar[]>([]);
    const [choiceNext, setChoiceNext] = useState<string | null>(null);
    const [selected, setSelected] = useState<string[]>(
        account?.selection.map((c) => c.id) ?? [],
    );
    const [calendar, setCalendar] = useState(account?.selection[0]?.id ?? '');
    const [from, setFrom] = useState(() =>
        new Date().toISOString().replace(/\.\d{3}Z$/, 'Z'),
    );
    const [to, setTo] = useState(() =>
        new Date(Date.now() + 7 * 86400000)
            .toISOString()
            .replace(/\.\d{3}Z$/, 'Z'),
    );
    const [zone, setZone] = useState(
        () => Intl.DateTimeFormat().resolvedOptions().timeZone,
    );
    const [result, setResult] = useState<Result | null>(null);
    const [kind, setKind] = useState('events');
    const [editing, setEditing] = useState<(Event & { etag: string }) | null>(
        null,
    );
    const calendarConnected =
        account !== null &&
        ['connected', 'renewal_required'].includes(account.status);
    const writeCalendar = calendarConnected
        ? account.selection.find(
              (choice) =>
                  choice.id === calendar &&
                  (choice.accessRole === 'writer' ||
                      choice.accessRole === 'owner'),
          )
        : undefined;
    const [notice, setNotice] = useState('');
    const [customerPlans, setCustomerPlans] = useState(
        customerAccess?.enabled ?? [],
    );
    const [accessMessage, setAccessMessage] = useState('');
    const [savingAccess, setSavingAccess] = useState(false);
    const saveCustomerAccess = async () => {
        setSavingAccess(true);
        setAccessMessage('');
        try {
            await api(path + '/customer-access', { plans: customerPlans });
            setAccessMessage(t('Access saved.', 'Acesso salvo.'));
        } catch {
            setAccessMessage(
                t(
                    'Could not save access. Confirm your password and try again.',
                    'Não foi possível salvar. Confirme sua senha e tente novamente.',
                ),
            );
        } finally {
            setSavingAccess(false);
        }
    };

    useEffect(() => {
        setEditing(null);
        setSelected(account?.selection.map((c) => c.id) ?? []);
        setCalendar(account?.selection[0]?.id ?? '');
        setResult(null);
        setChoices([]);
        setChoiceNext(null);
    }, [account, entitled, canManage]);
    const act = async (action: string, cursor?: string | null) => {
        setBusy(true);
        setError(null);
        setNotice('');
        if (!['events', 'availability', 'calendars'].includes(action))
            setResult(null);
        try {
            const r = await api<Result & { items?: Calendar[] }>(
                `${path}/actions`,
                {
                    action,
                    ids: selected,
                    calendar,
                    from,
                    to,
                    timeZone: zone,
                    cursor,
                },
            );
            if (action === 'calendars') {
                setChoices(r.items ?? []);
                setChoiceNext(r.next ?? null);
            } else if (action === 'events' || action === 'availability') {
                setResult(r);
                setKind(action);
            } else {
                setNotice(t('connectors.saved'));
                router.reload({ only: ['account'] });
            }
        } catch (failure) {
            setResult(null);
            if (failure instanceof ApiError && failure.status === 423) {
                setError('password');
            } else {
                setError('official_action_failed');
                router.reload({ only: ['account', 'entitled'] });
            }
        } finally {
            setBusy(false);
        }
    };
    const connect = async (intent: 'read' | 'write' = 'read') => {
        setBusy(true);
        setError(null);
        try {
            const r = await api<{ url: string }>(`${path}/oauth`, { intent });
            window.location.assign(r.url);
        } catch (failure) {
            setError(
                failure instanceof ApiError && failure.status === 423
                    ? 'password'
                    : 'action_failed',
            );
            setBusy(false);
        }
    };
    const date = (value: string, event: Event) =>
        event.allDay
            ? value
            : new Intl.DateTimeFormat(locale, {
                  dateStyle: 'medium',
                  timeStyle: 'short',
                  timeZone: event.timeZone,
              }).format(new Date(value));
    return (
        <PlatformLayout>
            <Head title={t('connectors.calendar_name')} />
            <div className="mx-auto max-w-5xl space-y-6 p-4 sm:p-8">
                <Link
                    className="underline"
                    href={`${base(workspace)}/projects/${project.id}/connectors`}
                >
                    {t('connectors.title')}
                </Link>
                <h1 className="flex items-center gap-3 text-2xl font-semibold">
                    <ProviderMark provider={provider} />
                    {t('connectors.calendar_name')}
                </h1>
                <p>
                    {t('connectors.commercial')} ·{' '}
                    {t(
                        entitled
                            ? 'connectors.entitlement_active'
                            : 'connectors.entitlement_required',
                    )}
                </p>
                <p>
                    {t(
                        writeEnabled
                            ? 'connectors.calendar_write_description'
                            : 'connectors.calendar_description',
                    )}
                </p>
                <p className="text-sm text-muted-foreground">
                    {t(
                        writeEnabled
                            ? 'connectors.calendar_write_permission'
                            : 'connectors.calendar_permission',
                    )}
                </p>
                <p className="rounded-xl border p-4">
                    {t('connectors.calendar_private_notice')}
                </p>
                <p>
                    {t('connectors.account_state')}:{' '}
                    {t(
                        `connectors.state_${canManage ? (account?.status ?? 'not_connected') : 'restricted'}`,
                    )}
                </p>
                {!canManage && <p>{t('connectors.manager_required')}</p>}
                {customerAccess &&
                    Object.keys(customerAccess.plans).length > 0 && (
                        <fieldset className="surface space-y-3 rounded-xl border p-4">
                            <legend className="font-semibold">
                                {t(
                                    'Customer availability access',
                                    'Consulta de disponibilidade para clientes',
                                )}
                            </legend>
                            <p>
                                {t(
                                    'Choose which plans can check availability in this project.',
                                    'Escolha quais planos podem consultar disponibilidade neste projeto.',
                                )}
                            </p>
                            {Object.entries(customerAccess.plans).map(
                                ([id, name]) => (
                                    <label
                                        key={id}
                                        className="flex items-center gap-2"
                                    >
                                        <input
                                            type="checkbox"
                                            checked={customerPlans.includes(id)}
                                            onChange={(event) => {
                                                setCustomerPlans(
                                                    event.target.checked
                                                        ? [...customerPlans, id]
                                                        : customerPlans.filter(
                                                              (plan) =>
                                                                  plan !== id,
                                                          ),
                                                );
                                            }}
                                        />
                                        {name}
                                    </label>
                                ),
                            )}
                            <Button
                                type="button"
                                disabled={savingAccess}
                                onClick={() => void saveCustomerAccess()}
                            >
                                {t('Save access', 'Salvar acesso')}
                            </Button>
                            <p role="status">{accessMessage}</p>
                        </fieldset>
                    )}
                {canManage && !configured && <p>{t('connectors.setup')}</p>}
                {error === 'password' && <CalendarPasswordConfirmation />}
                {error && error !== 'password' && (
                    <p role="alert">{t(`connectors.${error}`)}</p>
                )}
                {notice && <p role="status">{notice}</p>}
                {canManage && (
                    <div className="flex flex-wrap gap-3">
                        <Button
                            disabled={busy || !entitled || !configured}
                            onClick={() => void connect()}
                        >
                            {t(
                                account
                                    ? 'connectors.reconnect'
                                    : 'connectors.connect',
                            )}
                        </Button>
                        {scheduling && (
                            <Button asChild variant="outline">
                                <a href={scheduling.href}>{scheduling.label}</a>
                            </Button>
                        )}
                        {writeEnabled && (
                            <Button
                                variant="outline"
                                disabled={busy || !configured}
                                onClick={() => void connect('write')}
                            >
                                {t('connectors.calendar_write_consent')}
                            </Button>
                        )}
                        {account && account.status !== 'disconnected' && (
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => void act('disconnect')}
                            >
                                {t('connectors.disconnect_account')}
                            </Button>
                        )}
                    </div>
                )}
                {canManage && entitled && calendarConnected && (
                    <>
                        <section className="space-y-3 rounded-xl border p-4">
                            <h2 className="text-lg font-semibold">
                                {t('connectors.calendar_selection')}
                            </h2>
                            <Button
                                variant="outline"
                                disabled={busy}
                                onClick={() => void act('calendars')}
                            >
                                {t('connectors.calendar_list')}
                            </Button>
                            <p className="text-sm">
                                {t('connectors.calendar_limit')}
                            </p>
                            {choices.map((c) => (
                                <label
                                    key={c.id}
                                    className="flex items-start gap-3"
                                >
                                    <input
                                        type="checkbox"
                                        disabled={
                                            busy ||
                                            (!selected.includes(c.id) &&
                                                selected.length >= 10)
                                        }
                                        checked={selected.includes(c.id)}
                                        onChange={(e) =>
                                            setSelected(
                                                e.target.checked
                                                    ? [...selected, c.id]
                                                    : selected.filter(
                                                          (v) => v !== c.id,
                                                      ),
                                            )
                                        }
                                    />
                                    <span dir="auto">
                                        {c.name} · <bdi>{c.timeZone}</bdi>
                                    </span>
                                </label>
                            ))}
                            {choiceNext && (
                                <Button
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() =>
                                        void act('calendars', choiceNext)
                                    }
                                >
                                    {t('connectors.next_page')}
                                </Button>
                            )}
                            {choices.length > 0 && (
                                <Button
                                    disabled={busy}
                                    onClick={() => void act('select')}
                                >
                                    {t('connectors.calendar_save_selection')}
                                </Button>
                            )}
                            <ul>
                                {account.selection.map((c) => (
                                    <li key={c.id} dir="auto">
                                        {c.name} · <bdi>{c.timeZone}</bdi>
                                    </li>
                                ))}
                            </ul>
                        </section>
                        {account.selection.length > 0 && (
                            <section className="space-y-4 rounded-xl border p-4">
                                <h2 className="text-lg font-semibold">
                                    {t('connectors.calendar_query')}
                                </h2>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <label>
                                        {t('connectors.calendar_name')}
                                        <select
                                            className="mt-1 w-full rounded-md border bg-background p-2"
                                            value={calendar}
                                            disabled={busy}
                                            onChange={(e) => {
                                                setCalendar(e.target.value);
                                                setEditing(null);
                                                setResult(null);
                                            }}
                                        >
                                            {account.selection.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {c.name}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    <label>
                                        {t('connectors.calendar_timezone')}
                                        <Input
                                            value={zone}
                                            disabled={busy}
                                            onChange={(e) => {
                                                setZone(e.target.value);
                                                setResult(null);
                                            }}
                                            dir="ltr"
                                        />
                                    </label>
                                    <label>
                                        {t('connectors.calendar_from')}
                                        <Input
                                            value={from}
                                            disabled={busy}
                                            onChange={(e) => {
                                                setFrom(e.target.value);
                                                setResult(null);
                                            }}
                                            dir="ltr"
                                        />
                                    </label>
                                    <label>
                                        {t('connectors.calendar_to')}
                                        <Input
                                            value={to}
                                            disabled={busy}
                                            onChange={(e) => {
                                                setTo(e.target.value);
                                                setResult(null);
                                            }}
                                            dir="ltr"
                                        />
                                    </label>
                                </div>
                                <p className="text-sm">
                                    {t('connectors.calendar_window_help')}
                                </p>
                                <div className="flex flex-wrap gap-3">
                                    <Button
                                        disabled={busy || !calendar}
                                        onClick={() => void act('events')}
                                    >
                                        {t('connectors.calendar_events')}
                                    </Button>
                                    <Button
                                        variant="outline"
                                        disabled={busy || !calendar}
                                        onClick={() => void act('availability')}
                                    >
                                        {t('connectors.calendar_availability')}
                                    </Button>
                                </div>
                                {result && (
                                    <div
                                        role="region"
                                        aria-label={t(
                                            'connectors.calendar_results',
                                        )}
                                        className="space-y-3"
                                    >
                                        <p role="status">
                                            {t(
                                                result.incomplete
                                                    ? 'connectors.calendar_partial'
                                                    : 'connectors.calendar_page_complete',
                                            )}
                                        </p>
                                        {(result.items ?? []).map((e) => (
                                            <article
                                                key={e.id}
                                                className="space-y-1 rounded-lg border p-3"
                                            >
                                                <h3
                                                    className="font-medium"
                                                    dir="auto"
                                                >
                                                    {e.title}
                                                </h3>
                                                <p>
                                                    <time dateTime={e.start}>
                                                        {date(e.start, e)}
                                                    </time>{' '}
                                                    —{' '}
                                                    <time dateTime={e.end}>
                                                        {date(e.end, e)}
                                                    </time>{' '}
                                                    · <bdi>{e.timeZone}</bdi>
                                                </p>
                                                {e.allDay && (
                                                    <p>
                                                        {t(
                                                            'connectors.calendar_all_day',
                                                        )}
                                                    </p>
                                                )}
                                                {e.recurringEventId && (
                                                    <p>
                                                        {t(
                                                            'connectors.calendar_recurring',
                                                        )}
                                                    </p>
                                                )}
                                                {writeEnabled &&
                                                    writeCalendar &&
                                                    !e.recurringEventId &&
                                                    e.etag && (
                                                        <Button
                                                            variant="outline"
                                                            onClick={() => {
                                                                if (e.etag)
                                                                    setEditing({
                                                                        ...e,
                                                                        etag: e.etag,
                                                                    });
                                                            }}
                                                        >
                                                            {t(
                                                                'connectors.calendar_write_edit',
                                                            )}
                                                        </Button>
                                                    )}
                                                <p className="text-xs break-all">
                                                    <bdi>{e.id}</bdi>
                                                </p>
                                            </article>
                                        ))}
                                        {(result.busy ?? []).map((b, i) => (
                                            <p key={i}>
                                                <time dateTime={b.start}>
                                                    {b.start}
                                                </time>{' '}
                                                —{' '}
                                                <time dateTime={b.end}>
                                                    {b.end}
                                                </time>
                                            </p>
                                        ))}
                                        {!result.items?.length &&
                                            !result.busy?.length && (
                                                <p>
                                                    {t(
                                                        'connectors.calendar_empty',
                                                    )}
                                                </p>
                                            )}
                                        {result.next && (
                                            <Button
                                                disabled={busy}
                                                variant="outline"
                                                onClick={() =>
                                                    void act(kind, result.next)
                                                }
                                            >
                                                {t('connectors.next_page')}
                                            </Button>
                                        )}
                                    </div>
                                )}
                            </section>
                        )}
                    </>
                )}
                {canManage && callback && (
                    <details>
                        <summary>{t('connectors.operator_setup')}</summary>
                        <p className="break-all" dir="ltr">
                            {callback}
                        </p>
                    </details>
                )}
                {!writeEnabled && (
                    <p className="text-sm text-muted-foreground">
                        {t('connectors.calendar_writes_unavailable')}
                    </p>
                )}
                {writeEnabled && writeCalendar && (
                    <div className="space-y-3">
                        {editing && (
                            <Button
                                variant="outline"
                                onClick={() => setEditing(null)}
                            >
                                {t('connectors.calendar_write_create')}
                            </Button>
                        )}
                        <CalendarWrite
                            key={writeCalendar.id + (editing?.etag ?? '')}
                            path={path}
                            calendar={writeCalendar.id}
                            timeZone={writeCalendar.timeZone}
                            editable={editing}
                            guestEffects={guestEffectsEnabled}
                        />
                    </div>
                )}
            </div>
        </PlatformLayout>
    );
}
