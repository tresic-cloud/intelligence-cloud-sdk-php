<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * The person a personal webhook belongs to (`recipient` in a First Alert or After Call event). A
 * location webhook's events carry none.
 */
final class EventRecipient
{
    public function __construct(public readonly string $userId)
    {
    }

    /**
     * The recipient of a decoded body, or null when it has none or its `user_id` is not an id of
     * letters, digits, '-' and '_' (at most 128 characters).
     *
     * @internal
     * @param array<string,mixed> $body
     */
    public static function of(array $body): ?self
    {
        $r = $body['recipient'] ?? null;
        $id = is_array($r) ? ($r['user_id'] ?? null) : null;
        return is_string($id) && \IntelligenceCloud\Internal\Ids::isPlain($id) ? new self($id) : null;
    }

    /**
     * The `content` marker of a decoded body: the string sent (`restricted`), or `full` when it is
     * absent, empty or not a string.
     *
     * @internal
     * @param array<string,mixed> $body
     */
    public static function contentOf(array $body): string
    {
        $c = $body['content'] ?? null;
        return is_string($c) && $c !== '' ? $c : FirstAlertEvent::CONTENT_FULL;
    }
}
