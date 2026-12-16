<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Une demande de réinitialisation de mot de passe : une ligne de la table `password_resets`.
 * Les règles communes (jeton haché, un seul usage, colonnes permises) sont dans App\Model\OneTimeToken.
 *
 * Règles propres à cette table :
 *  - un lien vit LIFETIME_SECONDS (1 heure) ;
 *  - une même personne ne peut pas faire plus de MAX_REQUESTS demandes par période de LIFETIME_SECONDS.
 */
class PasswordReset extends OneTimeToken
{
    /** Les colonnes qu'on a le droit d'écrire à la création d'une demande. */
    public const FIELDS = ['user_id', 'token_hash', 'expires_at'];

    /** Durée de vie d'un lien, en secondes (1 heure). */
    public const LIFETIME_SECONDS = 3600;

    /** Nombre maximal de demandes par compte, sur une période de LIFETIME_SECONDS. */
    public const MAX_REQUESTS = 3;

    /**
     * @param mixed $databaseConnection SimplePdo (ou PDO)
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'password_resets');
    }

    protected function fresh(): OneTimeToken
    {
        return new self($this->getDatabaseConnection());
    }
}
