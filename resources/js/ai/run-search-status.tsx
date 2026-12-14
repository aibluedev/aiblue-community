import { useT } from '@/platform/i18n';
import type { ChatSnapshot } from './types';

export default function RunSearchStatus({
    id,
    snapshot,
}: {
    id: string;
    snapshot: ChatSnapshot;
    pt: boolean;
}) {
    const translateUi = useT();
    const run = snapshot.runs.find((r) => r.id === id);
    if (!run?.native_search_requested) return null;
    const activity =
        snapshot.activity?.filter(
            (a) => a.run_id === id && a.tool === 'web_search',
        ) ?? [];
    const performed = activity.some((a) =>
        ['completed', 'performed'].includes(a.status),
    );
    const failed = activity.some((a) => a.status === 'failed');
    const units = snapshot.searchUsage?.filter((u) => u.run_id === id) ?? [];
    const known =
        units.length > 0 &&
        units.every((u) => typeof u.web_search_calls === 'number');
    const count = known
        ? units.reduce((n, u) => n + (u.web_search_calls ?? 0), 0)
        : null;
    return (
        <p className="mt-3 text-xs text-muted-foreground" role="status">
            {translateUi('Web search: ', 'Pesquisa web: ')}
            {failed
                ? translateUi('failure reported', 'falha informada')
                : performed
                  ? translateUi('performed', 'realizada')
                  : activity.length
                    ? translateUi('activity started', 'atividade iniciada')
                    : translateUi(
                          'requested; no execution reported',
                          'solicitada; nenhuma execução informada',
                      )}
            {' · '}
            {translateUi('Reported calls: ', 'Chamadas informadas: ')}
            {count ?? translateUi('unavailable', 'não disponíveis')}
        </p>
    );
}
