<?php

declare(strict_types=1);

namespace App\Middleware;

/**
 * Pages réservées aux personnes connectées (tous les rôles sauf le visiteur).
 */
final class LoggedInMiddleware extends RoleGuard
{
    /**
     * @return string[]
     */
    protected function allowedRoles(): array
    {
        return [self::ROLE_USER, self::ROLE_MANAGER, self::ROLE_ADMIN];
    }
}