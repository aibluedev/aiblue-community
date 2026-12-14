<?php

namespace App\Contracts;

/** Local WhatsApp IDs from an explicitly selected inbound message. */
final readonly class InboundMessageRevisionRef
{
    public const KIND = 'whatsapp_inbound_message_revision';

    public function __construct(
        public string $connectionId,
        public string $conversationId,
        public string $messageId,
        public int $messageRevision,
    ) {}

    /** @param array{connection_id: string, conversation_id: string, message_id: string, message_revision: int|numeric-string} $source */
    public static function fromArray(array $source): self
    {
        return new self(
            strtolower($source['connection_id']),
            strtolower($source['conversation_id']),
            strtolower($source['message_id']),
            (int) $source['message_revision'],
        );
    }

    /** @return array{kind: self::KIND, connection_id: string, conversation_id: string, message_id: string, message_revision: int} */
    public function toArray(): array
    {
        return [
            'kind' => self::KIND,
            'connection_id' => $this->connectionId,
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'message_revision' => $this->messageRevision,
        ];
    }
}
