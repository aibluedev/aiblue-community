<?php

namespace App\Platform\Privacy;

use InvalidArgumentException;

/** Public descriptions only; never script URLs or executable integration configuration. */
final class TrackingInventory
{
    /** @var array<string,array{provider:string,description:string,identifiers:list<string>,duration:string}> */
    private array $optional = ['affiliates' => ['provider' => 'Installation operator / scoped affiliate program', 'description' => 'Referral visit and signup attribution. Not purchase confirmation.', 'identifiers' => ['aiblue_referrals'], 'duration' => 'Operator-defined attribution window; withdrawal removes the controlled cookie.']];

    /** @param array<mixed> $identifiers */
    public function register(string $purpose, string $provider, string $description, array $identifiers, string $duration): void
    {
        if (! preg_match('/\A[a-z][a-z0-9_.-]{2,59}\z/', $purpose) || isset($this->optional[$purpose]) || $purpose === 'necessary' || count($identifiers) > 20) {
            throw new InvalidArgumentException('tracking_purpose_invalid');
        }
        foreach ([$provider, $description, $duration, ...$identifiers] as $value) {
            if (! is_string($value) || strlen($value) < 1 || strlen($value) > 600 || preg_match('/[<>\x00-\x1f]/', $value)) {
                throw new InvalidArgumentException('tracking_description_invalid');
            }
        }
        $identifiers = array_values(array_map(fn ($v): string => is_string($v) ? $v : throw new InvalidArgumentException('tracking_description_invalid'), $identifiers));
        $this->optional[$purpose] = compact('provider', 'description', 'identifiers', 'duration');
    }

    /** @return array<string,array{provider:string,description:string,identifiers:list<string>,duration:string}> */
    public function optional(): array
    {
        return $this->optional;
    }

    /** @return list<array<string,mixed>> */
    public function necessary(): array
    {
        return [
            ['identifier' => config('session.cookie'), 'provider' => 'This installation', 'purpose' => 'Authentication, OAuth state and security session', 'category' => 'necessary', 'duration' => 'Configured session lifetime', 'party' => 'first-party', 'consent_required' => false],
            ['identifier' => 'XSRF-TOKEN', 'provider' => 'This installation', 'purpose' => 'CSRF protection', 'category' => 'necessary', 'duration' => 'Session lifetime', 'party' => 'first-party', 'consent_required' => false],
            ['identifier' => 'aiblue_privacy', 'provider' => 'This installation', 'purpose' => 'Remember this browser privacy choice', 'category' => 'necessary', 'duration' => 'Configured privacy retention', 'party' => 'first-party', 'consent_required' => false],
            ['identifier' => 'appearance, sidebar_state, aiblue-panel-width-v1:*, aiblue-history:*, aiblue-canvas-auto', 'provider' => 'This installation', 'purpose' => 'User-requested interface preferences, without cross-site tracking', 'category' => 'functional-requested', 'duration' => 'Browser storage until cleared; appearance/sidebar cookies have their configured max-age', 'party' => 'first-party', 'consent_required' => false],
            ['identifier' => 'aiblue-*-draft*, aiblue-canvas-*, aiblue-pending:*, instruction editor and voice insertion keys', 'provider' => 'This installation', 'purpose' => 'Recover user-requested drafts, editor concurrency and once-only request/transcript insertion', 'category' => 'functional-requested', 'duration' => 'Session or application recovery expiry; local drafts until cleared/recovered', 'party' => 'first-party', 'consent_required' => false],
            ['identifier' => 'locale in security session / authenticated personal preference', 'provider' => 'This installation', 'purpose' => 'User-selected interface language', 'category' => 'functional-requested', 'duration' => 'Session or until changed in the account', 'party' => 'first-party', 'consent_required' => false],
        ];
    }
}
