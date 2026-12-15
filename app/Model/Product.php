<?php

declare(strict_types=1);

namespace App\Model;

use flight\ActiveRecord;
use InvalidArgumentException;

/**
 * Un produit : une ligne de la table `products`.
 *
 * Le modèle connaît les règles de la table, les contrôleurs n'écrivent plus ces requêtes :
 *  - un produit « supprimé » garde sa ligne (`deleted_at` rempli) : toutes les méthodes ci-dessous l'ignorent ;
 *  - un formulaire ne peut écrire que les colonnes de FIELDS : jamais `id`, `created_at` ni `deleted_at`.
 *
 * Un objet sert pour une seule opération : chaque méthode travaille sur un objet neuf, il n'y a pas d'état à nettoyer.
 * Le catalogue (liste triée, filtrée par catégorie) reste une requête SQL du contrôleur (voir app/Model/AGENTS.md).
 *
 * @property int         $id
 * @property int         $category_id la catégorie (table `categories`)
 * @property string      $name
 * @property int         $price       en Ar, nombre entier, jamais négatif
 * @property int         $stock       nombre entier, jamais négatif (0 = rupture)
 * @property string      $created_at  date de création, ISO 8601 en UTC (« 2026-12-07T09:15:00Z »)
 * @property string|null $deleted_at  date de suppression, vide tant que le produit existe
 *
 * @method self select(string $columns) Choisit les colonnes lues (texte écrit ici, jamais une valeur venue d'un formulaire).
 * @method self join(string $table, string $on, string $type = 'LEFT') Jointure avec une autre table.
 *
 * ActiveRecord déclare select() avec une syntaxe que PHPStan ne sait pas lire et oublie le 3e paramètre de join() : on les redéclare ici.
 */
class Product extends ActiveRecord
{
    /** Les colonnes qu'un formulaire a le droit d'écrire. */
    public const FIELDS = ['category_id', 'name', 'price', 'stock'];

    /**
     * @param mixed $databaseConnection SimplePdo (ou PDO)
     */
    public function __construct($databaseConnection)
    {
        parent::__construct($databaseConnection, 'products');
    }

    /**
     * Le produit n° $id s'il existe et n'est pas supprimé, sinon null.
     *
     * @return array<string, mixed>|null toutes les colonnes de la ligne
     */
    public function findActive(int $id): ?array
    {
        $product = $this->fresh()->eq('id', $id)->isNull('deleted_at')->find();

        return $product->isHydrated() ? $product->toArray() : null;
    }

    /**
     * Le produit n° $id avec le nom de sa catégorie (page du produit), sinon null.
     *
     * @return array{id: int, name: string, price: int, stock: int, created_at: string, category_id: int, category: string}|null
     */
    public function findWithCategory(int $id): ?array
    {
        // Les conditions s'écrivent sans préfixe de table : ActiveRecord les place sur « products ».
        $product = $this->fresh()
            ->select('products.id, products.name, products.price, products.stock, products.created_at, products.category_id, categories.name AS category')
            ->join('categories', 'categories.id = products.category_id', 'INNER')
            ->eq('id', $id)
            ->isNull('deleted_at')
            ->find();

        if (!$product->isHydrated()) {
            return null;
        }

        /** @var array{id: int, name: string, price: int, stock: int, created_at: string, category_id: int, category: string} $data */
        $data = $product->toArray();

        return $data;
    }

    /**
     * Ajoute un produit. Seules les colonnes de FIELDS sont lues dans $data.
     *
     * @param array<string, mixed> $data
     *
     * @return int le numéro du nouveau produit
     *
     * @throws InvalidArgumentException si $data ne contient aucune colonne permise
     */
    public function add(array $data): int
    {
        $values = $this->allowed($data);
        if ($values === []) {
            throw new InvalidArgumentException('Aucune colonne permise : un produit ne peut pas être ajouté sans valeur.');
        }

        $product = $this->fresh();
        $product->copyFrom($values);
        $product->insert();

        return (int) $product->id;
    }

    /**
     * Modifie un produit non supprimé. Seules les colonnes de FIELDS sont lues dans $data.
     *
     * @param array<string, mixed> $data
     *
     * @return int le nombre de lignes changées (0 si le produit n'existe pas ou est supprimé)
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
