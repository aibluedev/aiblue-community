<?php

namespace App\Platform\Privacy;

use App\Models\User;
use App\Platform\Identity\ManagementEvents;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class TermsAcceptance
{
    public function __construct(private LegalDocuments $documents, private PrivacyPreferences $privacy) {}

    public function required(?User $user): bool
    {
        $s = $this->privacy->settings();

        return $s && $s->require_terms && (! $user || $s->reaccept_existing || ($s->terms_required_after_user_id !== null && $user->id > $s->terms_required_after_user_id));
    }

    public function pending(User $user): bool
    {
        if (! $this->required($user)) {
            return false;
        }
        $r = $this->documents->published('terms', app()->getLocale());

        return ! $r || ! DB::table('legal_acceptances')->where('user_id', $user->id)->where('revision_id', $r['id'])->exists();
    }

    /** Exact shown locale/version, bound to the initiating browser session and user.
     * @return array<string,mixed>|null */
    public function presentation(Request $r): ?array
    {
        if (! $this->required($r->user())) {
            return null;
        }
        $v = $this->documents->published('terms', app()->getLocale());
        if (! $v) {
            return ['unavailable' => true];
        }
        $proof = Crypt::encryptString(json_encode(['revision' => $v['id'], 'locale' => $v['locale'], 'session' => hash('sha256', $r->session()->getId()), 'user' => $r->user()?->id, 'until' => time() + 7200], JSON_THROW_ON_ERROR));

        return [...$v, 'proof' => $proof, 'unavailable' => false];
    }

    /** @param array<string,mixed> $data
     * @return array<string,mixed>|null */
    public function validate(Request $r, array $data, ?User $forUser = null): ?array
    {
        if (DB::transactionLevel() > 0 && $this->privacy->settings()) {
            DB::table('privacy_settings')->where('id', 1)->lockForUpdate()->firstOrFail();
        }
        $user = $forUser ?? $r->user();
        if (! $this->required($user)) {
            return null;
        }
        $d = Validator::make($data, ['terms_accepted' => ['required', 'accepted'], 'terms_proof' => ['required', 'string', 'max:3000']])->validate();
        try {
            $p = json_decode(Crypt::decryptString($d['terms_proof']), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            $p = [];
        }
        abort_unless(is_array($p) && ($p['until'] ?? 0) >= time() && ($p['user'] ?? null) === $r->user()?->id && hash_equals(hash('sha256', $r->session()->getId()), $p['session'] ?? ''), 422, 'terms_presentation_expired');
        $current = $this->documents->published('terms', $p['locale'] ?? '');
        abort_unless($current && $current['id'] === ($p['revision'] ?? null), 409, 'terms_version_changed');

        return $current;
    }

    /** @param array<string,mixed>|null $revision */
    public function record(User $user, ?array $revision): void
    {
        if ($revision) {
            $inserted = DB::table('legal_acceptances')->insertOrIgnore(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'revision_id' => $revision['id'], 'locale' => $revision['locale'], 'content_sha256' => $revision['sha256'], 'created_at' => now()]);
            if ($inserted) {
                ManagementEvents::record('legal.terms.accepted.v1', $user->id, ['revision_id' => $revision['id'], 'locale' => $revision['locale'], 'content_sha256' => $revision['sha256']]);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public function history(User $user): array
    {
        return array_values(DB::table('legal_acceptances')->where('user_id', $user->id)->orderByDesc('created_at')->limit(50)->get(['revision_id', 'locale', 'content_sha256', 'created_at'])->map(fn ($r) => (array) $r)->all());
    }
}
