<?php

declare(strict_types=1);

namespace App\Middleware;

/**
 * Pages réservées au gestionnaire et à l'administrateur.
 */
final class ManagerMiddleware extends RoleGuard
{
    /**
     * @return string[]
     */
    protected function allowedRoles(): array
    {
        return [self::ROLE_MANAGER, self::ROLE_ADMIN];
    }
}