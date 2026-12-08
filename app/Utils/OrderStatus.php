<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Statuts d'une commande et changements permis entre eux.
 *
 *   brouillon ──► validée ──► livrée
 *       │            │
 *       └──► annulée ◄┘
 *
 * « livrée » et « annulée » sont des états finaux : on ne revient jamais en arrière.
 * Seul un brouillon peut être modifié (lignes) ; les autres commandes sont figées.
 * La base de données refuse aussi toute autre valeur (CHECK dans schema.sql).
 */
final class OrderStatus
{
    public const DRAFT = 'brouillon';
    public const VALIDATED = 'validee';
    public const DELIVERED = 'livree';
    public const CANCELLED = 'annulee';

    private const LABELS = [
        self::DRAFT => 'Brouillon',
        self::VALIDATED => 'Validée',
        self::DELIVERED => 'Livrée',
        self::CANCELLED => 'Annulée',
    ];

    /** Texte du bouton qui amène une commande à ce statut. */
    private const ACTIONS = [
        self::VALIDATED => 'Valider la commande',
        self::DELIVERED => 'Marquer comme livrée',
        self::CANCELLED => 'Annuler la commande',
    ];

    /** Pour chaque statut, les statuts vers lesquels on peut passer. */
    private const TRANSITIONS = [
        self::DRAFT => [self::VALIDATED, self::CANCELLED],
        self::VALIDATED => [self::DELIVERED, self::CANCELLED],
        self::DELIVERED => [],
        self::CANCELLED => [],
    ];

    /**
     * Tous les statuts, dans l'ordre du parcours d'une commande.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_keys(self::LABELS);
    }

    /**
     * @param mixed $status
     */
    public static function isKnown($status): bool
    {
        return is_string($status) && isset(self::LABELS[$status]);
    }

    /**
     * Texte lisible d'un statut (« validee » devient « Validée »). Vide si le statut est inconnu.
     *
     * @param mixed $status
     */
    public static function label($status): string
    {
        return self::isKnown($status) ? self::LABELS[$status] : '';
    }

    /**
     * Texte du bouton qui amène une commande à ce statut (« Valider la commande »). Vide s'il n'y a pas de bouton.
     *
     * @param mixed $status
     */
    public static function actionLabel($status): string
    {
        return is_string($status) && isset(self::ACTIONS[$status]) ? self::ACTIONS[$status] : '';
    }

    /**
     * Les lignes d'une commande ne se modifient que tant qu'elle est un brouillon.
     *
     * @param mixed $status
     */
    public static function isEditable($status): bool
    {
        return $status === self::DRAFT;
    }

    /**
     * Les statuts vers lesquels une commande peut passer (liste vide pour un statut final ou inconnu).
     *
     * @param mixed $from
     *
     * @return list<string>
     */
    public static function next($from): array
    {
        return self::isKnown($from) ? self::TRANSITIONS[$from] : [];
    }

    /**
     * @param mixed $from
     * @param mixed $to
     */
    public static function canChange($from, $to): bool
    {
        return is_string($to) && in_array($to, self::next($from), true);
    }
}
