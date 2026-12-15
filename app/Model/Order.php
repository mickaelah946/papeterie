<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use InvalidArgumentException;

/**
 * Une commande : une ligne de la table `orders`.
 *
 * Le modèle connaît les règles de la table, les contrôleurs n'écrivent plus ces requêtes :
 *  - un changement de statut part toujours de l'ancien statut : si quelqu'un a changé la commande entre-temps,
 *    rien n'est écrit (la méthode rend 0) ;
 *  - un formulaire ne peut écrire que les colonnes de FIELDS : jamais `id` ni `created_at`.
 *
 * Les lignes d'une commande (`order_lines`) et l'historique des statuts (`order_status_history`) ne sont pas encore
 * des modèles : le contrôleur les écrit lui-même, dans la même transaction que les méthodes ci-dessous.
 * La liste, ses filtres et ses totaux restent des requêtes SQL du contrôleur (voir app/Model/AGENTS.md).
 * Un objet sert pour une seule opération : chaque méthode travaille sur un objet neuf.
 *
 * @property int    $id
 * @property int    $customer_id le client (table `customers`)
 * @property int    $user_id     la personne qui a saisi la commande (table `users`)
 * @property string $status      « en_cours », « livree » ou « annulee » (voir App\Utils\OrderStatus)
 * @property string $created_at  date de création, ISO 8601 en UTC (« 2026-12-07T09:15:00Z »)
 *
 * @method self select(string $columns) Choisit les colonnes lues (texte écrit ici, jamais une valeur venue d'un formulaire).
 * @method self join(string $table, string $on, string $type = 'LEFT') Jointure avec une autre table.
 *
 * ActiveRecord déclare select() avec une syntaxe que PHPStan ne sait pas lire et oublie le 3e paramètre de join() : on les redéclare ici.
 */
class Order extends ActiveRecord
{
    /** Les colonnes qu'un formulaire a le droit d'écrire. */
    public const FIELDS = ['customer_id', 'user_id', 'status'];

    /**
     * @param mixed $databaseConnection SimplePdo (ou PDO)
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'orders');
    }

    /**
     * La commande n° $id avec le nom de son client et celui de la personne qui l'a saisie, sinon null.
     * `customer_deleted` vaut 1 si le client a été supprimé depuis (la commande reste visible).
     *
     * @return array{id: int, status: string, created_at: string, customer_id: int, user_id: int, customer_name: string, customer_deleted: int|string, user_name: string}|null
     */
    public function findWithDetails(int $id): ?array
    {
        // Les conditions s'écrivent sans préfixe de table : ActiveRecord les place sur « orders ».
        $order = $this->fresh()
            ->select('orders.id, orders.status, orders.created_at, orders.customer_id, orders.user_id, '
                . 'customers.name AS customer_name, (customers.deleted_at IS NOT NULL) AS customer_deleted, '
                . 'users.name AS user_name')
            ->join('customers', 'customers.id = orders.customer_id', 'INNER')
            ->join('users', 'users.id = orders.user_id', 'INNER')
            ->eq('id', $id)
            ->find();

        if (!$order->isHydrated()) {
            return null;
        }

        /** @var array{id: int, status: string, created_at: string, customer_id: int, user_id: int, customer_name: string, customer_deleted: int|string, user_name: string} $data */
        $data = $order->toArray();

        return $data;
    }

    /**
     * Le statut actuel de la commande n° $id, sinon null si elle n'existe pas.
     */
    public function statusOf(int $id): ?string
    {
        $order = $this->fresh()->select('status')->eq('id', $id)->find();

        return $order->isHydrated() ? (string) $order->toArray()['status'] : null;
    }

    /**
     * Ajoute une commande. Seules les colonnes de FIELDS sont lues dans $data ;
     * sans `status`, la base met « en_cours ». La date de création vient de la base.
     *
     * @param array<string, mixed> $data
     *
     * @return int le numéro de la nouvelle commande
     *
     * @throws InvalidArgumentException si $data ne contient aucune colonne permise
     */
    public function add(array $data): int
    {
        $values = array_intersect_key($data, array_flip(self::FIELDS));
        if ($values === []) {
            throw new InvalidArgumentException('Aucune colonne permise : une commande ne peut pas être ajoutée sans valeur.');
        }

        $order = $this->fresh();
        $order->copyFrom($values);
        $order->insert();

        return (int) $order->id;
    }

    /**
     * Fait passer la commande de l'ancien statut $from au nouveau statut $to.
     * L'ancien statut fait partie de la condition : si la commande a changé entre-temps, rien n'est écrit.
     * Le modèle n'applique pas les règles de OrderStatus (quel changement est permis) : c'est le rôle du contrôleur.
     *
     * @return int 1 si le statut a changé, 0 si la commande n'existe pas ou n'était plus à l'ancien statut
     */
    public function changeStatus(int $id, string $from, string $to): int
    {
        return $this->fresh()->eq('id', $id)->eq('status', $from)->updateAll(['status' => $to]);
    }

    /**
     * Vérifie que la commande a toujours le statut $status, en prenant le verrou d'écriture de la base.
     * À appeler au début d'une transaction qui modifie les lignes : si la commande vient d'être livrée ou
     * annulée par quelqu'un d'autre, le contrôleur n'écrit rien. Le statut lui-même ne change pas.
     */
    public function lockStatus(int $id, string $status): bool
    {
        return $this->changeStatus($id, $status, $status) > 0;
    }

    /**
     * Un objet neuf, sur la même connexion : une condition ou une valeur d'une opération ne traîne pas dans la suivante.
     */
    private function fresh(): self
    {
        return new self($this->getDatabaseConnection());
    }
}
