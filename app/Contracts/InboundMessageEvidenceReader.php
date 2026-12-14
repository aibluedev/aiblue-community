<?php

namespace App\Contracts;

/** Optional read-only integration, bound by Main. */
interface InboundMessageEvidenceReader
{
    /**
     * Resolve the exact inbound text revision and current link to the expected CRM record.
     * Derive tenant and actor from the active TenantContext. Recheck all grants on each call.
     * Reject an unavailable revision, changed link, or unauthorized scope.
     * Return complete UTF-8 text of at most 4096 bytes, rejecting larger bodies.
     */
    public function read(string $workspace, string $project, InboundMessageRevisionRef $source, string $crmRecord): string;
}
