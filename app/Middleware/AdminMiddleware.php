<?php

declare(strict_types=1);

namespace App\Middleware;

/**
 * Pages réservées à l'administrateur.
 */
final class AdminMiddleware extends RoleGuard
{
    /**
     * @return string[]
     */
    protected function allowedRoles(): array
    {
        return [self::ROLE_ADMIN];
    }
}