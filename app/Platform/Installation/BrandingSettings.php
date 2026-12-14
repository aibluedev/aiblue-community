<?php

namespace App\Platform\Installation;

use App\Platform\AI\Scope;
use App\Platform\Identity\AuthenticationSettings;
use App\Platform\Identity\ManagementEvents;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Installation-global public identity only. No tenant/project text or secrets enter this projection. */
final class BrandingSettings
{
    /** @var array<string,mixed>|null */
    private ?array $cached = null;

    private const DEFAULT_COVER = ['url' => '/images/onboarding-cover.webp', 'digest' => '6c51ced7cecf1f8e10c9f86f40f27e13e83b696549862f48b1cb77a8abcdcfb1', 'mime' => 'image/webp'];

    /** @return array<string,mixed> */
    public function public(): array
    {
        if ($this->cached !== null) {
            return $this->cached;
        }
        $r = Schema::hasTable('installation_settings') ? DB::table('installation_settings')->where('id', 1)->first() : null;
        $b = ($r->branding ?? null) ? Scope::decode($r->branding) : [];
        $defaultName = (string) config('app.name', 'aiBlue Platform');
        if (in_array(trim($defaultName), ['', 'Laravel'], true)) {
            $defaultName = 'aiBlue Platform';
        }
        $primary = $b['primary'] ?? null;
        $accent = $b['accent'] ?? null;
        $palette = $primary && $accent ? BrandPalette::compile($primary, $accent) : null;
        $css = '';
        foreach ($palette ?? [] as $mode => $values) {
            $css .= ($mode === 'light' ? ':root' : '.dark,[data-theme="dark"]').'{';
            foreach ($values as $key => $value) {
                $css .= '--'.$key.':'.$value.';';
            }
            $css .= '}';
        }
        $logo = $b['logo']['digest'] ?? null;
        $favicon = $b['favicon']['digest'] ?? null;
        $cover = $b['onboarding_cover'] ?? null;
        $cover = is_array($cover) && preg_match('/\A[a-f0-9]{64}\z/', $cover['digest'] ?? '') && in_array($cover['mime'] ?? null, ['image/png', 'image/jpeg', 'image/webp'], true)
            ? ['url' => '/branding/onboarding-cover/'.$cover['digest'], 'digest' => $cover['digest'], 'mime' => $cover['mime']]
            : self::DEFAULT_COVER;

        return $this->cached = ['name' => $b['name'] ?? $defaultName, 'description' => $b['description'] ?? '', 'primary' => $primary, 'accent' => $accent, 'palette' => $palette, 'css' => $css, 'logo_url' => $logo ? '/branding/logo/'.$logo : null, 'favicon_url' => $favicon ? '/branding/favicon/'.$favicon : '/favicon.svg', 'favicon_type' => $favicon ? 'image/png' : 'image/svg+xml', 'customized' => $b !== [], 'onboarding_cover' => $cover];
    }

    /** @return array<string,mixed> */
    public function configuration(): array
    {
        AuthenticationSettings::authorize();

        return [...$this->public(), 'version' => DB::table('installation_settings')->where('id', 1)->value('version'), 'image_bytes' => 524288, 'logo_pixels' => 2000000, 'favicon_max_dimension' => 256, 'onboarding_cover_customized' => $this->public()['onboarding_cover']['url'] !== self::DEFAULT_COVER['url']];
    }

    /** @param array<string,mixed> $data */
    public function save(array $data, ?UploadedFile $logo, ?UploadedFile $favicon): void
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['version' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:80', 'not_regex:/[<>\x00-\x1f\x7f]/u'], 'description' => ['present', 'nullable', 'string', 'max:240', 'not_regex:/[<>\x00-\x1f\x7f]/u'], 'primary' => ['required', 'regex:/\A#[0-9a-fA-F]{6}\z/'], 'accent' => ['required', 'regex:/\A#[0-9a-fA-F]{6}\z/'], 'remove_logo' => ['sometimes', 'boolean'], 'remove_favicon' => ['sometimes', 'boolean'], 'public_assets_confirmed' => ['required', 'accepted']])->validate();
        // Bound/validate files before any durable setting changes. Original files are never executable/public paths.
        $assets = [];
        foreach (['logo' => $logo, 'favicon' => $favicon] as $kind => $file) {
            if ($file) {
                try {
                    $assets[$kind] = $this->image($file, $kind);
                } catch (HttpException $e) {
                    if ($e->getStatusCode() !== 422) {
                        throw $e;
                    }
                    throw ValidationException::withMessages([$kind => $e->getMessage()]);
                }
            }
        }
        DB::transaction(function () use ($d, $assets) {
            $r = DB::table('installation_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (! hash_equals($r->version, $d['version'])) {
                throw ValidationException::withMessages(['version' => 'installation_settings_changed']);
            }
            $old = $r->branding ? Scope::decode($r->branding) : [];
            $next = array_intersect_key($d, array_flip(['name', 'description', 'primary', 'accent']));
            if (isset($old['onboarding_cover'])) {
                $next['onboarding_cover'] = $old['onboarding_cover'];
            }
            foreach (['logo', 'favicon'] as $kind) {
                $next[$kind] = ! empty($d['remove_'.$kind]) ? null : ($old[$kind] ?? null);
                if (isset($assets[$kind])) {
                    $a = $assets[$kind];
                    abort_unless(Storage::disk('local')->put('installation-branding/'.$a['digest'].'.img', $a['bytes']) === true, 503, 'branding_storage_unavailable');
                    $next[$kind] = ['digest' => $a['digest'], 'mime' => $a['mime']];
                }
            }
            $version = (string) Str::uuid();
            DB::table('installation_settings')->where('id', 1)->update(['branding' => Scope::json($next), 'version' => $version, 'updated_by' => auth()->id(), 'updated_at' => now()]);
            ManagementEvents::record('installation.branding.updated.v1', null, ['version' => $version, 'previous_version' => $r->version, 'public_configuration_sha256' => hash('sha256', Scope::json($next))]);
            $this->cached = null;
        });
    }

    /**
     * Cover-only CAS update. Historical bytes remain private for existing recovery.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveCover(array $data, ?UploadedFile $cover): void
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['version' => ['required', 'uuid'], 'action' => ['required', 'in:replace,remove,default'], 'public_assets_confirmed' => ($data['action'] ?? null) === 'replace' ? ['required', 'accepted'] : ['sometimes', 'accepted']])->validate();
        $asset = null;
        if ($d['action'] === 'replace') {
            if ($cover === null) {
                throw ValidationException::withMessages(['onboarding_cover' => 'branding_image_required']);
            }
            try {
                $asset = $this->image($cover, 'onboarding_cover');
            } catch (HttpException $failure) {
                if ($failure->getStatusCode() !== 422) {
                    throw $failure;
                }
                throw ValidationException::withMessages(['onboarding_cover' => $failure->getMessage()]);
            }
        } elseif ($cover !== null) {
            throw ValidationException::withMessages(['onboarding_cover' => 'branding_cover_action_conflict']);
        }
        DB::transaction(function () use ($d, $asset) {
            $record = DB::table('installation_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (! hash_equals($record->version, $d['version'])) {
                throw ValidationException::withMessages(['version' => 'installation_settings_changed']);
            }
            $branding = $record->branding ? Scope::decode($record->branding) : [];
            if ($asset !== null) {
                abort_unless(Storage::disk('local')->put('installation-branding/'.$asset['digest'].'.img', $asset['bytes']) === true, 503, 'branding_storage_unavailable');
                $branding['onboarding_cover'] = ['digest' => $asset['digest'], 'mime' => $asset['mime']];
            } else {
                unset($branding['onboarding_cover']);
            }
            $next = (string) Str::uuid();
            DB::table('installation_settings')->where('id', 1)->update(['branding' => $branding === [] ? null : Scope::json($branding), 'version' => $next, 'updated_by' => auth()->id(), 'updated_at' => now()]);
            ManagementEvents::record('installation.branding.cover.updated.v1', null, ['version' => $next, 'previous_version' => $record->version, 'action' => $d['action'], 'digest' => $asset['digest'] ?? self::DEFAULT_COVER['digest'], 'retained_old_assets_privately' => true]);
            $this->cached = null;
        });
    }

    public function reset(string $version): void
    {
        AuthenticationSettings::authorize();
        DB::transaction(function () use ($version) {
            $r = DB::table('installation_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            if (! hash_equals($r->version, $version)) {
                throw ValidationException::withMessages(['version' => 'installation_settings_changed']);
            }
            $next = (string) Str::uuid();
            DB::table('installation_settings')->where('id', 1)->update(['branding' => null, 'version' => $next, 'updated_by' => auth()->id(), 'updated_at' => now()]);
            ManagementEvents::record('installation.branding.reset.v1', null, ['version' => $next, 'previous_version' => $r->version, 'retained_old_assets_privately' => true]);
            $this->cached = null;
        });
    }

    /**
     * Pure bounded image processing shared with private profile pictures.
     * Identity authorization and persistence remain with ProfileFields.
     *
     * @return array{bytes:string,mime:string,digest:string}
     */
    public function profileImage(UploadedFile $file): array
    {
        return $this->image($file, 'profile_avatar');
    }

    private function validateProfileDimensions(int $width, int $height): void
    {
        abort_unless($width > 0 && $height > 0 && $width <= 2048 && $height <= 2048 && $width * $height <= 2000000, 422, 'branding_image_type_or_dimensions');
    }

    /** @return array{bytes:string,mime:string,digest:string} */
    private function profileRaster(string $bytes): array
    {
        abort_unless(function_exists('imagecreatefromstring') && function_exists('imagewebp'), 503, 'profile_avatar_processing_unavailable');
        $source = @imagecreatefromstring($bytes);
        abort_unless($source !== false, 422, 'branding_image_type_or_dimensions');
        $target = false;
        try {
            $this->validateProfileDimensions(imagesx($source), imagesy($source));
            // Decode to pixels, crop independently of client input, and encode a
            // fresh image. No EXIF/GPS/ICC/comment or original trailing bytes survive.
            $target = imagecreatetruecolor(256, 256);
            abort_unless($target !== false, 503, 'profile_avatar_processing_unavailable');
            imagealphablending($target, false);
            imagesavealpha($target, true);
            $clear = imagecolorallocatealpha($target, 0, 0, 0, 127);
            abort_unless($clear !== false, 503, 'profile_avatar_processing_unavailable');
            imagefill($target, 0, 0, $clear);
            $side = min(imagesx($source), imagesy($source));
            abort_unless(imagecopyresampled($target, $source, 0, 0, intdiv(imagesx($source) - $side, 2), intdiv(imagesy($source) - $side, 2), 256, 256, $side, $side), 422, 'branding_image_type_or_dimensions');
            ob_start();
            try {
                $encoded = @imagewebp($target, null, 82);
                $output = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            $info = is_string($output) ? @getimagesizefromstring($output) : false;
            abort_unless($encoded && is_string($output) && strlen($output) > 0 && strlen($output) <= 524288
                && is_array($info) && $info[0] === 256 && $info[1] === 256 && $info['mime'] === 'image/webp', 503, 'profile_avatar_processing_unavailable');

            return ['bytes' => $output, 'mime' => 'image/webp', 'digest' => hash('sha256', $output)];
        } finally {
            imagedestroy($source);
            if ($target !== false) {
                imagedestroy($target);
            }
        }
    }

    /** @return array{bytes:string,mime:string,digest:string} */
    private function image(UploadedFile $file, string $kind): array
    {
        abort_unless($file->isValid() && $file->getSize() > 0 && $file->getSize() <= 524288, 422, 'branding_image_size');
        $bytes = file_get_contents($file->getRealPath());
        abort_unless(is_string($bytes), 422, 'branding_image_unreadable');
        $info = @getimagesizefromstring($bytes);
        abort_unless(is_array($info), 422, 'branding_image_type_or_dimensions');
        if ($kind === 'favicon') {
            abort_unless($info['mime'] === 'image/png' && $info[0] === $info[1] && $info[0] >= 16 && $info[0] <= 256, 422, 'branding_favicon_dimensions');
        }
        abort_unless(in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp'], true) && $file->getMimeType() === $info['mime'] && $info[0] > 0 && $info[1] > 0 && $info[0] <= 2048 && $info[1] <= 2048 && $info[0] * $info[1] <= 2000000, 422, 'branding_image_type_or_dimensions');

        if ($kind === 'profile_avatar') {
            return $this->profileRaster($bytes);
        }

        if ($kind === 'onboarding_cover' && function_exists('imagecreatefromstring') && ($info['mime'] !== 'image/webp' || function_exists('imagecreatefromwebp'))) {
            $decoded = @imagecreatefromstring($bytes);
            abort_unless($decoded !== false, 422, 'branding_image_type_or_dimensions');
            try {
                // Tiny assets do not justify a lossy format change for a few header bytes.
                // GD does not apply/preserve EXIF orientation; retain such JPEGs verbatim.
                $safeMetadata = $info['mime'] !== 'image/jpeg' || ! str_contains($bytes, "Exif\0\0");
                if ($safeMetadata && $info['mime'] !== 'image/webp' && strlen($bytes) >= 1024 && function_exists('imagewebp')) {
                    $trueColor = imageistruecolor($decoded) || @imagepalettetotruecolor($decoded);
                    $alpha = $trueColor && @imagealphablending($decoded, false) && @imagesavealpha($decoded, true);
                    if ($alpha) {
                        $optimized = '';
                        $overflow = false;
                        $limit = min(524288, strlen($bytes) - 1);
                        $level = ob_get_level();
                        $encoded = false;
                        $buffered = ob_start(static function (string $chunk) use (&$optimized, &$overflow, $limit): string {
                            if (! $overflow && strlen($chunk) <= $limit - strlen($optimized)) {
                                $optimized .= $chunk;
                            } else {
                                $overflow = true;
                                $optimized = '';
                            }

                            return '';
                        }, 8192);
                        if ($buffered) {
                            try {
                                $encoded = @imagewebp($decoded, null, 85);
                                ob_end_flush();
                            } catch (\Throwable) {
                                $encoded = false;
                            } finally {
                                while (ob_get_level() > $level) {
                                    ob_end_clean();
                                }
                            }
                        }
                        $candidate = $encoded && ! $overflow && $optimized !== '' ? @getimagesizefromstring($optimized) : false;
                        if (is_array($candidate) && $candidate['mime'] === 'image/webp' && $candidate[0] === $info[0] && $candidate[1] === $info[1] && strlen($optimized) < strlen($bytes) && strlen($optimized) <= 524288) {
                            $bytes = $optimized;
                            $info['mime'] = 'image/webp';
                        }
                    }
                }
            } finally {
                imagedestroy($decoded);
            }
        }

        return ['bytes' => $bytes, 'mime' => $info['mime'], 'digest' => hash('sha256', $bytes)];
    }

    /** Active, explicitly public installation assets only. Never accept a storage path from a URL. */
    /** @return array{bytes:string,mime:string} */
    public function asset(string $kind, string $digest): array
    {
        abort_unless(in_array($kind, ['logo', 'favicon', 'onboarding-cover'], true) && preg_match('/\A[a-f0-9]{64}\z/', $digest), 404);
        $r = DB::table('installation_settings')->where('id', 1)->firstOrFail();
        $key = $kind === 'onboarding-cover' ? 'onboarding_cover' : $kind;
        $a = $r->branding ? (Scope::decode($r->branding)[$key] ?? null) : null;
        abort_unless($a && hash_equals($a['digest'], $digest), 404);
        try {
            $bytes = Storage::disk('local')->get('installation-branding/'.$digest.'.img');
        } catch (\Throwable) {
            abort(404);
        }
        abort_unless(is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)), 404);

        return ['bytes' => $bytes, 'mime' => $a['mime']];
    }
}
