<?php

namespace App\Platform\Connectors;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;

/** Fixed HTTPS origins; no redirect following, retries, dynamic endpoints or execution. */
final class Transport
{
    private int $requests = 0;

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function json(string $provider, string $path, string $token = '', array $data = [], bool $post = false): array
    {
        $bytes = $this->request($provider, $path, $token, $data, $post, 2097152);
        try {
            $json = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new ConnectorFailure;
        }
        if (! is_array($json)) {
            throw new ConnectorFailure;
        }

        return $json;
    }

    /** @param array<string,mixed> $query */
    public function bytes(string $provider, string $path, string $token, array $query = []): string
    {
        return $this->request($provider, $path, $token, $query, false, 1048576);
    }

    public function driveDocument(string $id, #[\SensitiveParameter] string $token, string $mime, int $limit): string
    {
        if (preg_match('/\A[a-zA-Z0-9_-]{5,200}\z/', $id) !== 1 || ! isset(ContentPolicy::DRIVE_DOCUMENTS[$mime]) || $limit <= 0 || $limit > 52428800) {
            throw new ConnectorFailure('connector_content_unsupported');
        }

        return $this->request('google_drive', '/files/'.$id, $token, ['alt' => 'media', 'supportsAllDrives' => 'true'], false, $limit, $mime);
    }

    /** @param array<string,mixed> $data */
    private function request(string $provider, string $path, #[\SensitiveParameter] string $token, array $data, bool $post, int $limit, ?string $mime = null): string
    {
        if (++$this->requests > 80 || ! str_starts_with($path, '/') || str_contains($path, '?') || str_contains($path, '#')) {
            throw new ConnectorFailure('connector_request_limit');
        }
        $origin = match ($provider) {
            'google_drive' => 'https://www.googleapis.com/drive/v3',
            'google_token' => 'https://oauth2.googleapis.com',
            'github' => 'https://api.github.com',
            'github_token' => 'https://github.com',
            default => throw new ConnectorFailure,
        };
        $client = Http::connectTimeout(3)->timeout(12)->withoutRedirecting()->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'aiBlue-Community-Connectors'])
            ->withOptions(['stream' => true]);
        if ($token !== '') {
            $client = $client->withToken($token);
        }
        if ($mime !== null) {
            $client = $client->accept($mime);
        }
        $response = null;
        try {
            $response = $post ? $client->asForm()->post($origin.$path, $data) : $client->get($origin.$path, $data);
            if (! $response->successful()) {
                $status = $response->status();
                throw new ConnectorFailure(in_array($status, [400, 401, 403, 404], true) ? 'connector_authorization_required' : 'connector_unavailable');
            }
            if ($mime !== null && ! in_array(strtolower(trim(explode(';', $response->header('Content-Type'), 2)[0])), [$mime, 'application/octet-stream'], true)) {
                throw new ConnectorFailure('connector_content_unsupported');
            }
            $body = $response->toPsrResponse()->getBody();
            $bytes = '';
            while (! $body->eof() && strlen($bytes) <= $limit) {
                $chunk = $body->read(min(8192, $limit + 1 - strlen($bytes)));
                if ($chunk === '') {
                    // A read can change the stream's EOF state.
                    self::assertReadReachedEof($body);
                    break;
                }
                $bytes .= $chunk;
            }
            if (strlen($bytes) > $limit) {
                throw new ConnectorFailure('connector_content_limit');
            }

            return $bytes;
        } catch (ConnectorFailure $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ConnectorFailure;
        } finally {
            $response?->close();
        }
    }

    private static function assertReadReachedEof(StreamInterface $body): void
    {
        if (! $body->eof()) {
            throw new ConnectorFailure('connector_unavailable');
        }
    }
}
