<?php

namespace App\Platform\Modules;

use App\Platform\AI\Scope;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/** Private storage only. Callers verify/authorize rights; this action never issues them. */
final class ModuleProofFiles
{
    /** @param array<string,mixed> $audit
     * @param Closure():void $beforeActivate
     * @param (Closure(string):void)|null $beforeReplace */
    public function store(string $id, string $raw, array $audit, Closure $beforeActivate, bool $preserveExisting = false, bool $deduplicate = false, ?Closure $beforeReplace = null): void
    {
        $disk = $this->disk();
        $digest = hash('sha256', $raw);
        // Flysystem otherwise defaults writes to public, despite the permission map.
        $name = hash('sha256', $id).'.json';
        $lockPath = $disk->path($name.'.lock');
        abort_if(is_link($lockPath), 503, 'module_private_rights_storage_required');
        $lock = fopen($lockPath, 'c');
        abort_unless(is_resource($lock), 503, 'module_private_rights_storage_required');
        try {
            abort_unless(chmod($lockPath, 0600) && flock($lock, LOCK_EX), 503, 'module_private_rights_storage_required');
            abort_if(is_link($disk->path($name)), 503, 'module_private_rights_storage_required');
            if (($preserveExisting || $deduplicate || $beforeReplace !== null) && $disk->exists($name)) {
                $existing = $disk->get($name);
                abort_unless(is_string($existing), 503, 'module_license_unreadable');
                if (hash_equals($digest, hash('sha256', $existing))) {
                    return;
                }
                abort_if($preserveExisting, 409, 'module_existing_proof_requires_review');
                $beforeReplace?->__invoke($existing);
            }
            $this->write($disk, $name, $raw, $audit, $beforeActivate);
        } finally {
            fclose($lock);
        }
    }

    /** @param array<string,mixed> $audit */
    private function write(FilesystemAdapter $disk, string $name, string $raw, array $audit, Closure $beforeActivate): void
    {
        $digest = hash('sha256', $raw);
        $disk->put('history/'.$digest.'.json', $raw, 'private');
        $disk->put('history/'.$digest.'.'.bin2hex(random_bytes(12)).'.import.json', Scope::json([...$audit, 'proof_sha256' => $digest]), 'private');
        $beforeActivate();
        $temp = $name.'.'.bin2hex(random_bytes(12)).'.pending';
        $disk->put($temp, $raw, 'private');
        $disk->move($temp, $name);
    }

    public function revoke(string $grant, string $raw, Closure $beforeRecord): void
    {
        $disk = $this->disk();
        $beforeRecord();
        $path = 'revocations/'.$grant.'.json';
        $pending = $path.'.'.bin2hex(random_bytes(12)).'.pending';
        $disk->put($pending, $raw, 'private');
        $disk->move($pending, $path);
    }

    private function disk(): FilesystemAdapter
    {
        $root = config('official_modules.rights_directory');
        $real = is_string($root) ? realpath($root) : false;
        abort_unless($real && is_dir($real) && ! is_link($root) && ! str_starts_with($real.'/', realpath(base_path()).'/') && (fileperms($real) & 0077) === 0, 503, 'module_private_rights_storage_required');

        $disk = Storage::build(['driver' => 'local', 'root' => $real, 'throw' => true,
            'visibility' => 'private', 'directory_visibility' => 'private',
            'permissions' => ['file' => ['private' => 0600], 'dir' => ['private' => 0700]]]);
        abort_unless($disk instanceof FilesystemAdapter, 503, 'module_private_rights_storage_required');

        return $disk;
    }
}
