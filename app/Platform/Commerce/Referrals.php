<?php

namespace App\Platform\Commerce;

use App\Contracts\TrackingConsent;
use App\Models\User;
use App\Platform\AI\Scope;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opaque cookie proof attributes registration; it never grants membership or confirms a purchase. */
final class Referrals
{
    public const COOKIE = 'aiblue_referrals';

    /** @return list<string> */
    private function cookies(?string $cookie): array
    {
        try {
            $v = json_decode($cookie ?? '[]', true, 8, JSON_THROW_ON_ERROR);

            return is_array($v) && array_is_list($v) && count($v) <= 4 && collect($v)->every(fn ($x) => is_string($x) && strlen($x) < 1500) ? $v : [];
        } catch (\JsonException) {
            return [];
        }
    }

    private function active(\stdClass $r): bool
    {
        return $r->active && $r->rule_snapshot && strtotime($r->effective_from) <= time() && (! $r->effective_until || strtotime($r->effective_until) > time());
    }

    private function verified(string $sealed): ?\stdClass
    {
        try {
            $d = Scope::decode(Crypt::decryptString($sealed));
            if (! Str::isUuid($d['id'] ?? '') || preg_match('/\A[a-f0-9]{64}\z/', $d['proof'] ?? '') !== 1) {
                return null;
            }
            DB::select("SELECT set_config('platform.affiliate_visit',?,true)", [$d['proof']]);
            $v = DB::table('affiliate_visits')->where('id', $d['id'])->where('visit_hash', $d['proof'])->where('expires_at', '>', now())->first();
            if (! $v) {
                return null;
            }
            $route = DB::table('affiliate_referral_routes')->where('link_id', $v->link_id)->lockForUpdate()->first();

            return $route && $this->active($route) ? $v : null;
        } catch (DecryptException|\JsonException) {
            return null;
        }
    }

    /** @return array{cookie:string,minutes:int} */
    public function visit(string $token, ?string $cookie): array
    {
        abort_unless(app(TrackingConsent::class)->allows(request(), 'affiliates'), 403, 'affiliate_tracking_requires_privacy_choice');
        abort_unless(preg_match('/\A[A-Za-z0-9]{64}\z/', $token) === 1, 404);

        return DB::transaction(function () use ($token, $cookie) {
            $route = DB::table('affiliate_referral_routes')->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            abort_unless($route && $this->active($route), 404);
            $rule = Scope::decode($route->rule_snapshot);
            $previous = [];
            $current = null;
            $expires = (int) now()->timestamp;
            foreach ($this->cookies($cookie) as $sealed) {
                $v = $this->verified($sealed);
                if ($v) {
                    $expires = max($expires, (int) strtotime($v->expires_at));
                    if ($v->program_id === $route->program_id) {
                        $current = $sealed;
                    } else {
                        $previous[] = $sealed;
                    }
                }
            }
            $proof = hash('sha256', random_bytes(32));
            $id = (string) Str::uuid();
            $until = now()->addDays($rule['window_days']);
            DB::select("SELECT set_config('platform.affiliate_visit',?,true)", [$proof]);
            DB::table('affiliate_visits')->insert(['id' => $id, 'scope_key' => $route->scope_key, 'tenant_id' => $route->tenant_id, 'workspace_id' => $route->workspace_id, 'program_id' => $route->program_id, 'affiliate_id' => $route->affiliate_id, 'link_id' => $route->link_id, 'visit_hash' => $proof, 'rule_id' => $route->rule_id, 'rule_snapshot' => $route->rule_snapshot, 'expires_at' => $until, 'created_at' => now(), 'updated_at' => now()]);
            $sealed = $current && $rule['conflict_policy'] === 'first_touch' ? $current : Crypt::encryptString(Scope::json(['id' => $id, 'proof' => $proof]));
            $previous[] = $sealed;

            return ['cookie' => Scope::json(array_slice($previous, -4)), 'minutes' => max(1, (int) ceil((max($expires, (int) $until->timestamp) - (int) now()->timestamp) / 60))];
        });
    }

    public function registered(User $user, ?string $cookie): void
    {
        if (! $cookie || ! app(TrackingConsent::class)->allows(request(), 'affiliates')) {
            return;
        }
        DB::transaction(function () use ($user, $cookie) {
            foreach ($this->cookies($cookie) as $sealed) {
                $v = $this->verified($sealed);
                if ($v) {
                    // The proof came from an authenticated server cookie and a live route,
                    // never an affiliate ID supplied by the registration request.
                    DB::table('affiliate_signups')->insertOrIgnore(['id' => (string) Str::uuid(), 'scope_key' => $v->scope_key, 'tenant_id' => $v->tenant_id, 'workspace_id' => $v->workspace_id, 'program_id' => $v->program_id, 'affiliate_id' => $v->affiliate_id, 'visit_id' => $v->id, 'visit_hash' => $v->visit_hash, 'customer_user_id' => $user->id, 'rule_snapshot' => $v->rule_snapshot, 'expires_at' => $v->expires_at, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
    }
}
