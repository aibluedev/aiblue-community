<?php

namespace App\Platform\Identity;

use App\Models\User;
use App\Platform\Installation\BrandingSettings;
use App\Platform\Localization\LanguagePacks;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ProfileFields
{
    /**
     * aiblue.profile-presentation.v1: current active SELF only.
     * Extensions may reuse this projection for their own current-user display;
     * it never authorizes peer/admin discovery, a tenant view or a public image.
     *
     * @return array{schema:string,id:int,name:string,avatar:?string}
     */
    public function presentation(User $subject): array
    {
        $current = $this->avatarSubject($subject);
        $digest = ($current->getAttributes()['avatar_digest'] ?? null);
        $url = null;
        if ($this->avatarDigest($digest)) {
            try {
                if (Storage::disk('local')->exists($this->avatarPath($current->id, $digest))) {
                    $url = '/settings/profile/avatar/'.$digest;
                }
            } catch (\Throwable) {
                // A missing/unavailable optional picture never blocks the profile.
            }
        }

        return ['schema' => 'aiblue.profile-presentation.v1', 'id' => $current->id, 'name' => $current->name, 'avatar' => $url];
    }

    /** Self identity is installation-owned; no tenant membership grants access to another user's image. */
    private function avatarSubject(User $subject): User
    {
        abort_unless(auth()->id() !== null && (int) auth()->id() === $subject->id, 403);
        $current = User::whereKey($subject->id)->firstOrFail();
        abort_unless($current->isActive(), 403);

        return $current;
    }

    private function avatarDigest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private function avatarPath(int $user, string $digest): string
    {
        abort_unless($user > 0 && $this->avatarDigest($digest), 404);

        return 'profile-avatars/'.$user.'/'.$digest.'.webp';
    }

    /** @return array{bytes:string,mime:string} */
    public function avatarAsset(User $subject, string $digest): array
    {
        $current = $this->avatarSubject($subject);
        abort_unless($this->avatarDigest($digest) && ($current->getAttributes()['avatar_digest'] ?? null) === $digest, 404);
        try {
            $disk = Storage::disk('local');
            $path = $this->avatarPath($current->id, $digest);
            abort_unless($disk->size($path) > 0 && $disk->size($path) <= 524288, 404);
            $bytes = $disk->get($path);
        } catch (\Throwable) {
            abort(404);
        }
        $info = is_string($bytes) && strlen($bytes) <= 524288 ? @getimagesizefromstring($bytes) : false;
        abort_unless(is_string($bytes) && hash_equals($digest, hash('sha256', $bytes)) && is_array($info)
            && $info[0] === 256 && $info[1] === 256 && $info['mime'] === 'image/webp', 404);

        return ['bytes' => $bytes, 'mime' => 'image/webp'];
    }

    /** No caller-supplied identity/path, no original file retention or external image URL. */
    public function avatar(User $subject, ?UploadedFile $file, int $version, bool $remove): void
    {
        $initial = $this->avatarSubject($subject);
        abort_unless(array_key_exists('avatar_digest', $initial->getAttributes()), 503, 'profile_avatar_unavailable');
        abort_unless($version >= 1 && ($remove ? $file === null : $file !== null), 422, 'profile_avatar_action_conflict');
        $asset = $file !== null ? app(BrandingSettings::class)->profileImage($file) : null;
        $previous = null;
        $attemptedDigest = null;
        try {
            DB::transaction(function () use ($subject, $asset, $version, &$previous, &$attemptedDigest) {
                $current = User::whereKey($subject->id)->lockForUpdate()->firstOrFail();
                abort_unless($current->isActive(), 403);
                abort_unless($current->management_version === $version, 409, 'profile_version_conflict');
                $previous = ($current->getAttributes()['avatar_digest'] ?? null);
                $digest = $asset['digest'] ?? null;
                $repaired = false;
                if ($asset !== null) {
                    $path = $this->avatarPath($current->id, $digest);
                    $disk = Storage::disk('local');
                    $valid = false;
                    if ($disk->exists($path) && $disk->size($path) > 0 && $disk->size($path) <= 524288) {
                        $stored = $disk->get($path);
                        $valid = is_string($stored) && hash_equals($digest, hash('sha256', $stored));
                    }
                    if (! $valid) {
                        $attemptedDigest = $digest;
                        abort_unless($disk->put($path, $asset['bytes'], ['visibility' => 'private']) === true, 503, 'profile_avatar_storage_unavailable');
                        $repaired = true;
                    }
                }
                if ($digest === $previous) {
                    if ($repaired) {
                        ManagementEvents::record('profile.avatar.updated.v1', $current->id, ['removed' => false, 'management_version' => $current->management_version, 'storage_repaired' => true]);
                    }

                    return;
                }
                $current->forceFill(['avatar_digest' => $digest, 'management_version' => $current->management_version + 1])->save();
                ManagementEvents::record('profile.avatar.updated.v1', $current->id, ['removed' => $digest === null, 'management_version' => $current->management_version]);
                $subject->forceFill(['avatar_digest' => $digest, 'management_version' => $current->management_version]);
            });
        } catch (\Throwable $failure) {
            if ($attemptedDigest !== null) {
                try {
                    // A concurrent successful request may now reference these
                    // same bytes. Compensation uses the SAME locked recheck.
                    $this->discardAvatar($subject->id, $attemptedDigest);
                } catch (\Throwable) {
                    // Preserve the original failure; never delete without proof.
                }
            }
            throw $failure;
        }
        // The outermost commit, not just a nested savepoint, owns cleanup.
        if ($this->avatarDigest($previous) && $previous !== ($asset['digest'] ?? null)) {
            $userId = $subject->id;
            DB::afterCommit(fn () => $this->discardAvatar($userId, $previous));
        }
    }

    /** Delete only while the SAME user's row lock proves this blob is unreferenced. */
    private function discardAvatar(int $userId, string $digest): void
    {
        DB::transaction(function () use ($userId, $digest) {
            $current = User::whereKey($userId)->lockForUpdate()->first();
            $disk = Storage::disk('local');
            if ($current && array_key_exists('avatar_digest', $current->getAttributes()) && ($current->getAttributes()['avatar_digest'] ?? null) !== $digest && $disk->exists($this->avatarPath($userId, $digest))) {
                abort_unless($disk->delete($this->avatarPath($userId, $digest)), 503, 'profile_avatar_storage_unavailable');
            }
        });
    }

    /** A display preference is not a change to authority or an execution grant. */
    public function language(User $user, string $locale): void
    {
        abort_unless(auth()->id() === $user->id, 403);
        Validator::make(['language' => $locale], ['language' => ['required', Rule::in(array_column(app(LanguagePacks::class)->enabled(), 'locale'))]])->validate();
        DB::transaction(function () use ($user, $locale) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->isActive(), 403);
            if ($locked->language !== $locale) {
                $locked->forceFill(['language' => $locale])->save();
                ManagementEvents::record('profile.language.selected.v1', $user->id, ['locale' => $locale]);
            }
        });
        // Keep the current authenticated principal in sync in the same request
        // and in sequential requests handled by a reused application container.
        $user->language = $locale;
    }

    /** @return array<string,mixed> */
    public function view(int $user, string $audience = 'self'): array
    {
        $fields = DB::table('profile_fields')->where('active', true)->when($audience !== 'installation', fn ($q) => $q->whereIn('visibility', $audience === 'workspace' ? ['workspace'] : ['self', 'workspace']))->orderBy('key')->get()->map(fn ($f) => [...(array) $f, 'options' => json_decode($f->options, true)])->all();
        $values = DB::table('user_profile_values')->where('user_id', $user)->whereIn('field_key', array_column($fields, 'key'))->get()->mapWithKeys(fn ($v) => [$v->field_key => json_decode($v->value, true)])->all();

        return ['definitions' => $fields, 'values' => $values];
    }

    /** @param array<string,mixed> $values */
    private function write(User $user, array $values, bool $installation = false): void
    {
        /** @var list<array{key:string,type:string,required:bool,options:list<string>}> $fields */
        $fields = $this->view($user->id, $installation ? 'installation' : 'self')['definitions'];
        abort_unless(array_diff(array_keys($values), array_column($fields, 'key')) === [], 422, 'unknown_profile_field');
        $rules = [];
        foreach ($fields as $field) {
            $rules[$field['key']] = [$field['required'] ? 'required' : 'nullable', ...match ($field['type']) {
                'text' => ['string', 'max:500'],
                'number' => ['numeric', 'between:-1000000000,1000000000'],
                'boolean' => ['boolean'],
                'date' => ['date_format:Y-m-d'],
                'select' => ['string', Rule::in($field['options'])],
                default => ['prohibited'],
            }];
        }
        $validated = Validator::make($values, $rules)->validate();
        foreach ($validated as $key => $value) {
            $type = collect($fields)->firstWhere('key', $key)['type'];
            $value = $value === null ? null : match ($type) {
                'boolean' => (bool) $value, 'number' => (float) $value, default => $value
            };
            DB::table('user_profile_values')->updateOrInsert(['user_id' => $user->id, 'field_key' => $key], ['value' => json_encode($value, JSON_THROW_ON_ERROR)]);
        }
    }

    /** @param array<string,mixed> $data */
    public function configure(array $data): void
    {
        AuthenticationSettings::authorize();
        $d = Validator::make($data, ['key' => ['required', 'regex:/\A[a-z][a-z0-9_]{1,39}\z/'], 'label' => ['required', 'string', 'max:80'], 'type' => ['required', 'in:text,number,boolean,date,select'], 'required' => ['required', 'boolean'], 'visibility' => ['required', 'in:self,workspace,admin'], 'active' => ['required', 'boolean'], 'options' => ['array', 'max:20'], 'options.*' => ['string', 'max:80', 'distinct'], 'version' => ['nullable', 'integer', 'min:1']])->validate();
        $d['version'] = isset($d['version']) ? (int) $d['version'] : null;
        DB::transaction(function () use ($d) {
            DB::table('user_management_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
            $old = DB::table('profile_fields')->where('key', $d['key'])->first();
            abort_if(! $old && DB::table('profile_fields')->count() >= 20, 422, 'profile_field_limit');
            abort_unless(($old->version ?? null) === ($d['version'] ?? null), 409);
            abort_if($old && $old->type !== $d['type'], 422, 'profile_field_type_immutable');
            abort_if($d['type'] === 'select' && empty($d['options']), 422, 'profile_field_options_required');
            DB::table('profile_fields')->updateOrInsert(['key' => $d['key']], ['label' => $d['label'], 'type' => $d['type'], 'required' => $d['required'], 'visibility' => $d['visibility'], 'active' => $d['active'], 'options' => json_encode($d['options'] ?? []), 'version' => ($old->version ?? 0) + 1]);
            ManagementEvents::record('profile_field.configured', null, ['key' => $d['key']]);
        });
    }

    /** @param array<string,mixed> $data */
    public function update(User $user, array $data, bool $installation = false): void
    {
        if ($installation) {
            AuthenticationSettings::authorize();
        } else {
            abort_unless(auth()->id() === $user->id && $user->isActive(), 403);
        }
        DB::transaction(function () use ($user, $data, $installation) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if(isset($data['management_version']) && $locked->management_version !== (int) $data['management_version'], 409, 'profile_version_conflict');
            $data['email'] = strtolower(trim((string) ($data['email'] ?? '')));
            if (isset($data['country'])) {
                $data['country'] = strtoupper($data['country']);
            }
            $d = Validator::make($data, ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)], 'phone' => ['nullable', 'string', 'max:40', 'regex:/\A[+0-9(). -]*\z/'], 'country' => ['nullable', 'string', 'regex:/\A[A-Z]{2}\z/'], 'language' => ['sometimes', Rule::in(array_unique([...array_column(app(LanguagePacks::class)->enabled(), 'locale'), $user->language]))], 'custom' => ['sometimes', 'array', 'max:40']])->validate();
            if (array_key_exists('custom', $d)) {
                $this->write($locked, $d['custom'], $installation);
            } else {
                // Required fields apply on complete profile writes, retaining old values.
                $this->write($locked, $this->view($locked->id, $installation ? 'installation' : 'self')['values'], $installation);
            }
            unset($d['custom']);
            $locked->forceFill($d);
            if ($locked->isDirty('email')) {
                $locked->email_verified_at = null;
            }
            $changed = array_keys($locked->getDirty());
            $locked->management_version++;
            $locked->save();
            ManagementEvents::record('profile.updated', $user->id, ['fields' => $changed]);
        });
    }
}
