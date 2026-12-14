<?php

namespace App\Infrastructure\AI;

/** Tracks the final text of a single assistant message independently of usage. */
final class ResponsesTextDelivery
{
    private ?string $item = null;

    private ?int $index = null;

    private string $text = '';

    private bool $valid = true;

    private bool $finalized = false;

    /** @var array<string, bool> */
    private array $searches = [];

    public function __construct(private bool $allowWebSearch = false) {}

    /** @param array<string, mixed> $event */
    public function observe(string $type, array $event): void
    {
        if (! $this->valid) {
            return;
        }

        if (str_starts_with($type, 'response.web_search_call.')) {
            $this->recordSearch($event['item_id'] ?? null, $type === 'response.web_search_call.completed');

            return;
        }

        if ($type === 'response.output_item.added' || $type === 'response.output_item.done') {
            $item = $event['item'] ?? [];
            if (($item['type'] ?? null) === 'web_search_call') {
                $this->recordSearch($item['id'] ?? null, $type === 'response.output_item.done' && ($item['status'] ?? null) === 'completed');

                return;
            }
            // Reasoning can finish after the assistant item. It contributes no visible text.
            if (($item['type'] ?? null) === 'reasoning' && ($this->index === null || ($event['output_index'] ?? null) !== $this->index)) {
                return;
            }
            $id = $item['id'] ?? null;
            $index = $event['output_index'] ?? null;
            if (($item['type'] ?? null) !== 'message' || ($item['role'] ?? null) !== 'assistant' || ! is_string($id) || $id === '' || ! is_int($index)) {
                $this->valid = false;

                return;
            }
            if ($type === 'response.output_item.added') {
                $this->valid = $this->item === null;
                $this->item = $id;
                $this->index = $index;

                return;
            }
            $content = $item['content'] ?? [];
            $this->valid = $id === $this->item && $index === $this->index
                && ($item['status'] ?? null) === 'completed' && is_array($content) && count($content) === 1
                && ($content[0]['type'] ?? null) === 'output_text' && ($content[0]['text'] ?? null) === $this->text;
            $this->finalized = $this->valid;

            return;
        }

        if (! in_array($type, ['response.output_text.delta', 'response.output_text.done', 'response.content_part.added', 'response.content_part.done'], true)) {
            if (str_starts_with($type, 'response.refusal.') || str_starts_with($type, 'response.function_call_arguments.')) {
                $this->valid = false;
            }

            return;
        }
        $this->valid = $this->item !== null && ($event['item_id'] ?? null) === $this->item
            && ($event['output_index'] ?? null) === $this->index && ($event['content_index'] ?? null) === 0;
        if ($type === 'response.output_text.delta' && $this->valid && ! $this->finalized && is_string($event['delta'] ?? null)) {
            $this->text .= $event['delta'];
        } elseif ($type === 'response.output_text.done') {
            $this->valid = $this->valid && ($event['text'] ?? null) === $this->text;
            $this->finalized = $this->valid;
        } elseif ($type === 'response.output_text.delta' || ($event['part']['type'] ?? null) !== 'output_text'
            || ($type === 'response.content_part.done' && ($event['part']['text'] ?? null) !== $this->text)) {
            $this->valid = false;
        }
    }

    private function recordSearch(mixed $id, bool $completed): void
    {
        if (! $this->allowWebSearch || ! is_string($id) || $id === '') {
            $this->valid = false;

            return;
        }
        $this->searches[$id] = $completed;
    }

    public function digest(): ?string
    {
        return $this->valid && $this->finalized && ! in_array(false, $this->searches, true)
            && trim($this->text) !== '' ? hash('sha256', $this->text) : null;
    }
}
