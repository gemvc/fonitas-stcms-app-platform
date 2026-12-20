<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

/** Immutable ticket conversation message. */
final readonly class TicketMessage
{
    public function __construct(
        public int $id,
        public int $ticketId,
        public int $authorId,
        public string $authorEmail,
        public string $authorRole,
        public string $body,
        public string $createdAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function forView(): array
    {
        return [
            'id' => $this->id,
            'ticket_id' => $this->ticketId,
            'author_id' => $this->authorId,
            'author_email' => $this->authorEmail,
            'author_role' => $this->authorRole,
            'body' => $this->body,
            'created_at' => $this->createdAt,
        ];
    }
}
