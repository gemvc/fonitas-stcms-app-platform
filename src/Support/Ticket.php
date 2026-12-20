<?php

declare(strict_types=1);

namespace Fonitas\Platform\Support;

use Fonitas\Platform\FonitasIntegration\Identifiers;

/** Immutable support ticket summary with strict input validation. */
final readonly class Ticket
{
    public const STATUSES = ['open', 'answered', 'closed'];
    public const PRIORITIES = ['low', 'normal', 'high'];

    public function __construct(
        public int $id,
        public int $customerId,
        public string $customerEmail,
        public ?int $assignedTo,
        public ?string $assignedEmail,
        public ?string $applicationId,
        public string $subject,
        public string $priority,
        public string $status,
        public string $language,
        public string $lastMessageAt,
        public ?string $firstResponseAt,
        public ?string $closedAt,
        public string $createdAt,
        public int $messageCount = 0,
    ) {
    }

    /** @return array<string, mixed> */
    public function forView(): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customerId,
            'customer_email' => $this->customerEmail,
            'assigned_to' => $this->assignedTo,
            'assigned_email' => $this->assignedEmail,
            'application_id' => $this->applicationId,
            'subject' => $this->subject,
            'priority' => $this->priority,
            'status' => $this->status,
            'language' => $this->language,
            'last_message_at' => $this->lastMessageAt,
            'first_response_at' => $this->firstResponseAt,
            'closed_at' => $this->closedAt,
            'created_at' => $this->createdAt,
            'message_count' => $this->messageCount,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{subject: string, priority: string, application_id: ?string, message: string}|null
     */
    public static function validateCreate(array $input): ?array
    {
        $subject = self::cleanLine($input['subject'] ?? null, 3, 160);
        $priority = is_string($input['priority'] ?? null) ? trim($input['priority']) : 'normal';
        $message = self::cleanBody($input['message'] ?? null, 5, 4000);
        $rawApp = is_string($input['application_id'] ?? null) ? trim($input['application_id']) : '';
        $appId = $rawApp === '' ? null : (Identifiers::uuid($rawApp) ? $rawApp : false);

        if ($subject === null || !in_array($priority, self::PRIORITIES, true)
            || $message === null || $appId === false) {
            return null;
        }
        return [
            'subject' => $subject,
            'priority' => $priority,
            'application_id' => $appId,
            'message' => $message,
        ];
    }

    public static function validateReply(mixed $body): ?string
    {
        return self::cleanBody($body, 2, 4000);
    }

    public static function validateStatus(mixed $status): ?string
    {
        return is_string($status) && in_array($status, self::STATUSES, true) ? $status : null;
    }

    private static function cleanLine(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        if (preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return null;
        }
        $len = strlen($trimmed);
        return ($len >= $min && $len <= $max) ? $trimmed : null;
    }

    private static function cleanBody(mixed $value, int $min, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($value));
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $normalized)) {
            return null;
        }
        $len = strlen($normalized);
        return ($len >= $min && $len <= $max) ? $normalized : null;
    }
}
