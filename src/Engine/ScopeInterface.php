<?php

namespace AskRex\Engine;

/**
 * Who asks Ask REX and what they may do. The backoffice builds it from the backoffice login
 * (REX\Backoffice\Helper\Assistant\Scope); the field app from the app token's user.
 */
interface ScopeInterface
{
    public function userId(): int;

    /** @return array<string, mixed> the user's row (id, name, language, user_role_id, ...) */
    public function user(): array;

    public function hasRight(string $right): bool;
}
