<?php

namespace App\Platform\Connectors;

use App\Platform\AI\SourceCapacity;

/** Provider-specific, bounded reads. Returned content is untrusted data, never executable. */
final class Providers
{
    public function __construct(private Transport $http) {}

    public const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive.file';

    public function configured(string $provider): bool
    {
        return in_array($provider, ['google_drive', 'github'], true)
            && filled(config('connectors.'.$provider.'.client_id'))
            && filled(config('connectors.'.$provider.'.client_secret'))
            && ($provider !== 'github' || preg_match('/\A[a-z0-9-]+\z/', (string) config('connectors.github.app_slug')) === 1);
    }

    public function authorization(string $provider, string $callback, string $state, string $verifier): string
    {
        abort_unless($this->configured($provider), 422, 'connector_setup_required');
        $query = ['client_id' => config('connectors.'.$provider.'.client_id'), 'redirect_uri' => $callback, 'state' => $state, 'response_type' => 'code', 'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
        if ($provider === 'google_drive') {
            // Official hosted Picker: no access token is ever sent to our browser UI.
            $query += ['scope' => self::DRIVE_SCOPE, 'access_type' => 'online', 'include_granted_scopes' => 'false', 'prompt' => 'consent', 'trigger_onepick' => 'true', 'allow_multiple' => 'true', 'mimetypes' => implode(',', ['text/plain', 'text/markdown', 'application/vnd.google-apps.document', ...array_keys(ContentPolicy::DRIVE_DOCUMENTS)])];
        }

        return ($provider === 'google_drive' ? 'https://accounts.google.com/o/oauth2/v2/auth' : 'https://github.com/login/oauth/authorize').'?'.http_build_query($query);
    }

    /** No refresh-token retention: expiry requires explicit reauthorization.
     * @return array{access_token:string,expires_at:int} */
    public function exchange(string $provider, string $callback, string $code, string $verifier): array
    {
        abort_unless($this->configured($provider), 422, 'connector_setup_required');
        $data = ['client_id' => config('connectors.'.$provider.'.client_id'), 'client_secret' => config('connectors.'.$provider.'.client_secret'), 'code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => $callback, 'grant_type' => 'authorization_code'];
        $result = $this->http->json($provider === 'github' ? 'github_token' : 'google_token', $provider === 'github' ? '/login/oauth/access_token' : '/token', data: $data, post: true);
        $token = $result['access_token'] ?? null;
        if (! is_string($token) || strlen($token) < 10 || strlen($token) > 2048 || isset($result['error']) || ($provider === 'github' && ! str_starts_with($token, 'ghu_')) || ($provider === 'google_drive' && ($result['scope'] ?? '') !== self::DRIVE_SCOPE)) {
            throw new ConnectorFailure('connector_authorization_required');
        }

        return ['access_token' => $token, 'expires_at' => time() + min($provider === 'google_drive' ? 3600 : 28800, max(1, (int) ($result['expires_in'] ?? 3600)))];
    }

    /** @return array<string,mixed> */
    public function driveMeta(string $token, string $id): array
    {
        if (! preg_match('/\A[a-zA-Z0-9_-]{5,200}\z/', $id)) {
            throw new ConnectorFailure('connector_selection_invalid');
        }
        $m = $this->http->json('google_drive', '/files/'.$id, $token, ['fields' => 'id,name,mimeType,size,modifiedTime,version,sha256Checksum,trashed,capabilities(canDownload)', 'supportsAllDrives' => 'true']);
        if (($m['id'] ?? null) !== $id || ($m['trashed'] ?? true) || ($m['capabilities']['canDownload'] ?? false) !== true) {
            throw new ConnectorFailure('connector_authorization_required');
        }
        $mime = $m['mimeType'] ?? '';
        $extension = is_string($mime) ? (ContentPolicy::DRIVE_DOCUMENTS[$mime] ?? null) : null;
        if ($extension !== null) {
            $size = filter_var($m['size'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $version = $m['version'] ?? null;
            if ($size === false || (! is_int($version) && ! is_string($version)) || ! preg_match('/\A[0-9]{1,20}\z/', (string) $version)) {
                throw new ConnectorFailure('connector_content_unsupported');
            }
            if ($size > min(52428800, SourceCapacity::fileBytes($extension))) {
                throw new ConnectorFailure('connector_content_limit');
            }
            $m['size'] = $size;
        } elseif (! in_array($mime, ['text/plain', 'text/markdown', 'application/vnd.google-apps.document'], true) || (int) ($m['size'] ?? 0) > 1048576) {
            throw new ConnectorFailure('connector_content_unsupported');
        }
        if (! is_string($m['name'] ?? null)) {
            throw new ConnectorFailure('connector_content_unsupported');
        }
        ContentPolicy::name($m['name']);

        return $m;
    }

    /** @return array<string,mixed> */
    public function driveFile(string $token, string $id): array
    {
        $m = $this->driveMeta($token, $id);
        $googleDoc = $m['mimeType'] === 'application/vnd.google-apps.document';
        $extension = ContentPolicy::DRIVE_DOCUMENTS[$m['mimeType']] ?? null;
        $bytes = $extension !== null
            ? $this->http->driveDocument($id, $token, $m['mimeType'], $m['size'])
            : $this->http->bytes('google_drive', '/files/'.$id.($googleDoc ? '/export' : ''), $token, $googleDoc ? ['mimeType' => 'text/plain'] : ['alt' => 'media']);
        // An edit during download must not be attributed to the earlier revision.
        $after = $this->driveMeta($token, $id);
        if (($after['version'] ?? null) !== ($m['version'] ?? null) || ! isset($m['version'])) {
            throw new ConnectorFailure('connector_source_changed');
        }
        if ($extension !== null) {
            if (strlen($bytes) !== $m['size'] || ($after['size'] ?? null) !== $m['size'] || $after['mimeType'] !== $m['mimeType']
                || ($after['sha256Checksum'] ?? null) !== ($m['sha256Checksum'] ?? null)
                || (isset($m['sha256Checksum']) && (! is_string($m['sha256Checksum']) || ! hash_equals($m['sha256Checksum'], hash('sha256', $bytes))))) {
                throw new ConnectorFailure('connector_source_changed');
            }
            $magic = match ($extension) {
                'pdf' => '%PDF-',
                'docx' => "PK\x03\x04",
                'doc' => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1",
            };
            if (! str_starts_with($bytes, $magic)) {
                throw new ConnectorFailure('connector_content_unsupported');
            }
        }

        return ['name' => $m['name'].($googleDoc ? '.txt' : ''), 'bytes' => $bytes, 'extension' => $extension ?? (str_ends_with(strtolower($m['name']), '.md') ? 'md' : 'txt'), 'revision' => (string) $m['version'], 'url' => 'https://drive.google.com/file/d/'.$id.'/view'];
    }

    /** @return array{items:list<array<string,mixed>>,next_page:?int} */
    public function installations(string $token, int $page): array
    {
        $this->page($page);
        $r = $this->http->json('github', '/user/installations', $token, ['per_page' => 20, 'page' => $page]);
        $items = array_values(array_filter($r['installations'] ?? [], fn ($i) => $this->installationAllowed($i)));

        return ['items' => array_map(fn ($i) => ['id' => (string) $i['id'], 'name' => $i['account']['login']], $items), 'next_page' => $page * 20 < (int) ($r['total_count'] ?? 0) && $page < 10 ? $page + 1 : null];
    }

    /** @param array<string,mixed> $i */
    private function installationAllowed(array $i): bool
    {
        $permissions = $i['permissions'] ?? [];

        return ($i['app_slug'] ?? null) === config('connectors.github.app_slug') && ($i['repository_selection'] ?? '') === 'selected'
            && ($i['suspended_at'] ?? null) === null && ($permissions['contents'] ?? '') === 'read'
            && array_diff(array_keys($permissions), ['contents', 'metadata']) === []
            && count(array_filter($permissions, fn ($v) => $v !== 'read')) === 0;
    }

    public function installation(string $token, string $id): void
    {
        $this->numeric($id);
        for ($page = 1; $page <= 10; $page++) {
            $r = $this->installations($token, $page);
            foreach ($r['items'] as $i) {
                if ($i['id'] === $id) {
                    return;
                }
            }
            if ($r['next_page'] === null) {
                break;
            }
        }
        throw new ConnectorFailure('connector_authorization_required');
    }

    /** @return array{items:list<array<string,mixed>>,next_page:?int} */
    public function repositories(string $token, string $installation, int $page): array
    {
        $this->page($page);
        $this->installation($token, $installation);
        $r = $this->http->json('github', '/user/installations/'.$installation.'/repositories', $token, ['per_page' => 20, 'page' => $page]);

        return ['items' => array_values(array_map(fn ($i) => ['id' => (string) $i['id'], 'name' => $i['full_name']], $r['repositories'] ?? [])), 'next_page' => $page * 20 < (int) ($r['total_count'] ?? 0) && $page < 10 ? $page + 1 : null];
    }

    /** @return array<string,mixed> */
    public function repository(string $token, string $installation, string $repository): array
    {
        $this->numeric($repository);
        for ($page = 1; $page <= 10; $page++) {
            $r = $this->repositories($token, $installation, $page);
            foreach ($r['items'] as $repo) {
                if ($repo['id'] === $repository) {
                    if (! preg_match('~\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z~', $repo['name'])) {
                        throw new ConnectorFailure;
                    }

                    return $repo;
                }
            }
            if ($r['next_page'] === null) {
                break;
            }
        }
        throw new ConnectorFailure('connector_authorization_required');
    }

    /** Walk a selected path only, never clone or recursively crawl a repository.
     * @param array<string,mixed> $selection
     * @return array<string,mixed> */
    private function tree(string $token, array $selection, string $directory): array
    {
        $repo = $this->repository($token, $selection['installation'], $selection['repository']);
        $root = '/repos/'.$repo['name'];
        $meta = $this->http->json('github', $root, $token);
        $ref = rawurlencode($meta['default_branch'] ?? '');
        $commit = $this->http->json('github', $root.'/commits/'.$ref, $token);
        $commitSha = $commit['sha'] ?? '';
        if (! preg_match('/\A[0-9a-f]{40,64}\z/', $commitSha)) {
            throw new ConnectorFailure;
        }
        $tree = $this->http->json('github', $root.'/git/trees/'.$commitSha, $token);
        foreach ($directory === '' ? [] : explode('/', $directory) as $segment) {
            $entry = collect($this->entries($tree))->first(fn ($v) => $v['path'] === $segment && $v['type'] === 'tree');
            if (! $entry || ! preg_match('/\A[0-9a-f]{40,64}\z/', $entry['sha'])) {
                throw new ConnectorFailure('connector_selection_invalid');
            }
            $tree = $this->http->json('github', $root.'/git/trees/'.$entry['sha'], $token);
        }
        if (($tree['truncated'] ?? true) || count($tree['tree'] ?? []) > 1000) {
            throw new ConnectorFailure('connector_content_limit');
        }

        return ['root' => $root, 'repository_name' => $repo['name'], 'commit' => $commitSha, 'tree' => $tree['tree'] ?? []];
    }

    /** @param array<string,mixed> $selection
     * @return list<array<string,mixed>> */
    public function files(string $token, array $selection, string $directory): array
    {
        ContentPolicy::path($directory, true);
        $tree = $this->tree($token, $selection, $directory);
        $out = [];
        foreach ($tree['tree'] as $entry) {
            if (! in_array($entry['mode'], ['040000', '100644', '100755'], true) || ! in_array($entry['type'], ['tree', 'blob'], true)) {
                continue;
            }
            $path = ($directory === '' ? '' : $directory.'/').$entry['path'];
            try {
                ContentPolicy::path($path, $entry['type'] === 'tree');
            } catch (ConnectorFailure) {
                continue;
            }
            $out[] = ['path' => $path, 'directory' => $entry['type'] === 'tree'];
        }

        return $out;
    }

    /** @param array<string,mixed> $selection
     * @return array<string,mixed> */
    public function githubFile(string $token, array $selection, bool $read = true): array
    {
        $path = $selection['path'];
        ContentPolicy::path($path);
        $directory = dirname($path) === '.' ? '' : dirname($path);
        $tree = $this->tree($token, $selection, $directory);
        $entry = collect($this->entries($tree))->first(fn ($v) => $v['path'] === basename($path) && $v['type'] === 'blob' && in_array($v['mode'], ['100644', '100755'], true));
        if (! $entry || (int) ($entry['size'] ?? 1048577) > 1048576 || ! preg_match('/\A[0-9a-f]{40,64}\z/', $entry['sha'])) {
            throw new ConnectorFailure('connector_content_unsupported');
        }
        $bytes = '';
        if ($read) {
            $blob = $this->http->json('github', $tree['root'].'/git/blobs/'.$entry['sha'], $token);
            $bytes = ($blob['encoding'] ?? '') === 'base64' ? base64_decode(str_replace(["\n", "\r"], '', $blob['content'] ?? ''), true) : false;
            if (! is_string($bytes) || strlen($bytes) !== (int) $entry['size']) {
                throw new ConnectorFailure('connector_content_unsupported');
            }
            $digest = hash(strlen($entry['sha']) === 40 ? 'sha1' : 'sha256', 'blob '.strlen($bytes)."\0".$bytes);
            if (! hash_equals($entry['sha'], $digest)) {
                throw new ConnectorFailure('connector_source_changed');
            }
        }

        return ['name' => $path, 'extension' => str_ends_with(strtolower($path), '.md') ? 'md' : 'txt', 'bytes' => $bytes, 'revision' => $entry['sha'], 'url' => 'https://github.com/'.$tree['repository_name'].'/blob/'.$tree['commit'].'/'.implode('/', array_map('rawurlencode', explode('/', $path)))];
    }

    /** @param array<string,mixed> $tree
     * @return list<array<string,mixed>> */
    private function entries(array $tree): array
    {
        $entries = $tree['tree'] ?? null;
        if (! is_array($entries) || ! array_is_list($entries) || count($entries) > 1000) {
            throw new ConnectorFailure('connector_content_limit');
        }
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_string($entry['path'] ?? null) || ! is_string($entry['type'] ?? null) || ! is_string($entry['sha'] ?? null) || ! is_string($entry['mode'] ?? null)) {
                throw new ConnectorFailure;
            }
        }

        return $entries;
    }

    private function numeric(string $id): void
    {
        if (! preg_match('/\A[1-9][0-9]{0,19}\z/', $id)) {
            throw new ConnectorFailure('connector_selection_invalid');
        }
    }

    private function page(int $page): void
    {
        if ($page < 1 || $page > 10) {
            throw new ConnectorFailure('connector_request_limit');
        }
    }
}
