<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use InvalidArgumentException;

/**
 * Une demande de réinitialisation de mot de passe : une ligne de la table `password_resets`.
 *
 * La table ne contient jamais le jeton lui-même, seulement son empreinte (`token_hash`, voir App\Utils\SecureToken).
 * Le modèle ne génère rien et n'envoie rien : le contrôleur fabrique le jeton, le modèle écrit et lit les lignes.
 *
 * Règles de la table :
 *  - une demande vit LIFETIME_SECONDS (1 heure) : après `expires_at`, le lien ne marche plus ;
 *  - une même personne ne peut pas faire plus de MAX_REQUESTS demandes par période de LIFETIME_SECONDS ;
 *  - un formulaire ne peut écrire que les colonnes de FIELDS : jamais `id`, `used_at` ni `created_at`.
 *
 * Un objet sert pour une seule opération : chaque méthode travaille sur un objet neuf.
 *
 * @property int         $id
 * @property int         $user_id    le compte concerné (table `users`)
 * @property string      $token_hash empreinte SHA-256 du jeton (64 caractères hexadécimaux)
 * @property string      $expires_at fin de validité, ISO 8601 en UTC (« 2026-12-07T10:15:00Z »)
 * @property string|null $used_at    date d'utilisation du lien, vide tant qu'il n'a pas servi
 * @property string      $created_at date de la demande, ISO 8601 en UTC
 */
class PasswordReset extends ActiveRecord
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

    /**
     * Enregistre une demande (l'empreinte du jeton et sa date de fin).
     *
     * @param array<string, mixed> $data
     *
     * @return int le numéro de la nouvelle demande
     *
     * @throws InvalidArgumentException si $data ne contient aucune colonne permise
     */
    public function add(array $data): int
    {
        $values = array_intersect_key($data, array_flip(self::FIELDS));
        if ($values === []) {
            throw new InvalidArgumentException('Aucune colonne permise : une demande ne peut pas être ajoutée sans valeur.');
        }

        $reset = $this->fresh();
        $reset->copyFrom($values);
        $reset->insert();

        return (int) $reset->id;
    }

    /**
     * Nombre de demandes faites par ce compte à partir de la date $since (ISO 8601 UTC), qu'elles aient servi ou non.
     */
    public function countSince(int $userId, string $since): int
    {
        return $this->fresh()->eq('user_id', $userId)->ge('created_at', $since)->count();
    }

    /**
     * Un objet neuf, sur la même connexion : une condition ou une valeur d'une opération ne traîne pas dans la suivante.
     */
    private function fresh(): self
    {
        return new self($this->getDatabaseConnection());
    }
}
