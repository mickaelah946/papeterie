<?php

declare(strict_types=1);

namespace App\Model;

/**
 * Un lien de vérification d'adresse e-mail : une ligne de la table `email_verifications`.
 * Les règles communes (jeton haché, un seul usage, colonnes permises) sont dans App\Model\OneTimeToken.
 *
 * Une ligne retient l'adresse à vérifier (`email`). À l'inscription, c'est l'adresse du compte. Lors d'un changement d'adresse,
 * c'est la nouvelle adresse : elle ne remplace l'ancienne dans `users` qu'à la confirmation.
 *
 * Règles propres à cette table :
 *  - un lien vit LIFETIME_SECONDS (24 heures) : on n'est pas pressé de confirmer son adresse ;
 *  - une même personne ne peut pas demander plus de MAX_REQUESTS liens par période de WINDOW_SECONDS (1 heure).
 *
 * @property string $email l'adresse que ce lien permet de vérifier
 */
class EmailVerification extends OneTimeToken
{
    /** Les colonnes qu'on a le droit d'écrire à la création d'une demande. */
    public const FIELDS = ['user_id', 'email', 'token_hash', 'expires_at'];

    /** Durée de vie d'un lien, en secondes (24 heures). */
    public const LIFETIME_SECONDS = 86400;

    /** Période sur laquelle on compte les demandes d'un compte, en secondes (1 heure). */
    public const WINDOW_SECONDS = 3600;

    /** Nombre maximal de demandes par compte, sur une période de WINDOW_SECONDS. */
    public const MAX_REQUESTS = 3;

    /**
     * @param mixed $databaseConnection SimplePdo (ou PDO)
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'email_verifications');
    }

    protected function fresh(): OneTimeToken
    {
        return new self($this->getDatabaseConnection());
    }
}
