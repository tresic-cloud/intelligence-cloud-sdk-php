<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

/** An id to pass to another system in place of content. */
final class Reference
{
    public function __construct(
        /** "call" or "alert". */
        public readonly string $kind,
        public readonly string $id,
        /** The page in the app: <appUrl>/after-call-copilot/calls/<id> or <appUrl>/first-alert-copilot/alerts/<id>. */
        public readonly ?string $link = null,
    ) {
    }
}
