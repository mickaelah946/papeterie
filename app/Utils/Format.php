<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Mise en forme des valeurs affichées : montants, dates, statuts.
 * Branchée sur Twig sous forme de filtres (voir services.php) : {{ total|ar }}, {{ date|date_fr }}.
 */
final class Format
{
    private const STATUS_LABELS = [
        'en_cours' => 'En cours',
        'livree' => 'Livrée',
        'annulee' => 'Annulée',
    ];

    /**
     * Montant entier avec un espace insécable entre les milliers : 131000 devient « 131 000 ».
     * Les prix sont des nombres entiers (ariary), sans décimales.
     *
     * @param mixed $value
     */
    public static function money($value): string
    {
        $number = is_numeric($value) ? (int) $value : 0;

        return number_format($number, 0, ',', "\u{00A0}");
    }

    /**
     * Date ISO 8601 (« 2026-12-07T09:15:00Z » ou « 2026-12-07 ») en « 07/12/2026 ». Vide si le format n'est pas reconnu.
     *
     * @param mixed $value
     */
    public static function dateFr($value): string
    {
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $m) !== 1) {
            return '';
        }

        return $m[3] . '/' . $m[2] . '/' . $m[1];
    }

    /**
     * Statut de commande de la base (« en_cours ») en texte lisible (« En cours »).
     *
     * @param mixed $value
     */
    public static function statusLabel($value): string
    {
        return is_string($value) && isset(self::STATUS_LABELS[$value]) ? self::STATUS_LABELS[$value] : '';
    }
}
