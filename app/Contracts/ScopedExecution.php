<?php

namespace App\Contracts;

/** Shared in-process contract for source-authorized, single-generation project executions. */
interface ScopedExecution
{
    public const VERSION = 1;

    public const SOURCE_TAG = 'ai.scoped-execution-sources';

    public const MAX_INPUT_BYTES = 256_000;

    /**
     * Reserve a complete envelope before submitting any stage. The mandatory verdict allocation
     * is exclusive to that stage. The CASTIA source has its own exact four-stage plan.
     * Supplied documents are final native Markdown revisions.
     *
     * @param  array<string,array{provider:string,model:string,reasoning?:string,output_tokens?:int}>  $stages
     * @param  list<array{document:string,revision:string}>  $documents
     * @return array<string,mixed>
     */
    public function reserve(string $workspace, string $project, ScopedExecutionReference $source, array $stages, array $documents = []): array;

    /** The source digest now identifies this stage's exact input. Duplicate submits return the same run. */
    public function submit(string $workspace, string $project, string $envelope, string $stage, ScopedExecutionReference $source, #[\SensitiveParameter] string $input): string;

    /** @return array<string,mixed> */
    public function result(string $workspace, string $project, string $envelope, string $stage): array;

    /** @return list<array{sequence:int,type:string,at:string}> */
    public function events(string $workspace, string $project, string $envelope, string $stage, int $after = 0): array;

    /** Cancel one stage or close the envelope and cancel all stages. */
    public function cancel(string $workspace, string $project, string $envelope, ?string $stage = null): void;
}
