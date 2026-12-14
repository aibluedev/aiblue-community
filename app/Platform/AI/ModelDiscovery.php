<?php

namespace App\Platform\AI;

/** Discovery metadata is advisory; configured credentials and live reservations remain authoritative. */
final class ModelDiscovery
{
    /**
     * Preserve the last successful observation without treating stale data as provider availability.
     * A successful empty catalog is authoritative and must not revive withdrawn models.
     *
     * @param  array<array-key, mixed>  $configured
     * @param  list<string>  $ids
     * @param  array<string, array<string, mixed>>  $limits
     * @param  list<array<string, mixed>>  $suggested
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public static function reconcile(string $provider, array $configured, bool $spending, array $ids, array $limits, array $suggested, bool $completed, array $previous, string $at): array
    {
        $ids = array_slice($ids, 0, 1000);
        $limits = array_intersect_key($limits, array_flip($ids));
        $snapshot = $completed ? ['at' => $at, 'available_models' => $ids, 'suggested_models' => $suggested, 'model_limits' => $limits]
            : ($previous['last_successful'] ?? null);
        // Older credential records predate the retained snapshot. Only successful observations qualify.
        if (! $completed && $snapshot === null && in_array($previous['diagnostic']['category'] ?? null, ['discovery', 'configuration'], true)) {
            $snapshot = ['at' => $previous['at'], 'available_models' => $previous['available_models'] ?? [], 'suggested_models' => $previous['suggested_models'] ?? [], 'model_limits' => $previous['model_limits'] ?? []];
        }
        $knownIds = $snapshot['available_models'] ?? [];
        $configuredIds = array_column($configured, 'id');
        $allIds = array_values(array_unique([...$knownIds, ...$configuredIds]));
        sort($allIds);
        $approvals = $previous['approvals'] ?? [];
        $entries = array_map(function ($id) use ($provider, $configuredIds, $knownIds, $completed, $spending, $approvals) {
            $approved = in_array($id, $configuredIds, true);
            $available = $completed && in_array($id, $knownIds, true);

            return ['provider' => $provider, 'id' => $id,
                'state' => ! $available ? 'unavailable' : ($approved ? ($spending ? 'approved' : 'disabled') : (isset($approvals[$id]) ? 'disabled' : 'pending_review')),
                'operator_configured' => $approved, 'available' => $available,
                'last_known_available' => in_array($id, $knownIds, true),
                ...(isset($approvals[$id]) ? ['approval_revision' => $approvals[$id]['revision']] : [])];
        }, $allIds);

        return ['available_models' => $completed ? $ids : [], 'suggested_models' => $completed ? $suggested : [],
            'model_limits' => $snapshot['model_limits'] ?? [], 'last_successful' => $snapshot,
            ...($approvals ? ['approvals' => $approvals] : []),
            ...(isset($previous['sync']) ? ['sync' => $previous['sync']] : []),
            'registry' => ['status' => $completed ? 'current' : ($snapshot === null ? 'unavailable' : 'stale'),
                'observed_at' => $snapshot['at'] ?? null, 'models' => $entries]];
    }
}
