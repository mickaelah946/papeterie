<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;

/**
 * Catalogue des produits : visible par tout le monde (visiteurs compris).
 */
class ProductController
{
    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        // Les produits supprimés (deleted_at rempli) ne sont ni listés ni comptés.
        $categories = $this->db->fetchAll(
            'SELECT c.id, c.name, COUNT(p.id) AS total
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id AND p.deleted_at IS NULL
             GROUP BY c.id, c.name
             ORDER BY c.name'
        );

        $total = 0;
        $known = [];
        foreach ($categories as $category) {
            $total += (int) $category['total'];
            $known[(int) $category['id']] = true;
        }

        // Catégorie demandée (?category=2) : un identifiant inconnu ou invalide est ignoré (tous les produits).
        $query = $this->app->request()->query->getData();
        $selected = filter_var($query['category'] ?? null, FILTER_VALIDATE_INT);
        $selected = is_int($selected) && isset($known[$selected]) ? $selected : null;

        $sql = 'SELECT p.id, p.name, p.price, c.name AS category
                FROM products p
                JOIN categories c ON c.id = p.category_id
                WHERE p.deleted_at IS NULL';
        $params = [];
        if ($selected !== null) {
            $sql .= ' AND p.category_id = ?';
            $params[] = $selected;
        }
        $sql .= ' ORDER BY c.name, p.name';

        $this->app->render('products/index', [
            'categories' => $categories,
            'products' => $this->db->fetchAll($sql, $params),
            'selected' => $selected,
            'total' => $total,
        ]);
    }

    /**
     * Détail d'un produit : catégorie, prix et stock.
     *
     * @param int|string $id
     */
    public function show($id): void
    {
        // L'identifiant est converti en entier et passé en paramètre (?), jamais collé dans le SQL.
        // Un produit supprimé (deleted_at rempli) est traité comme introuvable.
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.name, p.price, p.stock, p.created_at, c.id AS category_id, c.name AS category
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE p.id = ? AND p.deleted_at IS NULL',
            [(int) $id]
        );

        // Aucune ligne : on affiche la page 404 (voir services.php).
        if (count($rows) === 0) {
            $this->app->notFound();
            return;
        }

        $this->app->render('products/show', ['product' => $rows[0]]);
    }
}
