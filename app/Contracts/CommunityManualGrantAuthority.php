<?php

namespace App\Contracts;

/** Optional capability of the existing Central Commerce authority. */
interface CommunityManualGrantAuthority
{
    /**
     * Read previously approved manual grants for this verified destination and workspace.
     * Null means the current delivery key or workspace is no longer eligible.
     * Package bindings come from the native first-delivery authority. Delivery and
     * activation come from their respective destination receipts. Never issue here.
     *
     * @return list<array<string, mixed>>|null
     */
    public function manualGrantFulfillment(string $installation, string $deliveryKey, string $tenant, string $workspace): ?array;

    /** Return the existing signed proof after rechecking live approval and destination. Never issue or renew. */
    public function existingManualGrantProof(string $installation, string $deliveryKey, string $tenant, string $workspace, string $grant): ?string;
}
