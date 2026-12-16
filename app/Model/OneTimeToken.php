<?php

declare(strict_types=1);

namespace App\Model;

use App\Utils\SecureToken;
use flight\ActiveRecord;
use InvalidArgumentException;

/**
 * Ce que partagent les tables de « liens à usage unique » : `password_resets` (mot de passe oublié) et
 * `email_verifications` (vérification de l'adresse e-mail). Ces tables ont la même forme et les mêmes règles ;
 * elles ne diffèrent que par la durée de vie des liens (voir LIFETIME_SECONDS dans chaque classe fille).
 *
 * La table ne contient jamais le jeton lui-même, seulement son empreinte (`token_hash`, voir App\Utils\SecureToken).
 * Le modèle ne génère rien et n'envoie rien : le contrôleur fabrique le jeton, le modèle écrit et lit les lignes.
 *
 * Règles communes :
 *  - un lien vit LIFETIME_SECONDS : à partir de `expires_at`, il ne marche plus ;
 *  - un lien ne sert qu'une fois : `used_at` est écrit par un seul UPDATE conditionnel (voir consume()) ;
 *  - un formulaire ne peut écrire que les colonnes de FIELDS : jamais `id`, `used_at` ni `created_at`.
 *
 * Un objet sert pour une seule opération : chaque méthode travaille sur un objet neuf (voir fresh()).
 *
 * @property int         $id
 * @property int         $user_id    le compte concerné (table `users`)
 * @property string      $token_hash empreinte SHA-256 du jeton (64 caractères hexadécimaux)
 * @property string      $expires_at fin de validité, ISO 8601 en UTC (« 2026-12-07T10:15:00Z »)
 * @property string|null $used_at    date d'utilisation du lien, vide tant qu'il n'a pas servi
 * @property string      $created_at date de la demande, ISO 8601 en UTC
 */
abstract class OneTimeToken extends ActiveRecord
{
    /** Les colonnes qu'on a le droit d'écrire à la création (chaque classe fille donne la sienne). */
    public const FIELDS = [];

    /** Le lien peut servir. */
    public const STATE_USABLE = 'usable';

    /** Le lien est connu mais sa durée de vie est passée. */
    public const STATE_EXPIRED = 'expired';

    /** Le lien est connu mais a déjà servi (ou a été annulé par un événement plus récent). */
    public const STATE_USED = 'used';

    /** Le lien n'existe pas : texte inventé, jeton coupé, ancienne demande supprimée. */
    public const STATE_UNKNOWN = 'unknown';

    /**
     * Enregistre une demande (l'empreinte du jeton, sa date de fin, et les autres colonnes de FIELDS).
     *
     * @param array<string, mixed> $data
     *
     * @return int le numéro de la nouvelle demande
     *
     * @throws InvalidArgumentException si $data ne contient aucune colonne permise
     */
    public function add(array $data): int
    {
        $values = array_intersect_key($data, array_flip(static::FIELDS));
        if ($values === []) {
            throw new InvalidArgumentException('Aucune colonne permise : une demande ne peut pas être ajoutée sans valeur.');
        }

        $row = $this->fresh();
        $row->copyFrom($values);
        $row->insert();

        return (int) $row->id;
    }

    /**
     * Nombre de demandes faites par ce compte à partir de la date $since (ISO 8601 UTC), qu'elles aient servi ou non.
     */
    public function countSince(int $userId, string $since): int
    {
        return $this->fresh()->eq('user_id', $userId)->ge('created_at', $since)->count();
    }

    /**
     * Retrouve une demande à partir du jeton reçu dans le lien : la base ne contient que l'empreinte, on calcule donc
     * l'empreinte du jeton reçu et on la cherche.
     *
     * @return array<string, mixed>|null la ligne (id, user_id, expires_at, used_at…), ou null si le jeton est inconnu
     */
    public function findByToken(string $token): ?array
    {
        if (!SecureToken::looksValid($token)) {
            return null;
        }

        $row = $this->fresh()->eq('token_hash', SecureToken::hash($token))->find();

        return $row->isHydrated() ? $row->toArray() : null;
    }

    /**
     * L'état d'une demande à l'instant $now (ISO 8601 UTC). Ne lit rien dans la base.
     * Un lien déjà utilisé est « used » même s'il a aussi expiré : c'est la raison la plus utile à donner.
     * Une demande expire À `expires_at` : à la seconde exacte, elle ne sert plus.
     *
     * @param array<string, mixed>|null $row le résultat de findByToken()
     */
    public static function stateOf(?array $row, string $now): string
    {
        if ($row === null) {
            return self::STATE_UNKNOWN;
        }
        if ($row['used_at'] !== null) {
            return self::STATE_USED;
        }

        return (string) $row['expires_at'] > $now ? self::STATE_USABLE : self::STATE_EXPIRED;
    }

    /**
     * Marque le lien comme utilisé, à condition qu'il soit encore utilisable à l'instant $now.
     * C'est ce seul UPDATE qui garantit « un seul usage » : si deux personnes envoient le formulaire en même temps,
     * la base n'accepte qu'une seule des deux écritures, l'autre reçoit 0.
     *
     * @return int 1 si le lien vient d'être utilisé, 0 s'il avait déjà servi, expiré ou n'existe pas
     */
    public function consume(int $id, string $now): int
    {
        return $this->fresh()->eq('id', $id)->isNull('used_at')->gt('expires_at', $now)->updateAll(['used_at' => $now]);
    }

    /**
     * Annule tous les liens de ce compte qui n'ont pas encore servi (un événement, comme un nouveau mot de passe ou
     * une adresse vérifiée, rend les anciens liens inutiles). Les liens déjà utilisés gardent leur date.
     *
     * @return int le nombre de liens annulés
     */
    public function invalidateUnusedOf(int $userId, string $now): int
    {
        return $this->fresh()->eq('user_id', $userId)->isNull('used_at')->updateAll(['used_at' => $now]);
    }

    /**
     * Un objet neuf, sur la même connexion : une condition ou une valeur d'une opération ne traîne pas dans la suivante.
     * Chaque classe fille rend un objet de sa propre classe.
     */
    abstract protected function fresh(): self;
}
