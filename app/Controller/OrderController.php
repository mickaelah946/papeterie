<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\OrderValidator;
use App\Utils\Pagination;
use flight\database\SimplePdo;
use flight\Engine;

/**
 * Commandes : liste, fiche et création.
 *
 * Un « utilisateur » ne voit que les commandes qu'il a saisies ; le gestionnaire et l'administrateur voient tout.
 * Une commande d'un autre est traitée comme introuvable (404), pas comme interdite : on ne révèle pas qu'elle existe.
 */
class OrderController
{
    /** Nombre de commandes affichées par page. */
    private const PER_PAGE = 10;

    /** Nombre de lignes vides proposées au départ dans le formulaire. */
    private const BLANK_LINES = 3;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Auth */
    private $auth;

    /** @var Flash */
    private $flash;

    /** @var CsrfGuard */
    private $csrf;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
    }

    public function index(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        // Un utilisateur ne voit que ses propres commandes.
        $where = '';
        $params = [];
        if ($user['role'] === Auth::ROLE_USER) {
            $where = 'WHERE o.user_id = ?';
            $params[] = $user['id'];
        }

        $total = (int) $this->db->fetchField('SELECT COUNT(*) FROM orders o ' . $where, $params);
        $query = $this->app->request()->query->getData();
        $paging = Pagination::resolve($query['page'] ?? null, $total, self::PER_PAGE);

        // Une seule requête avec jointure : le client et le total de chaque commande (pas de requête par ligne).
        $orders = $this->db->fetchAll(
            'SELECT o.id, o.status, o.created_at, c.name AS customer_name,
                    COALESCE(SUM(l.quantity * l.unit_price), 0) AS total
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             LEFT JOIN order_lines l ON l.order_id = o.id
             ' . $where . '
             GROUP BY o.id
             ORDER BY o.id DESC
             LIMIT ? OFFSET ?',
            array_merge($params, [self::PER_PAGE, $paging['offset']])
        );

        $this->app->render('orders/index', [
            'orders' => $orders,
            'page' => $paging['page'],
            'totalPages' => $paging['totalPages'],
            'total' => $total,
            'first' => $total === 0 ? 0 : $paging['offset'] + 1,
            'last' => $paging['offset'] + count($orders),
        ]);
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        $rows = $this->db->fetchAll(
            'SELECT o.id, o.status, o.created_at, o.customer_id, o.user_id,
                    c.name AS customer_name, (c.deleted_at IS NOT NULL) AS customer_deleted,
                    u.name AS user_name
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             JOIN users u ON u.id = o.user_id
             WHERE o.id = ?',
            [(int) $id]
        );
        $order = $rows[0] ?? null;

        if ($order === null || ($user['role'] === Auth::ROLE_USER && (int) $order['user_id'] !== $user['id'])) {
            $this->app->notFound();

            return;
        }

        $lines = $this->db->fetchAll(
            'SELECT p.name AS product_name, l.quantity, l.unit_price, l.quantity * l.unit_price AS line_total
             FROM order_lines l
             JOIN products p ON p.id = l.product_id
             WHERE l.order_id = ?
             ORDER BY l.id',
            [(int) $order['id']]
        );

        $total = 0;
        foreach ($lines as $line) {
            $total += (int) $line['line_total'];
        }

        $this->app->render('orders/show', [
            'order' => [
                'id' => (int) $order['id'],
                'status' => (string) $order['status'],
                'created_at' => (string) $order['created_at'],
                'customer_id' => (int) $order['customer_id'],
                'customer_name' => (string) $order['customer_name'],
                'customer_deleted' => (int) $order['customer_deleted'] === 1,
                'user_name' => (string) $order['user_name'],
                'total' => $total,
            ],
            'lines' => $lines,
        ]);
    }

    /**
     * Formulaire vide. Le lien « Nouvelle commande » d'une fiche client choisit déjà le client (?customer=3).
     */
    public function create(): void
    {
        $catalog = $this->catalog();

        $query = $this->app->request()->query->getData();
        $preset = filter_var($query['customer'] ?? null, FILTER_VALIDATE_INT);
        $customerId = is_int($preset) && isset($catalog['customerNames'][$preset]) ? $preset : null;

        $this->renderForm($catalog, $customerId, [], []);
    }

    /**
     * Reçoit le formulaire : jeton CSRF, validation, puis enregistrement de la commande et de ses lignes
     * dans une transaction (tout est enregistré, ou rien).
     */
    public function store(): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        $input = $this->app->request()->data->getData();
        $catalog = $this->catalog();
        $result = OrderValidator::validate($input, $catalog['prices'], $catalog['customerNames']);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $errors = ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'];
            $this->renderForm($catalog, $result['customer_id'], $result['rows'], $errors, 403);

            return;
        }

        if ($result['errors'] !== []) {
            $this->renderForm($catalog, $result['customer_id'], $result['rows'], $result['errors'], 422);

            return;
        }

        $customerId = (int) $result['customer_id'];
        $lines = $result['lines'];
        $orderId = $this->db->transaction(function (SimplePdo $db) use ($customerId, $user, $lines): int {
            $newId = (int) $db->insert('orders', [
                'customer_id' => $customerId,
                'user_id' => $user['id'],
                'status' => 'en_cours',
            ]);

            $rows = [];
            foreach ($lines as $line) {
                $rows[] = [
                    'order_id' => $newId,
                    'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'], // prix du jour, lu dans la base
                ];
            }
            $db->insert('order_lines', $rows);

            return $newId;
        });

        $this->flash->set('La commande n°' . $orderId . ' a été créée.');
        $this->app->redirect('/orders/' . $orderId);
    }

    /**
     * Clients et produits disponibles (non supprimés), sous les formes utiles au formulaire.
     *
     * @return array{
     *     customers: list<array{id: int, name: string}>,
     *     customerNames: array<int, string>,
     *     groups: list<array{name: string, products: list<array{id: int, name: string, price: int}>}>,
     *     prices: array<int, int>
     * }
     */
    private function catalog(): array
    {
        $customers = [];
        $customerNames = [];
        foreach ($this->db->fetchAll('SELECT id, name FROM customers WHERE deleted_at IS NULL ORDER BY name COLLATE NOCASE, id') as $row) {
            $customers[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            $customerNames[(int) $row['id']] = (string) $row['name'];
        }

        $groups = [];
        $prices = [];
        $current = -1;
        foreach ($this->db->fetchAll(
            'SELECT p.id, p.name, p.price, c.name AS category
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE p.deleted_at IS NULL
             ORDER BY c.name, p.name'
        ) as $row) {
            if ($current === -1 || $groups[$current]['name'] !== (string) $row['category']) {
                $groups[] = ['name' => (string) $row['category'], 'products' => []];
                $current = count($groups) - 1;
            }
            $groups[$current]['products'][] = ['id' => (int) $row['id'], 'name' => (string) $row['name'], 'price' => (int) $row['price']];
            $prices[(int) $row['id']] = (int) $row['price'];
        }

        return ['customers' => $customers, 'customerNames' => $customerNames, 'groups' => $groups, 'prices' => $prices];
    }

    /**
     * @param array{customers: list<array{id: int, name: string}>, customerNames: array<int, string>, groups: list<array{name: string, products: list<array{id: int, name: string, price: int}>}>, prices: array<int, int>} $catalog
     * @param list<array{product_id: int|null, quantity: string}> $rows Lignes à afficher (vide : lignes vides de départ)
     * @param array<string, string> $errors
     */
    private function renderForm(array $catalog, ?int $customerId, array $rows, array $errors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        if ($rows === []) {
            for ($i = 0; $i < self::BLANK_LINES; $i++) {
                $rows[] = ['product_id' => null, 'quantity' => '1'];
            }
        }

        // Prix, total de chaque ligne et récapitulatif : calculés ici avec les prix de la base.
        $lines = [];
        $lineCount = 0;
        $items = 0;
        $total = 0;
        foreach ($rows as $row) {
            $price = $row['product_id'] !== null && isset($catalog['prices'][$row['product_id']]) ? $catalog['prices'][$row['product_id']] : null;
            $quantity = preg_match('/^[0-9]{1,6}$/', $row['quantity']) === 1 ? (int) $row['quantity'] : 0;
            $lineTotal = $price !== null && $quantity > 0 ? $price * $quantity : null;

            if ($lineTotal !== null) {
                $lineCount++;
                $items += $quantity;
                $total += $lineTotal;
            }
            $lines[] = [
                'product_id' => $price !== null ? $row['product_id'] : null,
                'quantity' => $row['quantity'],
                'price' => $price,
                'total' => $lineTotal,
            ];
        }

        $this->app->render('orders/form', [
            'customers' => $catalog['customers'],
            'groups' => $catalog['groups'],
            'values' => ['customer_id' => $customerId, 'lines' => $lines],
            'errors' => $errors,
            'summary' => [
                'customer_name' => $customerId !== null ? ($catalog['customerNames'][$customerId] ?? null) : null,
                'lines' => $lineCount,
                'items' => $items,
                'total' => $total,
            ],
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
