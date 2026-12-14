<?php

namespace App\Contracts;

use Illuminate\Http\UploadedFile;

/** V1 native Community boundary. A verified live TenantContext is mandatory. */
interface RecordingTranscription
{
    public const VERSION = 1;

    public function upload(string $w, string $project, UploadedFile $file, string $language, string $key): string;

    public function start(string $w, string $project, string $id): void;

    /** @return array<string,mixed> */
    public function view(string $w, string $project, string $id): array;

    public function cancel(string $w, string $project, string $id): void;

    /** @return array<string,mixed> */
    public function saveDocument(string $w, string $project, string $id, string $title): array;
}
