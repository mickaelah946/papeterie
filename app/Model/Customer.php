<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use InvalidArgumentException;

/**
 * Un client : une ligne de la table `customers`.
 *
 * Le modèle connaît les règles de la table, les contrôleurs n'écrivent plus ces requêtes :
 *  - un client « supprimé » garde sa ligne (suppression logique : `deleted_at` est rempli, pour garder l'historique des commandes) ;
 *    toutes les méthodes ci-dessous ignorent donc les clients supprimés ;
 *  - un formulaire ne peut écrire que les colonnes de FIELDS : jamais `id`, `created_at` ni `deleted_at`.
 *
 * Un objet sert pour une seule opération : chaque méthode travaille sur un objet neuf, il n'y a pas d'état à nettoyer.
 * Les listes avec recherche, tri et pagination restent des requêtes SQL du contrôleur (voir app/Model/AGENTS.md).
 *
 * @property int         $id
 * @property string      $name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string      $created_at date de création, ISO 8601 en UTC (« 2026-12-07T09:15:00Z »)
 * @property string|null $deleted_at date de suppression, vide tant que le client existe
 */
class Customer extends ActiveRecord
{
    /** Les colonnes qu'un formulaire a le droit d'écrire. */
    public const FIELDS = ['name', 'phone', 'email', 'address'];

    /**
     * @param mixed $databaseConnection SimplePdo (ou PDO)
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'customers');
    }

    /**
     * Le client n° $id s'il existe et n'est pas supprimé, sinon null.
     *
     * @return array<string, mixed>|null toutes les colonnes de la ligne
     */
    public function findActive(int $id): ?array
    {
        $customer = $this->fresh()->eq('id', $id)->isNull('deleted_at')->find();

        return $customer->isHydrated() ? $customer->toArray() : null;
    }

    /**
     * Ajoute un client. Seules les colonnes de FIELDS sont lues dans $data.
     *
     * @param array<string, mixed> $data
     *
     * @return int le numéro du nouveau client
     *
     * @throws InvalidArgumentException si $data ne contient aucune colonne permise
     */
    public function add(array $data): int
    {
        $values = $this->allowed($data);
        if ($values === []) {
            throw new InvalidArgumentException('Aucune colonne permise : un client ne peut pas être ajouté sans valeur.');
        }

        $customer = $this->fresh();
        $customer->copyFrom($values);
        $customer->insert();

        return (int) $customer->id;
    }

    /**
     * Modifie un client non supprimé. Seules les colonnes de FIELDS sont lues dans $data.
     *
     * @param array<string, mixed> $data
     *
     * @return int le nombre de lignes changées (0 si le client n'existe pas ou est supprimé)
     */
    public function change(int $id, array $data): int
    {
        $values = $this->allowed($data);
        if ($values === []) {
            return 0;
        }

        return $this->fresh()->eq('id', $id)->isNull('deleted_at')->updateAll($values);
    }

    /**
     * Suppression logique : remplit `deleted_at`. La ligne reste en base.
     *
     * @return int le nombre de lignes changées (0 si le client n'existe pas ou est déjà supprimé)
     */
    public function softDelete(int $id): int
    {
        return $this->fresh()->eq('id', $id)->isNull('deleted_at')->updateAll(['deleted_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    /**
     * Un objet neuf, sur la même connexion : une condition ou une valeur d'une opération ne traîne pas dans la suivante.
     */
    private function fresh(): self
    {
        return new self($this->getDatabaseConnection());
    }

    /**
     * Les valeurs reçues, limitées aux colonnes permises.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function allowed(array $data): array
    {
        return array_intersect_key($data, array_flip(self::FIELDS));
    }
}
