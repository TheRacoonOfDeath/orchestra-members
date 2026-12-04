<?php

declare(strict_types=1);

namespace Orchestra\Members\Deletion;

use Orchestra\Members\Profile\Text;

/**
 * An organizer's request to delete an account, which an administrator confirms or rejects.
 */
final class DeletionRequest
{
    public const REASON_MAX_LENGTH = 500;

    public function __construct(
        /** Who asked for it; 0 once that account has been deleted */
        public readonly int $requestedBy,
        /** When (UTC, Y-m-d H:i:s) */
        public readonly string $requestedAt,
        /** Why, as plain text; "" if not given */
        public readonly string $reason = '',
    ) {
    }

    /**
     * The reason as entered in the form: plain text on one line, at most {@see REASON_MAX_LENGTH}
     * characters.
     */
    public static function cleanReason(string $reason): string
    {
        return \mb_substr(Text::singleLine($reason), 0, self::REASON_MAX_LENGTH);
    }

    public function withRequester(int $userId): self
    {
        return new self($userId, $this->requestedAt, $this->reason);
    }

    public function toJson(): string
    {
        return (string) \json_encode(
            ['requested_by' => $this->requestedBy, 'requested_at' => $this->requestedAt, 'reason' => $this->reason],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    public static function fromJson(string $json): ?self
    {
        $data = \json_decode($json, true);
        if (!\is_array($data) || !\is_string($data['requested_at'] ?? null)) {
            return null;
        }

        return new self(
            \is_int($data['requested_by'] ?? null) ? $data['requested_by'] : 0,
            $data['requested_at'],
            \is_string($data['reason'] ?? null) ? $data['reason'] : ''
        );
    }
}
