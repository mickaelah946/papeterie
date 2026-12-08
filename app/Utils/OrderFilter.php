<?php

declare(strict_types=1);

namespace App\Utils;

use DateTimeImmutable;

/**
 * Filtres de la liste des commandes : recherche (?q=), statut (?status=) et dates (?from=&to=).
 *
 * Le navigateur n'envoie que du texte. Chaque valeur est contrôlée ici avant d'être utilisée :
 *  - le statut doit être l'un des statuts connus (OrderStatus), sinon il est ignoré ;
 *  - les dates doivent être de vraies dates AAAA-MM-JJ (le 31 février est refusé), début avant fin ou égal ;
 *  - la recherche est limitée à 100 caractères, et % et _ saisis sont des caractères ordinaires.
 * Aucune valeur reçue n'est collée dans le SQL : le texte des conditions est écrit ici, les valeurs sont des paramètres liés.
 *
 * Deux dates fausses ou inversées ne bloquent pas la page : on affiche un message et la liste est montrée sans filtre de date.
 *
 * @phpstan-type Filter array{
 *     q: string,
 *     status: string,
 *     from: string,
 *     to: string,
 *     error: string|null,
 *     active: bool,
 *     where: list<string>,
 *     bindings: list<string|int>,
 *     params: array<string, string>
 * }
 */
final class OrderFilter
{
    /** Longueur maximale de la recherche. */
    public const SEARCH_MAX = 100;

    public const ERROR_DATE = "Une date n'est pas valide (AAAA-MM-JJ). Le filtre par date n'est pas appliqué.";
    public const ERROR_ORDER = "La date de début doit être avant la date de fin. Le filtre par date n'est pas appliqué.";

    /**
     * @param array<string, mixed> $query Les paramètres de l'adresse
     *
     * @return Filter
     *         `q`, `status`, `from`, `to` : ce qu'on remet dans les champs du formulaire ;
     *         `error` : message à afficher (dates refusées) ;
     *         `active` : au moins un filtre est appliqué ;
     *         `where`, `bindings` : conditions SQL (alias `o` pour orders, `c` pour customers) et leurs valeurs ;
     *         `params` : les filtres à garder dans les adresses (tri, pagination)
     */
    public static function resolve(array $query): array
    {
        $q = self::text($query['q'] ?? null, self::SEARCH_MAX);
        $status = isset($query['status']) && OrderStatus::isKnown($query['status']) ? (string) $query['status'] : '';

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

        if ($q !== '') {
            // Le nom du client contient le texte ; un numéro (« 12 » ou « #12 ») trouve aussi la commande n° 12.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if (preg_match('/^#?(\d{1,9})$/', $q, $number) === 1) {
                $where[] = "(c.name LIKE ? ESCAPE '\\' OR o.id = ?)";
                $bindings[] = $like;
                $bindings[] = (int) $number[1];
            } else {
                $where[] = "c.name LIKE ? ESCAPE '\\'";
                $bindings[] = $like;
            }
            $params['q'] = $q;
        }

        if ($status !== '') {
            $where[] = 'o.status = ?';
            $bindings[] = $status;
            $params['status'] = $status;
        }

        // Dates refusées : aucune condition de date, et les champs gardent ce qui a été saisi pour qu'on voie quoi corriger.
        if ($error === null) {
            // Les dates sont stockées en texte ISO 8601 (« 2026-12-07T09:15:00Z ») : les bornes sont comparées comme du texte.
            if ($from !== null) {
                $where[] = 'o.created_at >= ?';
                $bindings[] = $from->format('Y-m-d') . 'T00:00:00Z';
                $params['from'] = $from->format('Y-m-d');
            }
            if ($to !== null) {
                $where[] = 'o.created_at <= ?';
                $bindings[] = $to->format('Y-m-d') . 'T23:59:59Z';
                $params['to'] = $to->format('Y-m-d');
            }
        }

        return [
            'q' => $q,
            'status' => $status,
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
     * Un texte reçu, nettoyé et limité. Autre chose qu'un texte (par exemple ?q[]=x) donne un texte vide.
     *
     * @param mixed $value
     */
    private static function text($value, int $max): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        // Refuse aussi les dates impossibles que PHP « corrige » (2026-02-31 devient 2026-03-03).
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
