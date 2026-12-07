<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Calcul de la page à afficher (pagination côté serveur : LIMIT / OFFSET).
 */
final class Pagination
{
    /**
     * @param mixed $requested Valeur de ?page=… (absente, invalide ou trop grande : on corrige)
     *
     * @return array{page: int, totalPages: int, offset: int}
     */
    public static function resolve($requested, int $total, int $perPage): array
    {
        $page = filter_var($requested, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1) {
            $page = 1;
        }

        $totalPages = max(1, (int) ceil($total / $perPage));

        // Page trop grande : on affiche la dernière page.
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        return ['page' => $page, 'totalPages' => $totalPages, 'offset' => ($page - 1) * $perPage];
    }
}
