<?php

namespace App\Platform\Installation;

use App\Platform\Identity\ManagementEvents;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/** Local ownership proof and fail-closed installation journal. No credentials in the journal. */
final class InstallerState
{
    private string $directory;

    private bool $locked = false;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? config('installer.path');
    }

    /** Trusted bootstrap only; caller must first establish that the installation is genuinely new. */
    public function prepare(string $applicationKey): string
    {
        if ($applicationKey === '' || is_link($this->directory)) {
            throw new RuntimeException('installer_bootstrap_refused');
        }
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true)) {
            throw new RuntimeException('installer_storage_unavailable');
        }
        chmod($this->directory, 0700);
        $lock = fopen($this->directory.'/bootstrap.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('installer_storage_unavailable');
        }
        chmod($this->directory.'/bootstrap.lock', 0600);
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('installer_busy');
        }
        try {
            $path = $this->directory.'/ownership.key';
            if (is_file($this->directory.'/sealed') || is_link($path)) {
                throw new RuntimeException('installer_bootstrap_refused');
            }
            if (is_file($this->directory.'/state.json')) {
                $state = json_decode((string) file_get_contents($this->directory.'/state.json'), true, 8, JSON_THROW_ON_ERROR);
                $proofHash = is_file($path) ? hash_file('sha256', $path) : false;
                if (($state['stage'] ?? null) !== 'prepared' || ! hash_equals($state['key_sha256'] ?? '', hash('sha256', $applicationKey)) || $proofHash === false || ! hash_equals($state['proof_sha256'] ?? '', $proofHash)) {
                    throw new RuntimeException('installer_bootstrap_refused');
                }

                return $path;
            }
            foreach (scandir($this->directory) ?: [] as $item) {
                if (! in_array($item, ['.', '..', 'bootstrap.lock', 'ownership.key'], true) && ! preg_match('/\Astate\.[a-f0-9]{16}\.tmp\z/', $item)) {
                    throw new RuntimeException('installer_bootstrap_refused');
                }
            }
            if (is_file($path)) {
                // An interrupted empty-schema bootstrap reuses its original private proof.
                $proof = (string) file_get_contents($path);
                if (! preg_match('/\A[a-f0-9]{64}\z/', $proof)) {
                    throw new RuntimeException('installer_bootstrap_refused');
                }
            } else {
                $proof = bin2hex(random_bytes(32));
                $stream = fopen($path, 'x');
                if ($stream === false) {
                    throw new RuntimeException('installer_storage_unavailable');
                }
                chmod($path, 0600);
                try {
                    if (fwrite($stream, $proof) !== strlen($proof) || ! fflush($stream) || ! fsync($stream)) {
                        throw new RuntimeException('installer_storage_unavailable');
                    }
                } finally {
                    fclose($stream);
                }
            }
            $this->write(['id' => (string) Str::uuid(), 'stage' => 'prepared', 'proof_sha256' => hash('sha256', $proof), 'key_sha256' => hash('sha256', $applicationKey)]);

            return $path; // Operator reads privately; never print the proof or put it in a URL.
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @phpstan-impure */
    public function available(): bool
    {
        $path = $this->directory.'/state.json';
        if (! is_file($path) || is_file($this->directory.'/sealed') || filesize($path) > 4096) {
            return false;
        }
        try {
            $state = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);

            return is_array($state) && in_array($state['stage'] ?? null, ['prepared', 'migrating', 'migrated', 'initializing'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    public function requiresRuntimeHandoff(): bool
    {
        return is_file($this->directory.'/sealed') && (string) config('database.connections.migrator.password') !== '';
    }

    /** Every mutation is serialized and proves ownership again. */
    public function owned(string $proof, string $applicationKey, Closure $action): mixed
    {
        if (! $this->available() || strlen($proof) !== 64 || $this->locked) {
            throw new RuntimeException('installer_unavailable');
        }
        $lock = fopen($this->directory.'/lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('installer_storage_unavailable');
        }
        chmod($this->directory.'/lock', 0600);
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            throw new RuntimeException('installer_busy');
        }
        try {
            if (! $this->available()) {
                throw new RuntimeException('installer_unavailable');
            }
            $state = json_decode((string) file_get_contents($this->directory.'/state.json'), true, 8, JSON_THROW_ON_ERROR);
            if (! is_array($state) || ! is_string($state['proof_sha256'] ?? null) || ! is_string($state['key_sha256'] ?? null) || ! is_string($state['id'] ?? null) || ! hash_equals($state['proof_sha256'], hash('sha256', $proof)) || ! hash_equals($state['key_sha256'], hash('sha256', $applicationKey))) {
                throw new RuntimeException('installer_ownership_required');
            }
            $this->locked = true;

            return $action($state, $this);
        } finally {
            $this->locked = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Only stage identifiers; never passwords, email settings, tokens or submitted form data.
     * @param array<string,string> $state
     * @return array<string,string> */
    public function checkpoint(array $state, string $stage): array
    {
        if (! $this->locked || ! in_array($stage, ['prepared', 'migrating', 'migrated', 'initializing', 'completed'], true)) {
            throw new RuntimeException('installer_transition_refused');
        }
        $next = array_intersect_key($state, array_flip(['id', 'proof_sha256', 'key_sha256']));
        $next['stage'] = $stage;
        $this->write($next);

        return $next;
    }

    /** @param array<string,string> $state */
    public function seal(array $state): void
    {
        if (! $this->locked) {
            throw new RuntimeException('installer_transition_refused');
        }
        // Durable independent seal comes first: a later journal write failure cannot reopen setup.
        $seal = fopen($this->directory.'/sealed', 'x');
        if ($seal === false) {
            throw new RuntimeException('installer_seal_failed');
        }
        chmod($this->directory.'/sealed', 0600);
        try {
            if (fwrite($seal, $state['id']) !== strlen($state['id']) || ! fflush($seal) || ! fsync($seal)) {
                throw new RuntimeException('installer_seal_failed');
            }
        } finally {
            fclose($seal);
        }
        $this->checkpoint($state, 'completed');
    }

    /** Called only while the one-time ownership lock is held.
     * @param array<string,mixed> $values */
    public function configure(array $values): void
    {
        if (! $this->locked || array_diff(array_keys($values), InstallerConfiguration::KEYS) !== []) {
            throw new RuntimeException('installer_transition_refused');
        }
        $path = $this->directory.'/configuration.'.bin2hex(random_bytes(8)).'.tmp';
        $payload = Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR));
        $stream = fopen($path, 'x');
        if ($stream === false) {
            throw new RuntimeException('installer_storage_unavailable');
        }
        chmod($path, 0600);
        try {
            if (fwrite($stream, $payload) !== strlen($payload) || ! fflush($stream) || ! fsync($stream)) {
                throw new RuntimeException('installer_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
        if (! rename($path, $this->directory.'/configuration.encrypted')) {
            throw new RuntimeException('installer_storage_unavailable');
        }
    }

    /** Trusted local recovery of SMTP only; never reopens setup or changes APP_KEY/roles.
     * @param array<string,mixed> $values */
    public function configureMailFromConsole(array $values): void
    {
        if (! app()->runningInConsole() || ! is_file($this->directory.'/sealed') || array_filter(array_keys($values), fn ($key) => ! str_starts_with($key, 'mail.')) !== []) {
            throw new RuntimeException('installer_mail_recovery_refused');
        }
        $lock = fopen($this->directory.'/lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('installer_busy');
        }
        try {
            $state = json_decode((string) file_get_contents($this->directory.'/state.json'), true, 8, JSON_THROW_ON_ERROR);
            if (($state['stage'] ?? null) !== 'completed' || ! hash_equals($state['key_sha256'] ?? '', hash('sha256', config('app.key'))) || file_get_contents($this->directory.'/sealed') !== ($state['id'] ?? null) || ! DB::table('installation_initializations')->where('id', $state['id'])->exists()) {
                throw new RuntimeException('installer_mail_recovery_refused');
            }
            $current = json_decode(Crypt::decryptString((string) file_get_contents($this->directory.'/configuration.encrypted')), true, 8, JSON_THROW_ON_ERROR);
            $this->locked = true;
            $this->configure(array_replace($current, $values));
            ManagementEvents::record('installation.mail_configured', null, ['source' => 'local_console']);
        } finally {
            $this->locked = false;
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string,string> $state */
    private function write(array $state): void
    {
        $temporary = $this->directory.'/state.'.bin2hex(random_bytes(8)).'.tmp';
        $stream = fopen($temporary, 'x');
        if ($stream === false) {
            throw new RuntimeException('installer_storage_unavailable');
        }
        chmod($temporary, 0600);
        try {
            $json = json_encode($state, JSON_THROW_ON_ERROR);
            if (fwrite($stream, $json) !== strlen($json) || ! fflush($stream) || ! fsync($stream)) {
                throw new RuntimeException('installer_storage_unavailable');
            }
        } finally {
            fclose($stream);
        }
        if (! rename($temporary, $this->directory.'/state.json')) {
            throw new RuntimeException('installer_storage_unavailable');
        }
    }
}
