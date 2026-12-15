<?php

declare(strict_types=1);

namespace App\Utils;

use flight\database\SimplePdo;
use InvalidArgumentException;

/**
 * Journal des actions sensibles (table audit_log) : qui a fait quoi, sur quoi, et quand.
 *
 * Les actions notées sont celles de ACTIONS : connexion échouée, changement de rôle, suppression logique,
 * suppression définitive. Une ligne du journal n'est jamais modifiée.
 *
 * Règle importante : le journal ne reçoit jamais de mot de passe, de jeton ni de contenu de formulaire.
 * Il n'accepte que des valeurs choisies par l'application : une action et une cible connues, des numéros,
 * et une courte phrase (detail) écrite par le code, pas recopiée d'un formulaire.
 *
 * Pour que l'action et sa ligne de journal réussissent ou échouent ensemble, l'appelant les place dans
 * la même transaction ($db->transaction(...)).
 */
class AuditLog
{
    public const LOGIN_FAILED = 'login_failed';
    public const ROLE_CHANGED = 'role_changed';
    public const DELETE_SOFT = 'delete_soft';
    public const DELETE_HARD = 'delete_hard';

    /**
     * Actions du journal, avec le texte affiché à l'écran. Même liste que la contrainte CHECK de audit_log.
     */
    public const ACTIONS = [
        self::LOGIN_FAILED => 'Connexion échouée',
        self::ROLE_CHANGED => 'Changement de rôle',
        self::DELETE_SOFT => 'Suppression (logique)',
        self::DELETE_HARD => 'Suppression définitive',
    ];

    public const TARGET_USER = 'user';
    public const TARGET_CUSTOMER = 'customer';
    public const TARGET_PRODUCT = 'product';
    public const TARGET_ORDER = 'order';

    /**
     * Éléments que le journal peut désigner, avec le texte affiché à l'écran. Même liste que la contrainte CHECK.
     */
    public const TARGETS = [
        self::TARGET_USER => 'Compte',
        self::TARGET_CUSTOMER => 'Client',
        self::TARGET_PRODUCT => 'Produit',
        self::TARGET_ORDER => 'Commande',
    ];

    /** Longueur maximale de la phrase de détail (le reste est coupé). */
    public const DETAIL_MAX = 200;

    /** @var SimplePdo */
    private $db;

    public function __construct(SimplePdo $db)
    {
        $this->db = $db;
    }

    /**
     * Ajoute une ligne au journal.
     *
     * @param string      $action     une des clés de ACTIONS
     * @param int|null    $userId     la personne connectée qui agit, ou null si personne n'est connecté
     * @param string|null $targetType une des clés de TARGETS, ou null
     * @param int|null    $targetId   le numéro de l'élément touché, ou null
     * @param string      $detail     courte phrase écrite par l'application (jamais de mot de passe ni de jeton)
     *
     * @throws InvalidArgumentException si l'action ou la cible est inconnue
     */
    public function record(
        string $action,
        ?int $userId,
        ?string $targetType = null,
        ?int $targetId = null,
        string $detail = ''
    ): void {
        if (!isset(self::ACTIONS[$action])) {
            throw new InvalidArgumentException('Action inconnue pour le journal : ' . $action);
        }
        if ($targetType !== null && !isset(self::TARGETS[$targetType])) {
            throw new InvalidArgumentException('Cible inconnue pour le journal : ' . $targetType);
        }

        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'detail' => $detail === '' ? null : mb_substr($detail, 0, self::DETAIL_MAX),
        ]);
    }
}
