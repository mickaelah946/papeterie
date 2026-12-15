<?php

declare(strict_types=1);

namespace App\Utils;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Filtres de l'écran du journal : action (?action=), personne (?user=) et dates (?from=&to=).
 *
 * Le navigateur n'envoie que du texte. Chaque valeur est contrôlée ici avant d'être utilisée :
 *  - l'action doit être l'une des actions connues (AuditLog::ACTIONS), sinon elle est ignorée ;
 *  - la personne doit être un numéro (chiffres seulement), sinon elle est ignorée ;
 *  - les dates doivent être de vraies dates AAAA-MM-JJ (le 31 février est refusé), début avant fin ou égal.
 * Aucune valeur reçue n'est collée dans le SQL : le texte des conditions est écrit ici, les valeurs sont des paramètres liés.
 *
 * Un jour est celui du fuseau de l'application (APP_TIMEZONE), le même que celui des heures affichées à l'écran ;
 * la base garde l'heure UTC, les bornes du jour sont donc converties en UTC avant la comparaison.
 *
 * Deux dates fausses ou inversées ne bloquent pas la page : on affiche un message et la liste est montrée sans filtre de date.
 *
 * @phpstan-type Filter array{
 *     action: string,
 *     user: string,
 *     from: string,
 *     to: string,
 *     error: string|null,
 *     active: bool,
 *     where: list<string>,
 *     bindings: list<string|int>,
 *     params: array<string, string>
 * }
 */
final class AuditFilter
{
    public const ERROR_DATE = "Une date n'est pas valide (AAAA-MM-JJ). Le filtre par date n'est pas appliqué.";
    public const ERROR_ORDER = "La date de début doit être avant la date de fin. Le filtre par date n'est pas appliqué.";

    private const UTC_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param array<string, mixed> $query Les paramètres de l'adresse
     *
     * @return Filter
     *         `action`, `user`, `from`, `to` : ce qu'on remet dans les champs du formulaire ;
     *         `error` : message à afficher (dates refusées) ;
     *         `active` : au moins un filtre est appliqué ;
     *         `where`, `bindings` : conditions SQL (alias `a` pour audit_log) et leurs valeurs ;
     *         `params` : les filtres à garder dans les adresses (pagination)
     */
    public static function resolve(array $query): array
    {
        $action = isset($query['action']) && is_string($query['action']) && isset(AuditLog::ACTIONS[$query['action']])
            ? $query['action']
            : '';

        $user = '';
        if (isset($query['user']) && is_string($query['user']) && preg_match('/^\d{1,9}$/', $query['user']) === 1) {
            $user = (string) (int) $query['user'];
        }

        $fromRaw = self::text($query['from'] ?? null, 30);
        $toRaw = self::text($query['to'] ?? null, 30);
        $from = $fromRaw === '' ? null : self::parseDate($fromRaw);
        $to = $toRaw === '' ? null : self::parseDate($toRaw);

        $error = null;
        if (($fromRaw !== '' && $from === null) || ($toRaw !== '' && $to === null)) {
            $error = self::ERROR_DATE;
        } elseif ($from !== null && $to !== null && $from > $to) {
            $error = self::ERROR_ORDER;
        }

        $where = [];
        $bindings = [];
        $params = [];

        if ($action !== '') {
            $where[] = 'a.action = ?';
            $bindings[] = $action;
            $params['action'] = $action;
        }

        if ($user !== '') {
            $where[] = 'a.user_id = ?';
            $bindings[] = (int) $user;
            $params['user'] = $user;
        }

        // Dates refusées : aucune condition de date, et les champs gardent ce qui a été saisi pour qu'on voie quoi corriger.
        if ($error === null) {
            // Les dates sont stockées en texte ISO 8601 (« 2026-12-07T09:15:00Z ») : les bornes sont comparées comme du texte.
            if ($from !== null) {
                $where[] = 'a.created_at >= ?';
                $bindings[] = $from->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
                $params['from'] = $from->format('Y-m-d');
            }
            if ($to !== null) {
                $where[] = 'a.created_at <= ?';
                $bindings[] = $to->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'))->format(self::UTC_FORMAT);
                $params['to'] = $to->format('Y-m-d');
            }
        }

        return [
            'action' => $action,
            'user' => $user,
            'from' => $fromRaw,
            'to' => $toRaw,
            'error' => $error,
            'active' => $where !== [],
            'where' => $where,
            'bindings' => $bindings,
            'params' => $params,
        ];
    }

    /**
     * Un texte reçu, nettoyé et limité. Autre chose qu'un texte (par exemple ?from[]=x) donne un texte vide.
     *
     * @param mixed $value
     */
    private static function text($value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /**
     * Le début du jour demandé, dans le fuseau de l'application.
     */
    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone(date_default_timezone_get()));

        // Refuse aussi les dates impossibles que PHP « corrige » (2026-02-31 devient 2026-03-03).
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
