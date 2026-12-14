<?php

namespace App\Platform\Updates;

use JsonException;
use UnexpectedValueException;

final class HostUpdates
{
    /** @return array{status: array<string, mixed>|null, issue: string|null} */
    public function inspect(int $actor): array
    {
        $result = $this->exchange('status', $actor);

        if (($result['status']['accepted'] ?? null) === false) {
            return ['status' => null, 'issue' => 'permission'];
        }
        if ($result['status'] !== null && (! is_string($result['status']['installed'] ?? null)
            || preg_match('/\A[0-9a-f]{40}\z/', $result['status']['installed']) !== 1
            || ! in_array($result['status']['edition'] ?? null, ['community', 'full'], true)
            || ($result['status']['platform'] ?? null) !== 'linux/amd64')) {
            return ['status' => null, 'issue' => 'protocol'];
        }

        if ($result['status'] !== null) {
            $result['status'] = array_intersect_key($result['status'], array_flip(['installed', 'edition', 'platform', 'candidate', 'blocker', 'job', 'checking', 'backup', 'recovery', 'independent']));
        }
        if ($result['status'] !== null && isset($result['status']['recovery'])) {
            try {
                $result['status']['recovery'] = $this->publicRecovery($result['status']['recovery']);
            } catch (UnexpectedValueException) {
                return ['status' => null, 'issue' => 'protocol'];
            }
        }

        if ($result['status'] !== null && array_key_exists('independent', $result['status'])) {
            try {
                $result['status']['independent'] = UpdateCenterState::fromHost($result['status']['independent']);
            } catch (UnexpectedValueException) {
                return ['status' => null, 'issue' => 'protocol'];
            }
        }

        return $result;
    }

    /**
     * Recovery metadata is presentation only; it cannot grant or dispatch host authority.
     *
     * @return array<string, mixed>
     */
    private function publicRecovery(mixed $record): array
    {
        if (! is_array($record)) {
            throw new UnexpectedValueException('update_recovery_protocol');
        }
        foreach (['release' => 64, 'operation' => 32, 'plan' => 64] as $key => $length) {
            if (! is_string($record[$key] ?? null) || ! preg_match('/\A[0-9a-f]{'.$length.'}\z/', $record[$key])) {
                throw new UnexpectedValueException('update_recovery_protocol');
            }
        }
        $state = $record['state'] ?? null;
        $execution = $record['execution'] ?? null;
        $idle = in_array($state, ['available', 'authorized'], true);
        if (! in_array($state, ['available', 'authorized', 'recovering', 'recovered', 'reconciliation_required'], true)
            || ! in_array($execution, ['not_started', 'quiesce', 'restore', 'recovery_health', 'verify_recovery', 'reopen_recovery', 'finished', 'post_release_data_epoch'], true)
            || ($idle && $execution !== 'not_started') || (! $idle && $execution === 'not_started')
            || ($execution === 'post_release_data_epoch' && $state !== 'reconciliation_required')
            || ! array_key_exists('expires_at', $record)
            || ($record['expires_at'] !== null && (! is_int($record['expires_at']) || $record['expires_at'] < 1))
            || ($state === 'authorized' && $record['expires_at'] === null)) {
            throw new UnexpectedValueException('update_recovery_protocol');
        }
        $public = array_intersect_key($record, array_flip(['release', 'operation', 'plan', 'state', 'expires_at', 'execution']));
        if (array_key_exists('failure_code', $record)) {
            if (! in_array($record['failure_code'], [null, 'recovery_verification_failed'], true)) {
                throw new UnexpectedValueException('update_recovery_protocol');
            }
            $public['failure_code'] = $record['failure_code'];
        }
        if (array_key_exists('maintenance', $record)) {
            if (! in_array($record['maintenance'], ['maintenance', 'unverified'], true)) {
                throw new UnexpectedValueException('update_recovery_protocol');
            }
            $public['maintenance'] = $record['maintenance'];
        }

        return $public;
    }

    /** @return array<string, mixed>|null */
    public function request(string $action, int $actor, ?string $release = null): ?array
    {
        return $this->exchange($action, $actor, $release)['status'];
    }

    /** @return array<string, mixed>|null */
    public function requestRecovery(int $actor, string $release, string $operation): ?array
    {
        return $this->exchange('request-recovery', $actor, $release, $operation)['status'];
    }

    /**
     * Read-only planning; the host binds selection to its own measured observation.
     *
     * @param  list<string>  $selection
     * @return array<string, mixed>|null
     */
    public function preview(int $actor, string $observation, array $selection): ?array
    {
        return $this->exchange('preview-update', $actor, binding: [
            'observation_sha256' => $observation, 'selection' => $selection,
        ])['status'];
    }

    /**
     * Freeze the reviewed plan only; this is never an Apply or entitlement action.
     *
     * @return array<string, mixed>|null
     */
    public function freeze(int $actor, string $preview): ?array
    {
        return $this->exchange('freeze-preview', $actor, binding: ['preview_sha256' => $preview])['status'];
    }

    /** @return array<string, mixed>|null */
    public function applyPreview(int $actor, string $preview): ?array
    {
        return $this->exchange('apply-preview', $actor, binding: ['preview_sha256' => $preview])['status'];
    }

    /**
     * @param  array<string, mixed>  $binding
     * @return array{status: array<string, mixed>|null, issue: string|null}
     */
    private function exchange(string $action, int $actor, ?string $release = null, ?string $operation = null, array $binding = []): array
    {
        $socket = config('platform_updates.socket');
        $keyPath = config('platform_updates.key_file');
        if (! is_string($socket) || ! str_starts_with($socket, '/') || str_contains($socket, "\0") ||
            ! is_string($keyPath) || ! str_starts_with($keyPath, '/') || str_contains($keyPath, "\0")) {
            return ['status' => null, 'issue' => 'not_configured'];
        }
        if (is_file($keyPath) && ! is_readable($keyPath)) {
            return ['status' => null, 'issue' => 'permission'];
        }
        $key = is_file($keyPath) ? trim((string) @file_get_contents($keyPath)) : '';
        if (! preg_match('/\A[0-9a-f]{64}\z/', $key)) {
            return ['status' => null, 'issue' => 'bridge_key'];
        }

        $connection = @stream_socket_client('unix://'.$socket, $error, $message, 2);
        if (! $connection) {
            return ['status' => null, 'issue' => $error === 13 ? 'permission' : 'unavailable'];
        }

        try {
            stream_set_timeout($connection, 3);
            $request = [
                'action' => $action,
                'actor' => $actor,
                'release' => $release,
                'time' => time(),
                'nonce' => bin2hex(random_bytes(16)),
            ];
            if ($action === 'request-recovery') {
                $request['operation'] = $operation;
            }
            if ($action === 'preview-update') {
                $request['observation_sha256'] = $binding['observation_sha256'];
                $request['selection'] = $binding['selection'];
            } elseif (in_array($action, ['freeze-preview', 'apply-preview'], true)) {
                $request['preview_sha256'] = $binding['preview_sha256'];
            }
            $body = json_encode($request, JSON_THROW_ON_ERROR);
            if (strlen($body) + 66 > 4096) {
                return ['status' => null, 'issue' => 'protocol'];
            }
            $frame = hash_hmac('sha256', $body, $key).' '.$body."\n";
            if (@fwrite($connection, $frame) !== strlen($frame)) {
                return ['status' => null, 'issue' => 'unavailable'];
            }
            $response = @fgets($connection, 262145);
            if ($response === false || strlen($response) > 262144 || ! str_ends_with($response, "\n")) {
                return ['status' => null, 'issue' => 'unavailable'];
            }
            $data = json_decode($response, true, 24, JSON_THROW_ON_ERROR);

            return is_array($data)
                ? ['status' => $data, 'issue' => null]
                : ['status' => null, 'issue' => 'protocol'];
        } catch (JsonException) {
            return ['status' => null, 'issue' => 'protocol'];
        } finally {
            fclose($connection);
        }
    }
}
