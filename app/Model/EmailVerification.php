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

    /**
     * La nouvelle adresse que la personne a demandée et qui attend sa confirmation : la plus récente adresse, différente de celle du compte,
     * dont le lien n'est ni utilisé ni expiré. Rien (null) s'il n'y en a pas.
     */
    public function pendingAddress(int $userId, string $currentEmail, string $now): ?string
    {
        $row = $this->fresh()
            ->eq('user_id', $userId)
            ->isNull('used_at')
            ->gt('expires_at', $now)
            ->ne('email', strtolower($currentEmail))
            ->orderByColumn('id', 'DESC')
            ->find();

        return $row->isHydrated() ? (string) $row->toArray()['email'] : null;
    }

    /**
     * Annule les liens non utilisés de ce compte pour CETTE adresse seulement (les doublons d'une même adresse).
     * Les liens pour une autre adresse (par exemple un changement d'adresse en attente) restent utilisables.
     *
     * @return int le nombre de liens annulés
     */
    public function invalidateUnusedFor(int $userId, string $email, string $now): int
    {
        return $this->fresh()->eq('user_id', $userId)->eq('email', strtolower($email))->isNull('used_at')->updateAll(['used_at' => $now]);
    }

    protected function fresh(): OneTimeToken
    {
        return new self($this->getDatabaseConnection());
    }
}
