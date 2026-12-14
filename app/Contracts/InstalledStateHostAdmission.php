<?php

namespace App\Contracts;

/** A previously admitted, still-live one-shot capability from the existing local host agent. */
interface InstalledStateHostAdmission
{
    /**
     * Assert the retained authenticated host purpose/job/phase/plan/candidate/installation
     * binding, expiry, revocation and lock. Repeated checks MUST NOT consume another grant.
     * This contract does not authenticate caller booleans or create an application session.
     */
    public function assertActive(string $installationId): void;
}
