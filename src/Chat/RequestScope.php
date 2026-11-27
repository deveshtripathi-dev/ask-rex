<?php

namespace AskRex\Chat;

use AskRex\Engine\ScopeInterface;

/**
 * The asking user as the engine sees it in the brain: only the REX user id. Rights are not known here; the door checks
 * them on every tool call with REX's own Scope.
 */
class RequestScope implements ScopeInterface
{
    private int $userId;

    public function __construct(int $userId)
    {
        $this->userId = $userId;
    }

    public function userId(): int
    {
        return $this->userId;
    }

    public function user(): array
    {
        return ['id' => $this->userId];
    }

    public function hasRight(string $right): bool
    {
        return false;
    }
}
