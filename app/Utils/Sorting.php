<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Tri d'une liste par colonne, côté serveur (adresse : ?sort=nom_de_colonne&dir=asc).
 *
 * Le navigateur n'envoie qu'une clé (« name », « total »…). Cette clé est cherchée dans la liste des colonnes
 * autorisées, écrite par nous : le texte reçu n'entre jamais dans la requête SQL. Une clé ou un sens inconnu
 * est ignoré et le tri par défaut s'applique (pas d'erreur).
 *
 * Une colonne se décrit ainsi :
 *   'label'      texte de l'en-tête de colonne
 *   'sql'        expression SQL triée (ex. « name COLLATE NOCASE »)
 *   'empty_last' (facultatif) colonne à tester : les valeurs vides (NULL ou '') passent toujours en dernier
 *   'unique'     (facultatif) true si deux lignes n'ont jamais la même valeur : le départage est alors inutile
 *
 * @phpstan-type Column array{label: string, sql: string, empty_last?: string, unique?: bool}
 */
final class Sorting
{
    public const ASC = 'asc';
    public const DESC = 'desc';

    /**
     * @param mixed $requestedSort Valeur brute de ?sort=
     * @param mixed $requestedDir  Valeur brute de ?dir=
     * @param array<string, Column> $columns Colonnes autorisées
     * @param string $tieBreaker ORDER BY de départage, écrit par nous : l'ordre reste stable d'une page à l'autre
     *
     * @return array{sort: string, dir: string, orderBy: string, params: array<string, string>}
     *         `orderBy` : le texte à placer après « ORDER BY » ;
     *         `params` : le tri à garder dans les adresses (vide quand c'est le tri par défaut)
     */
    public static function resolve($requestedSort, $requestedDir, array $columns, string $defaultSort, string $defaultDir, string $tieBreaker): array
    {
        $sort = is_string($requestedSort) && isset($columns[$requestedSort]) ? $requestedSort : $defaultSort;

        // Sans sens valide : le sens par défaut pour la colonne par défaut, croissant pour les autres.
        $dir = $sort === $defaultSort ? $defaultDir : self::ASC;
        if (is_string($requestedDir)) {
            $wanted = strtolower($requestedDir);
            if ($wanted === self::ASC || $wanted === self::DESC) {
                $dir = $wanted;
            }
        }

        $column = $columns[$sort];
        $parts = [];
        if (isset($column['empty_last'])) {
            $empty = $column['empty_last'];
            $parts[] = '(' . $empty . ' IS NULL OR ' . $empty . " = '') ASC";
        }
        $parts[] = $column['sql'] . ' ' . strtoupper($dir);
        if (empty($column['unique'])) {
            $parts[] = $tieBreaker;
        }

        return [
            'sort' => $sort,
            'dir' => $dir,
            'orderBy' => implode(', ', $parts),
            'params' => self::params($sort, $dir, $defaultSort, $defaultDir),
        ];
    }

    /**
     * Le tri à écrire dans une adresse : rien tant qu'on reste sur le tri par défaut.
     *
     * @return array<string, string>
     */
    public static function params(string $sort, string $dir, string $defaultSort, string $defaultDir): array
    {
        if ($sort === $defaultSort && $dir === $defaultDir) {
            return [];
        }

        return ['sort' => $sort, 'dir' => $dir];
    }

    /**
     * Les en-têtes cliquables d'un tableau. Un clic sur la colonne triée inverse le sens ;
     * un clic sur une autre colonne la trie par ordre croissant. Le numéro de page n'est pas gardé (retour à la page 1).
     *
     * @param array<string, Column> $columns
     * @param array<string, string> $keep Paramètres à garder dans les liens (recherche, filtre), sans tri ni page
     *
     * @return array<string, array{label: string, query: string, active: bool, dir: string, next: string, aria: string}>
     *         `query` : la partie de l'adresse après « ? » ;
     *         `aria` : valeur de l'attribut aria-sort de l'en-tête (ascending, descending ou none)
     */
    public static function headers(array $columns, string $sort, string $dir, array $keep): array
    {
        $headers = [];
        foreach ($columns as $key => $column) {
            $key = (string) $key;
            $active = $key === $sort;
            $next = $active && $dir === self::ASC ? self::DESC : self::ASC;
            $headers[$key] = [
                'label' => $column['label'],
                'query' => http_build_query($keep + ['sort' => $key, 'dir' => $next]),
                'active' => $active,
                'dir' => $active ? $dir : '',
                'next' => $next,
                'aria' => !$active ? 'none' : ($dir === self::ASC ? 'ascending' : 'descending'),
            ];
        }

        return $headers;
    }
}
