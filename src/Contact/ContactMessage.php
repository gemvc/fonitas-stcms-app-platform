<?php

declare(strict_types=1);

namespace Fonitas\Platform\Contact;

use Fonitas\Platform\Identity\Credentials;

/** Immutable public contact submission with strict anti-spam and field validation. */
final readonly class ContactMessage
{
    public const STATUSES = ['new', 'read', 'archived'];

    public function __construct(
        public int $id,
        public string $senderName,
        public string $senderEmail,
        public string $subject,
        public string $message,
        public string $language,
        public string $status,
        public string $createdAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function forView(): array
    {
        return [
            'id' => $this->id,
            'sender_name' => $this->senderName,
            'sender_email' => $this->senderEmail,
            'subject' => $this->subject,
            'message' => $this->message,
            'language' => $this->language,
            'status' => $this->status,
            'created_at' => $this->createdAt,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{sender_name: string, sender_email: string, subject: string, message: string}|null
     */
    public static function validateInput(array $input): ?array
    {
        $name = self::cleanLine($input['sender_name'] ?? null, 2, 100);
        $email = Credentials::email($input['sender_email'] ?? null);
        $subject = self::cleanLine($input['subject'] ?? null, 3, 160);
        $message = self::cleanBody($input['message'] ?? null, 10, 4000);

        if ($name === null || $email === null || $subject === null || $message === null) {
            return null;
        }
        return [
            'sender_name' => $name,
            'sender_email' => $email,
            'subject' => $subject,
            'message' => $message,
        ];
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
