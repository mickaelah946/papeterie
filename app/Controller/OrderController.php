<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Format;
use App\Utils\OrderFilter;
use App\Utils\OrderStatus;
use App\Utils\OrderValidator;
use App\Utils\Pagination;
use App\Utils\Sorting;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;

/**
 * Commandes : liste, fiche, création, modification des lignes et changement de statut.
 *
 * Un « utilisateur » ne voit que les commandes qu'il a saisies ; le gestionnaire et l'administrateur voient tout.
 * Une commande d'un autre est traitée comme introuvable (404), pas comme interdite : on ne révèle pas qu'elle existe.
 * Les mêmes personnes peuvent modifier les lignes d'une commande, tant qu'elle est « en cours ».
 * Seuls le gestionnaire et l'administrateur changent le statut (validation, livraison, annulation) : la route est
 * dans le groupe ManagerMiddleware, et les changements permis sont dans OrderStatus.
 *
 * @phpstan-type Catalog array{
 *     customers: list<array{id: int, name: string}>,
 *     customerNames: array<int, string>,
 *     groups: list<array{name: string, products: list<array{id: int, name: string, price: int}>}>,
 *     prices: array<int, int>
 * }
 */
class OrderController
{
    /** Message quand le jeton CSRF du formulaire n'est plus valable. */
    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';

    /** Nombre de commandes affichées par page. */
    private const PER_PAGE = 10;

    /** Nombre de lignes vides proposées au départ dans le formulaire. */
    private const BLANK_LINES = 3;

    /**
     * Colonnes triables de la liste (?sort=total&dir=desc). « total » est le total calculé par la requête.
     */
    private const SORTS = [
        'id' => ['label' => 'N°', 'sql' => 'o.id', 'unique' => true],
        'date' => ['label' => 'Date', 'sql' => 'o.created_at'],
        'customer' => ['label' => 'Client', 'sql' => 'c.name COLLATE NOCASE'],
        'status' => ['label' => 'Statut', 'sql' => 'o.status'],
        'total' => ['label' => 'Total', 'sql' => 'total'],
    ];

    /** Tri par défaut : les commandes les plus récentes d'abord. */
    private const DEFAULT_SORT = 'id';
    private const DEFAULT_DIR = Sorting::DESC;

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

        $query = $this->app->request()->query->getData();

        // Filtres (?q=&status=&from=&to=) : contrôlés dans OrderFilter, les valeurs sont des paramètres liés.
        $filter = OrderFilter::resolve($query);

        // Un utilisateur ne voit que ses propres commandes, quels que soient les filtres.
        $conditions = [];
        $params = [];
        if ($user['role'] === Auth::ROLE_USER) {
            $conditions[] = 'o.user_id = ?';
            $params[] = $user['id'];
        }
        $conditions = array_merge($conditions, $filter['where']);
        $params = array_merge($params, $filter['bindings']);
        $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);

        // Le nombre de commandes tient compte des filtres : la pagination et « n sur N » sont justes.
        // Le client n'est joint que pour la recherche par nom : sans elle, compter sans jointure est bien plus rapide
        // quand il y a beaucoup de commandes (mesuré avec database/test-volume.php).
        $join = $filter['q'] !== '' ? ' JOIN customers c ON c.id = o.customer_id' : '';
        $total = (int) $this->db->fetchField('SELECT COUNT(*) FROM orders o' . $join . ' ' . $where, $params);
        $paging = Pagination::resolve($query['page'] ?? null, $total, self::PER_PAGE);

        // Tri par colonne (?sort=total&dir=desc) : la clé reçue est cherchée dans la liste autorisée, jamais collée dans le SQL.
        $order = Sorting::resolve($query['sort'] ?? null, $query['dir'] ?? null, self::SORTS, self::DEFAULT_SORT, self::DEFAULT_DIR, 'o.id DESC');

        // Une seule requête avec jointure : le client et le total de chaque commande (pas de requête par ligne).
        $orders = $this->db->fetchAll(
            'SELECT o.id, o.status, o.created_at, c.name AS customer_name,
                    COALESCE(SUM(l.quantity * l.unit_price), 0) AS total
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             LEFT JOIN order_lines l ON l.order_id = o.id
             ' . $where . '
             GROUP BY o.id
             ORDER BY ' . $order['orderBy'] . '
             LIMIT ? OFFSET ?',
            array_merge($params, [self::PER_PAGE, $paging['offset']])
        );

        $statuses = [];
        foreach (OrderStatus::all() as $status) {
            $statuses[] = ['value' => $status, 'label' => OrderStatus::label($status)];
        }

        $this->app->render('orders/index', [
            'orders' => $orders,
            'page' => $paging['page'],
            'totalPages' => $paging['totalPages'],
            'total' => $total,
            'first' => $total === 0 ? 0 : $paging['offset'] + 1,
            'last' => $paging['offset'] + count($orders),
            'sort' => $order['sort'],
            'dir' => $order['dir'],
            'filter' => $filter,
            'statuses' => $statuses,
            // Le tri garde les filtres (et revient à la page 1) ; la pagination garde les filtres et le tri.
            'headers' => Sorting::headers(self::SORTS, $order['sort'], $order['dir'], $filter['params']),
            'sortParams' => $order['params'],
            'params' => $filter['params'] + $order['params'],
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

        $order = $this->loadOrder((int) $id, $user);
        if ($order === null) {
            $this->app->notFound();

            return;
        }

        $this->renderShow($order, $user, null);
    }

    /**
     * Change le statut d'une commande (valider, livrer, annuler). Réservé au gestionnaire et à l'administrateur
     * par le groupe de routes ; ici : jeton CSRF, statut connu, changement permis, puis écriture.
     *
     * @param string|int $id
     */
    public function changeStatus($id): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        $order = $this->loadOrder((int) $id, $user);
        if ($order === null) {
            $this->app->notFound();

            return;
        }

        // Le groupe de routes refuse déjà l'utilisateur ; ce contrôle protège aussi si la route est un jour mal placée.
        if ($user['role'] === Auth::ROLE_USER) {
            $this->renderShow($order, $user, 'Seuls le gestionnaire et l\'administrateur changent le statut d\'une commande.', 403);

            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderShow($order, $user, self::EXPIRED_FORM, 403);

            return;
        }

        $from = (string) $order['status'];
        $to = isset($input['status']) && is_string($input['status']) ? $input['status'] : '';
        if (!OrderStatus::isKnown($to)) {
            $this->renderShow($order, $user, 'Statut inconnu.', 422);

            return;
        }
        if (!OrderStatus::canChange($from, $to)) {
            $this->renderShow(
                $order,
                $user,
                'Une commande « ' . mb_strtolower(OrderStatus::label($from)) . ' » ne peut pas passer à « ' . mb_strtolower(OrderStatus::label($to)) . ' ».',
                422
            );

            return;
        }

        $orderId = (int) $order['id'];
        // Le changement et sa ligne d'historique s'écrivent ensemble : tout est enregistré, ou rien.
        // L'ancien statut fait partie de la condition : si quelqu'un a changé la commande entre-temps, rien n'est écrit.
        $changed = $this->db->transaction(function (SimplePdo $db) use ($orderId, $from, $to, $user): bool {
            if ($db->update('orders', ['status' => $to], 'id = ? AND status = ?', [$orderId, $from]) === 0) {
                return false;
            }
            $this->recordStatus($db, $orderId, $from, $to, $user['id']);

            return true;
        });
        if (!$changed) {
            $this->renderShow(
                $this->loadOrder($orderId, $user) ?? $order,
                $user,
                'Cette commande vient d\'être modifiée par quelqu\'un d\'autre. Vérifiez son statut, puis recommencez.',
                409
            );

            return;
        }

        $this->flash->set('La commande n°' . $orderId . ' est maintenant « ' . mb_strtolower(OrderStatus::label($to)) . ' ».');
        $this->app->redirect('/orders/' . $orderId);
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
                'status' => OrderStatus::IN_PROGRESS,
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
            // Première ligne de l'historique : la commande est créée « en cours » (il n'y a pas d'ancien statut).
            $this->recordStatus($db, $newId, null, OrderStatus::IN_PROGRESS, $user['id']);

            return $newId;
        });

        $this->flash->set('La commande n°' . $orderId . ' a été créée.');
        $this->app->redirect('/orders/' . $orderId);
    }

    /**
     * Formulaire de modification des lignes, déjà rempli avec la commande. Le client ne change pas.
     *
     * @param string|int $id
     */
    public function edit($id): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        $order = $this->loadOrder((int) $id, $user);
        if ($order === null) {
            $this->app->notFound();

            return;
        }
        if (!OrderStatus::isEditable((string) $order['status'])) {
            $this->renderLocked((int) $order['id'], (string) $order['status']);

            return;
        }

        $existing = $this->orderLines((int) $order['id']);
        $rows = [];
        foreach ($existing as $line) {
            $rows[] = ['product_id' => $line['product_id'], 'quantity' => (string) $line['quantity']];
        }

        $this->renderForm(
            $this->editCatalog($order, $existing),
            (int) $order['customer_id'],
            $rows,
            [],
            200,
            $this->editedOrder($order, $existing)
        );
    }

    /**
     * Reçoit le formulaire de modification : mêmes contrôles qu'à la création, puis les lignes sont remplacées
     * dans une transaction. Le total n'est stocké nulle part : il est recalculé à partir des lignes à chaque affichage.
     *
     * @param string|int $id
     */
    public function update($id): void
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return;
        }

        $order = $this->loadOrder((int) $id, $user);
        if ($order === null) {
            $this->app->notFound();

            return;
        }
        if (!OrderStatus::isEditable((string) $order['status'])) {
            $this->renderLocked((int) $order['id'], (string) $order['status']);

            return;
        }

        $orderId = (int) $order['id'];
        $customerId = (int) $order['customer_id'];
        $existing = $this->orderLines($orderId);
        $catalog = $this->editCatalog($order, $existing);
        $shown = $this->editedOrder($order, $existing);

        $input = $this->app->request()->data->getData();
        $input['customer_id'] = (string) $customerId; // le client d'une commande ne change pas : celui du formulaire est ignoré
        $result = OrderValidator::validate($input, $catalog['prices'], $catalog['customerNames']);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $errors = ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'];
            $this->renderForm($catalog, $customerId, $result['rows'], $errors, 403, $shown);

            return;
        }

        if ($result['errors'] !== []) {
            $this->renderForm($catalog, $customerId, $result['rows'], $result['errors'], 422, $shown);

            return;
        }

        $lines = $result['lines'];
        $saved = $this->db->transaction(function (SimplePdo $db) use ($orderId, $lines): bool {
            // Cette instruction prend le verrou d'écriture et vérifie le statut en même temps : si la commande vient
            // d'être livrée ou annulée par quelqu'un d'autre, aucune ligne n'est touchée.
            if ($db->update('orders', ['status' => OrderStatus::IN_PROGRESS], 'id = ? AND status = ?', [$orderId, OrderStatus::IN_PROGRESS]) === 0) {
                return false;
            }

            $db->delete('order_lines', 'order_id = ?', [$orderId]);

            $rows = [];
            foreach ($lines as $line) {
                $rows[] = [
                    'order_id' => $orderId,
                    'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'], // prix d'origine pour un produit déjà commandé, prix du jour sinon
                ];
            }
            $db->insert('order_lines', $rows);

            return true;
        });

        if (!$saved) {
            $this->renderLocked($orderId, (string) $this->db->fetchField('SELECT status FROM orders WHERE id = ?', [$orderId]));

            return;
        }

        $total = 0;
        foreach ($lines as $line) {
            $total += $line['quantity'] * $line['unit_price'];
        }

        $this->flash->set('La commande n°' . $orderId . ' a été modifiée. Nouveau total : ' . Format::money($total) . ' Ar.');
        $this->app->redirect('/orders/' . $orderId);
    }

    /**
     * La commande (avec son client et la personne qui l'a saisie), ou null si elle n'existe pas
     * ou si un « utilisateur » demande la commande de quelqu'un d'autre.
     *
     * @param array{id: int, name: string, role: string} $user
     *
     * @return array<string, mixed>|null
     */
    private function loadOrder(int $id, array $user): ?array
    {
        $rows = $this->db->fetchAll(
            'SELECT o.id, o.status, o.created_at, o.customer_id, o.user_id,
                    c.name AS customer_name, (c.deleted_at IS NOT NULL) AS customer_deleted,
                    u.name AS user_name
             FROM orders o
             JOIN customers c ON c.id = o.customer_id
             JOIN users u ON u.id = o.user_id
             WHERE o.id = ?',
            [$id]
        );
        $order = $rows[0] ?? null;

        if ($order === null || ($user['role'] === Auth::ROLE_USER && (int) $order['user_id'] !== $user['id'])) {
            return null;
        }

        return $order instanceof Collection ? $order->getData() : $order;
    }

    /**
     * Les lignes enregistrées d'une commande.
     *
     * @return list<array{product_id: int, name: string, quantity: int, unit_price: int}>
     */
    private function orderLines(int $orderId): array
    {
        $lines = [];
        foreach ($this->db->fetchAll(
            'SELECT l.product_id, p.name, l.quantity, l.unit_price
             FROM order_lines l
             JOIN products p ON p.id = l.product_id
             WHERE l.order_id = ?
             ORDER BY l.id',
            [$orderId]
        ) as $row) {
            $lines[] = [
                'product_id' => (int) $row['product_id'],
                'name' => (string) $row['name'],
                'quantity' => (int) $row['quantity'],
                'unit_price' => (int) $row['unit_price'],
            ];
        }

        return $lines;
    }

    /**
     * Ce que le formulaire de modification rappelle de la commande : numéro, client, total enregistré.
     *
     * @param array<string, mixed> $order
     * @param list<array{product_id: int, name: string, quantity: int, unit_price: int}> $existing
     *
     * @return array{id: int, customer_name: string, total: int}
     */
    private function editedOrder(array $order, array $existing): array
    {
        $total = 0;
        foreach ($existing as $line) {
            $total += $line['quantity'] * $line['unit_price'];
        }

        return ['id' => (int) $order['id'], 'customer_name' => (string) $order['customer_name'], 'total' => $total];
    }

    /**
     * Produits proposés quand on modifie une commande : le catalogue du jour, sauf que
     *  - un produit déjà dans la commande garde le prix de la commande (le prix du catalogue a pu changer depuis) ;
     *  - un produit déjà dans la commande reste proposé même s'il a été retiré du catalogue depuis.
     * Le client est fixe : seul celui de la commande est connu.
     *
     * @param array<string, mixed> $order
     * @param list<array{product_id: int, name: string, quantity: int, unit_price: int}> $existing
     *
     * @return Catalog
     */
    private function editCatalog(array $order, array $existing): array
    {
        $products = $this->products();
        $groups = $products['groups'];
        $prices = $products['prices'];

        // Prix de la commande par produit (si un produit apparaît deux fois, la première ligne fait foi).
        $ordered = [];
        foreach ($existing as $line) {
            if (!isset($ordered[$line['product_id']])) {
                $ordered[$line['product_id']] = $line;
            }
        }

        $listed = [];
        foreach ($groups as $g => $group) {
            foreach ($group['products'] as $p => $product) {
                $listed[$product['id']] = true;
                if (isset($ordered[$product['id']])) {
                    $groups[$g]['products'][$p]['price'] = $ordered[$product['id']]['unit_price'];
                }
            }
        }

        $removed = [];
        foreach ($ordered as $productId => $line) {
            $prices[$productId] = $line['unit_price'];
            if (!isset($listed[$productId])) {
                $removed[] = ['id' => $productId, 'name' => $line['name'] . ' (retiré du catalogue)', 'price' => $line['unit_price']];
            }
        }
        if ($removed !== []) {
            $groups[] = ['name' => 'Retirés du catalogue', 'products' => $removed];
        }

        return [
            'customers' => [],
            'customerNames' => [(int) $order['customer_id'] => (string) $order['customer_name']],
            'groups' => $groups,
            'prices' => $prices,
        ];
    }

    /**
     * La fiche d'une commande : lignes, total, et (pour le gestionnaire et l'administrateur) les boutons de changement
     * de statut permis depuis le statut actuel. Un « utilisateur » n'a jamais ces boutons.
     *
     * @param array<string, mixed> $order
     * @param array{id: int, name: string, role: string} $user
     */
    private function renderShow(array $order, array $user, ?string $error, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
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

        // Historique des statuts, du plus ancien au plus récent (le tri sur l'identifiant départage deux changements de la même seconde).
        $history = [];
        foreach ($this->db->fetchAll(
            'SELECT h.from_status, h.to_status, h.changed_at, u.name AS user_name
             FROM order_status_history h
             JOIN users u ON u.id = h.user_id
             WHERE h.order_id = ?
             ORDER BY h.changed_at, h.id',
            [(int) $order['id']]
        ) as $step) {
            $history[] = [
                'from' => $step['from_status'] === null ? null : (string) $step['from_status'],
                'to' => (string) $step['to_status'],
                'at' => (string) $step['changed_at'],
                'user_name' => (string) $step['user_name'],
            ];
        }

        $transitions = [];
        if ($user['role'] !== Auth::ROLE_USER) {
            foreach (OrderStatus::next((string) $order['status']) as $to) {
                $transitions[] = ['status' => $to, 'label' => OrderStatus::actionLabel($to)];
            }
        }

        $this->app->render('orders/show', [
            'order' => [
                'id' => (int) $order['id'],
                'status' => (string) $order['status'],
                'editable' => OrderStatus::isEditable((string) $order['status']),
                'created_at' => (string) $order['created_at'],
                'customer_id' => (int) $order['customer_id'],
                'customer_name' => (string) $order['customer_name'],
                'customer_deleted' => (int) $order['customer_deleted'] === 1,
                'user_name' => (string) $order['user_name'],
                'total' => $total,
            ],
            'lines' => $lines,
            'history' => $history,
            'transitions' => $transitions,
            'error' => $error,
            'csrf_token' => $transitions === [] ? null : $this->csrf->token(),
        ]);
    }

    /**
     * Ajoute une ligne à l'historique des statuts : qui (user_id) a fait passer la commande de $from à $to.
     * $from est null à la création de la commande. La date vient de la base (changed_at, heure UTC).
     * À appeler dans la même transaction que le changement lui-même.
     */
    private function recordStatus(SimplePdo $db, int $orderId, ?string $from, string $to, int $userId): void
    {
        $db->insert('order_status_history', [
            'order_id' => $orderId,
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $userId,
        ]);
    }

    /**
     * Page « modification impossible » : la commande n'est plus « en cours ».
     */
    private function renderLocked(int $orderId, string $status): void
    {
        $this->app->response()->status(403);
        $this->app->render('orders/locked', ['order' => ['id' => $orderId, 'status' => $status]]);
    }

    /**
     * Clients et produits disponibles (non supprimés), sous les formes utiles au formulaire de création.
     *
     * @return Catalog
     */
    private function catalog(): array
    {
        $customers = [];
        $customerNames = [];
        foreach ($this->db->fetchAll('SELECT id, name FROM customers WHERE deleted_at IS NULL ORDER BY name COLLATE NOCASE, id') as $row) {
            $customers[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            $customerNames[(int) $row['id']] = (string) $row['name'];
        }

        $products = $this->products();

        return ['customers' => $customers, 'customerNames' => $customerNames, 'groups' => $products['groups'], 'prices' => $products['prices']];
    }

    /**
     * Produits non supprimés, groupés par catégorie, et leurs prix du jour.
     *
     * @return array{
     *     groups: list<array{name: string, products: list<array{id: int, name: string, price: int}>}>,
     *     prices: array<int, int>
     * }
     */
    private function products(): array
    {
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

        return ['groups' => $groups, 'prices' => $prices];
    }

    /**
     * @param Catalog $catalog
     * @param list<array{product_id: int|null, quantity: string}> $rows Lignes à afficher (vide : lignes vides de départ)
     * @param array<string, string> $errors
     * @param array{id: int, customer_name: string, total: int}|null $order La commande qu'on modifie (null : création)
     */
    private function renderForm(array $catalog, ?int $customerId, array $rows, array $errors, int $status = 200, ?array $order = null): void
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
            'order' => $order,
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
