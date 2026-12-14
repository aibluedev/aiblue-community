<?php

namespace App\Contracts;

use Illuminate\Support\Str;

/** The source module's immutable identity for one authorized draft operation. */
final readonly class ScopedDraftReference
{
    public function __construct(
        public string $module,
        public string $operation,
        public string $revision,
        public string $contentSha256,
    ) {
        abort_unless(preg_match('/\A[a-z0-9][a-z0-9.-]{0,99}\z/', $module) && Str::isUuid($operation) && strtolower($operation) === $operation
            && preg_match('/\A[A-Za-z0-9_.:-]{1,128}\z/', $revision)
            && preg_match('/\A[a-f0-9]{64}\z/', $contentSha256), 422, 'scoped_draft_reference_invalid');
    }

    /** @return array{module:string,operation:string,revision:string,content_sha256:string} */
    public function freeze(): array
    {
        return ['module' => $this->module, 'operation' => $this->operation,
            'revision' => $this->revision, 'content_sha256' => $this->contentSha256];
    }

    /** @param array{module:string,operation:string,revision:string,content_sha256:string} $frozen */
    public static function restore(array $frozen): self
    {
        return new self($frozen['module'], $frozen['operation'], $frozen['revision'], $frozen['content_sha256']);
    }
}
