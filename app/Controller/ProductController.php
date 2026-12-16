<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Product;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\ProductValidator;
use App\Utils\Sorting;
use flight\database\SimplePdo;
use flight\Engine;
use PDOException;

/**
 * Produits : le catalogue et le détail sont visibles par tout le monde (visiteurs compris).
 * La création et la modification sont réservées au gestionnaire et à l'administrateur (voir routes.php).
 *
 * Le catalogue et les catégories sont des requêtes SQL d'ici ; chercher, ajouter et modifier un produit
 * passent par le modèle App\Model\Product.
 *
 * Les suppressions (logique et définitive) s'écrivent aussi dans le journal des actions sensibles (AuditLog),
 * dans la même transaction que la suppression.
 */
class ProductController
{
    /**
     * Colonnes triables du catalogue (?sort=price&dir=desc). Seules ces clés sont acceptées (voir Sorting).
     */
    private const SORTS = [
        'category' => ['label' => 'Catégorie', 'sql' => 'c.name COLLATE NOCASE'],
        'name' => ['label' => 'Nom', 'sql' => 'p.name COLLATE NOCASE'],
        'price' => ['label' => 'Prix', 'sql' => 'p.price'],
    ];

    /** Tri par défaut : par catégorie, puis par nom (A à Z). */
    private const DEFAULT_SORT = 'category';

    /**
     * Les boutons de tri proposés au-dessus des cartes : texte => [colonne, sens].
     */
    private const SORT_OPTIONS = [
        'Catégorie' => ['category', Sorting::ASC],
        'Nom (A à Z)' => ['name', Sorting::ASC],
        'Nom (Z à A)' => ['name', Sorting::DESC],
        'Prix croissant' => ['price', Sorting::ASC],
        'Prix décroissant' => ['price', Sorting::DESC],
    ];

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Flash */
    private $flash;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Auth */
    private $auth;

    /** @var AuditLog */
    private $audit;

    public function __construct(Engine $app, SimplePdo $db, Flash $flash, CsrfGuard $csrf, Auth $auth, AuditLog $audit)
    {
        $this->app = $app;
        $this->db = $db;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->auth = $auth;
        $this->audit = $audit;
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

        // Tri (?sort=price&dir=desc) : la clé reçue est cherchée dans la liste autorisée, jamais collée dans le SQL.
        $order = Sorting::resolve($query['sort'] ?? null, $query['dir'] ?? null, self::SORTS, self::DEFAULT_SORT, Sorting::ASC, 'p.name COLLATE NOCASE ASC, p.id ASC');

        $sql = 'SELECT p.id, p.name, p.price, c.name AS category
                FROM products p
                JOIN categories c ON c.id = p.category_id
                WHERE p.deleted_at IS NULL';
        $params = [];
        if ($selected !== null) {
            $sql .= ' AND p.category_id = ?';
            $params[] = $selected;
        }
        $sql .= ' ORDER BY ' . $order['orderBy'];

        // Les boutons de tri gardent la catégorie choisie ; chacun donne l'adresse complète (sans « ? » s'il n'y a rien à garder).
        $keep = $selected !== null ? ['category' => (string) $selected] : [];
        $options = [];
        foreach (self::SORT_OPTIONS as $label => $choice) {
            $options[] = [
                'label' => $label,
                'query' => http_build_query($keep + Sorting::params($choice[0], $choice[1], self::DEFAULT_SORT, Sorting::ASC)),
                'active' => $order['sort'] === $choice[0] && $order['dir'] === $choice[1],
            ];
        }

        $this->app->render('products/index', [
            'categories' => $categories,
            'products' => $this->db->fetchAll($sql, $params),
            'selected' => $selected,
            'total' => $total,
            'sortOptions' => $options,
            'sortParams' => $order['params'],
        ]);
    }

    /**
     * Détail d'un produit : catégorie, prix et stock.
     *
     * @param int|string $id
     */
    public function show($id): void
    {
        // L'identifiant est converti en entier avant d'aller au modèle, qui le passe en paramètre lié.
        // Un produit supprimé (deleted_at rempli) est traité comme introuvable.
        $product = $this->products($this->db)->findWithCategory((int) $id);

        // Aucun produit : on affiche la page 404 (voir services.php).
        if ($product === null) {
            $this->app->notFound();
            return;
        }

        $this->app->render('products/show', ['product' => $product]);
    }

    /**
     * Affiche le formulaire vide.
     */
    public function create(): void
    {
        $this->renderForm(['name' => '', 'category_id' => '', 'price' => '', 'stock' => '0'], []);
    }

    /**
     * Reçoit le formulaire : validation, jeton CSRF, insertion, puis redirection (Post/Redirect/Get).
     */
    public function store(): void
    {
        $input = $this->app->request()->data->getData();
        $result = ProductValidator::validate($input, $this->categoryIds());

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderForm($result['values'], ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'], 403);

            return;
        }

        if ($result['data'] === null) {
            $this->renderForm($result['values'], $result['errors'], 422);

            return;
        }

        $id = $this->products($this->db)->add($result['data']);

        $this->flash->set('Le produit « ' . $result['data']['name'] . ' » a été ajouté.');
        $this->app->redirect('/products/' . $id);
    }

    /**
     * Affiche le formulaire de modification, rempli avec les données actuelles.
     *
     * @param string|int $id
     */
    public function edit($id): void
    {
        $product = $this->findProduct($id);
        if ($product === null) {
            $this->app->notFound();
            return;
        }

        $this->renderForm([
            'name' => (string) $product['name'],
            'category_id' => (string) $product['category_id'],
            'price' => (string) $product['price'],
            'stock' => (string) $product['stock'],
        ], [], 200, (int) $product['id']);
    }

    /**
     * Reçoit le formulaire de modification : mêmes règles que la création.
     *
     * @param string|int $id
     */
    public function update($id): void
    {
        $product = $this->findProduct($id);
        if ($product === null) {
            $this->app->notFound();
            return;
        }
        $productId = (int) $product['id'];

        $input = $this->app->request()->data->getData();
        $result = ProductValidator::validate($input, $this->categoryIds());

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderForm($result['values'], ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'], 403, $productId);

            return;
        }

        if ($result['data'] === null) {
            $this->renderForm($result['values'], $result['errors'], 422, $productId);

            return;
        }

        $this->products($this->db)->change($productId, $result['data']);

        $this->flash->set('Le produit « ' . $result['data']['name'] . ' » a été modifié.');
        $this->app->redirect('/products/' . $productId);
    }

    /**
     * Page de confirmation : on ne supprime rien tant que la personne n'a pas confirmé.
     *
     * @param string|int $id
     */
    public function confirmDelete($id): void
    {
        $product = $this->findProduct($id);
        if ($product === null) {
            $this->app->notFound();
            return;
        }

        $this->renderDelete($product);
    }

    /**
     * Suppression logique : deleted_at est rempli, la ligne reste en base. Les commandes déjà passées gardent
     * leurs lignes (et le prix unitaire de l'époque).
     *
     * @param string|int $id
     */
    public function delete($id): void
    {
        $product = $this->findProduct($id);
        if ($product === null) {
            $this->app->notFound();
            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderDelete($product, 'Le formulaire a expiré. Veuillez confirmer à nouveau.', 403);

            return;
        }

        // La suppression et sa ligne de journal s'écrivent ensemble. Si quelqu'un a supprimé ce produit entre-temps
        // (aucune ligne changée), il n'y a rien à noter.
        $user = $this->auth->user();
        $actorId = $user !== null ? $user['id'] : null;
        $this->db->transaction(function (SimplePdo $db) use ($product, $actorId): void {
            $deleted = $db->update(
                'products',
                ['deleted_at' => gmdate('Y-m-d\TH:i:s\Z')],
                'id = ? AND deleted_at IS NULL',
                [(int) $product['id']]
            );
            if ($deleted > 0) {
                $this->audit->record(
                    AuditLog::DELETE_SOFT,
                    $actorId,
                    AuditLog::TARGET_PRODUCT,
                    (int) $product['id'],
                    'Produit « ' . (string) $product['name'] . ' »'
                );
            }
        });

        $this->flash->set('Le produit « ' . (string) $product['name'] . ' » a été supprimé.');
        $this->app->redirect('/products');
    }

    /**
     * Suppression définitive (administrateur seulement : route dans le groupe AdminMiddleware).
     * Règle des données liées : bloquée tant qu'une ligne de commande utilise ce produit (la base refuse aussi,
     * avec ON DELETE RESTRICT). Le produit reste alors seulement supprimé logiquement.
     *
     * @param string|int $id
     */
    public function purge($id): void
    {
        $product = $this->findProduct($id);
        if ($product === null) {
            $this->app->notFound();
            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderDelete($product, 'Le formulaire a expiré. Veuillez confirmer à nouveau.', 403);

            return;
        }

        $productId = (int) $product['id'];
        $lines = (int) $this->db->fetchField('SELECT COUNT(*) FROM order_lines WHERE product_id = ?', [$productId]);
        if ($lines > 0) {
            $this->renderDelete($product, $this->blockedMessage($lines), 409);

            return;
        }

        try {
            $user = $this->auth->user();
            $actorId = $user !== null ? $user['id'] : null;
            $this->db->transaction(function (SimplePdo $db) use ($product, $productId, $actorId): void {
                $db->delete('products', 'id = ?', [$productId]);
                $this->audit->record(
                    AuditLog::DELETE_HARD,
                    $actorId,
                    AuditLog::TARGET_PRODUCT,
                    $productId,
                    'Produit « ' . (string) $product['name'] . ' »'
                );
            });
        } catch (PDOException $e) {
            // Une commande a ajouté ce produit entre-temps : la clé étrangère (RESTRICT) refuse l'effacement.
            $this->renderDelete($product, $this->blockedMessage(1), 409);

            return;
        }

        $this->flash->set('Le produit « ' . (string) $product['name'] . ' » a été supprimé définitivement.');
        $this->app->redirect('/products');
    }

    private function blockedMessage(int $lines): string
    {
        return 'Suppression définitive impossible : ' . $lines . ($lines > 1 ? ' lignes de commande utilisent' : ' ligne de commande utilise')
            . ' encore ce produit. Il reste supprimé seulement du catalogue (suppression logique).';
    }

    /**
     * @param array<string, mixed> $product
     */
    private function renderDelete(array $product, ?string $error = null, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('products/delete', [
            'product' => $product,
            'csrf_token' => $this->csrf->token(),
            'error' => $error,
        ]);
    }

    /**
     * Produit non supprimé, ou null s'il n'existe pas.
     *
     * @param string|int $id
     *
     * @return array<string, mixed>|null
     */
    private function findProduct($id): ?array
    {
        return $this->products($this->db)->findActive((int) $id);
    }

    /**
     * Le modèle des produits. Méthode à part pour pouvoir donner un faux modèle dans les tests.
     */
    protected function products(SimplePdo $db): Product
    {
        return new Product($db);
    }

    /**
     * Catégories proposées dans la liste déroulante.
     *
     * @return list<array{id: int|string, name: string}>
     */
    private function categories(): array
    {
        /** @var list<array{id: int|string, name: string}> $rows */
        $rows = $this->db->fetchAll('SELECT id, name FROM categories ORDER BY name');

        return $rows;
    }

    /**
     * Identifiants des catégories qui existent : le formulaire n'accepte que ceux-là.
     *
     * @return list<int>
     */
    private function categoryIds(): array
    {
        $ids = [];
        foreach ($this->categories() as $category) {
            $ids[] = (int) $category['id'];
        }

        return $ids;
    }

    /**
     * Formulaire de création (sans $productId) ou de modification (avec).
     *
     * @param array{name: string, category_id: string, price: string, stock: string} $values
     * @param array<string, string> $errors
     */
    private function renderForm(array $values, array $errors, int $status = 200, ?int $productId = null): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('products/form', [
            'values' => $values,
            'errors' => $errors,
            'categories' => $this->categories(),
            'csrf_token' => $this->csrf->token(),
            'product_id' => $productId,
        ]);
    }
}
