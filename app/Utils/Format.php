<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Mise en forme des valeurs affichées : montants, dates, statuts.
 * Branchée sur Twig sous forme de filtres (voir services.php) : {{ total|ar }}, {{ date|date_fr }}.
 */
final class Format
{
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
     * Date et heure ISO 8601 en UTC (« 2026-12-07T09:15:00Z ») en « 07/12/2026 12:15 », à l'heure de l'application
     * (réglage APP_TIMEZONE, UTC par défaut). Vide si le format n'est pas reconnu.
     *
     * @param mixed $value
     */
    public static function dateTimeFr($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $utc = new \DateTimeZone('UTC');
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, $utc);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return '';
        }

        return $date->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('d/m/Y H:i');
    }

    /**
     * Statut de commande de la base (« livree ») en texte lisible (« Livrée »). La liste des statuts est dans OrderStatus.
     *
     * @param mixed $value
     */
    public static function statusLabel($value): string
    {
        return OrderStatus::label($value);
    }
}
