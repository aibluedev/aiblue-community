<?php

namespace App\Infrastructure\AI;

use Closure;

/** Coalesce transport fragments into bounded durable UI events. */
final class DeltaBuffer
{
    private string $text = '';

    private float $flushedAt;

    /** @param Closure(string, array<string, mixed>): void $emit */
    public function __construct(private Closure $emit)
    {
        $this->flushedAt = microtime(true);
    }

    public function push(string $text): void
    {
        $this->text .= $text;
        if (strlen($this->text) >= 256 || microtime(true) - $this->flushedAt >= 0.1) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->text !== '') {
            ($this->emit)('message.delta', ['text' => $this->text]);
            $this->text = '';
            $this->flushedAt = microtime(true);
        }
    }
}
