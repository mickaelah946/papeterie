<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Customer;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\CustomerValidator;
use App\Utils\Flash;
use App\Utils\Pagination;
use App\Utils\Sorting;
use flight\database\SimplePdo;
use flight\Engine;
use PDOException;

/**
 * Clients : liste (recherche, tri, pagination), détail, création, modification et suppression (étape 6).
 *
 * La liste et les commandes d'un client sont des requêtes SQL d'ici ; chercher, ajouter, modifier et supprimer
 * un client passent par le modèle App\Model\Customer.
 */
class CustomerController
{
    /** Nombre de clients affichés par page. */
    private const PER_PAGE = 3;

    /**
     * Colonnes triables (?sort=name&dir=desc). Seules ces clés sont acceptées : le texte envoyé par
     * le navigateur n'entre jamais dans la requête SQL (voir Sorting). Téléphone et e-mail vides passent en dernier.
     */
    private const SORTS = [
        'name' => ['label' => 'Nom', 'sql' => 'name COLLATE NOCASE'],
        'phone' => ['label' => 'Téléphone', 'sql' => 'phone', 'empty_last' => 'phone'],
        'email' => ['label' => 'E-mail', 'sql' => 'email COLLATE NOCASE', 'empty_last' => 'email'],
        'created' => ['label' => 'Créé le', 'sql' => 'created_at'],
    ];

    /** Tri par défaut : les plus anciens d'abord (ordre de création). */
    private const DEFAULT_SORT = 'created';
    private const DEFAULT_DIR = Sorting::ASC;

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

    /**
     * @param Engine $app
     */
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
        $query = $this->app->request()->query->getData();

        // Recherche (?q=) et tri (?sort=&dir=) : le tri vient d'une liste autorisée, la recherche est un paramètre lié.
        $q = isset($query['q']) && is_string($query['q']) ? mb_substr(trim($query['q']), 0, 100) : '';
        $order = Sorting::resolve($query['sort'] ?? null, $query['dir'] ?? null, self::SORTS, self::DEFAULT_SORT, self::DEFAULT_DIR, 'id ASC');

        // Les clients supprimés (deleted_at rempli) ne sont ni comptés ni affichés.
        $where = 'deleted_at IS NULL';
        $params = [];
        if ($q !== '') {
            // % et _ saisis par la personne sont des caractères ordinaires, pas des jokers.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where .= " AND (name LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\')";
            $params = [$like, $like, $like];
        }

        $total = (int) $this->db->fetchField('SELECT COUNT(*) FROM customers WHERE ' . $where, $params);
        $paging = Pagination::resolve($query['page'] ?? null, $total, self::PER_PAGE);

        $customers = $this->db->fetchAll(
            'SELECT id, name, phone, email, created_at
             FROM customers
             WHERE ' . $where . '
             ORDER BY ' . $order['orderBy'] . '
             LIMIT ? OFFSET ?',
            array_merge($params, [self::PER_PAGE, $paging['offset']])
        );

        // Paramètres qui restent dans l'adresse : la recherche, puis le tri s'il n'est pas celui par défaut.
        $search = $q !== '' ? ['q' => $q] : [];

        $this->app->render('customers/index', [
            'customers' => $customers,
            'page' => $paging['page'],
            'totalPages' => $paging['totalPages'],
            'total' => $total,
            'first' => $total === 0 ? 0 : $paging['offset'] + 1,
            'last' => $paging['offset'] + count($customers),
            'q' => $q,
            'sort' => $order['sort'],
            'dir' => $order['dir'],
            'headers' => Sorting::headers(self::SORTS, $order['sort'], $order['dir'], $search),
            'sortParams' => $order['params'],
            'params' => $search + $order['params'],
        ]);
    }

    /**
     * Détail d'un client (adresse /customers/1), avec ses commandes.
     *
     * @param string|int $id
     */
    public function show($id): void
    {
        $customer = $this->findCustomer($id);

        // Aucune ligne : l'identifiant n'existe pas. On affiche la page 404 (voir services.php).
        if ($customer === null) {
            $this->app->notFound();
            return;
        }

        // Les commandes du client en une seule requête (total calculé par SQL). Un utilisateur ne voit que les siennes.
        $where = 'o.customer_id = ?';
        $params = [(int) $customer['id']];
        $user = $this->auth->user();
        if ($user !== null && $user['role'] === Auth::ROLE_USER) {
            $where .= ' AND o.user_id = ?';
            $params[] = $user['id'];
        }

        $orders = $this->db->fetchAll(
            'SELECT o.id, o.status, o.created_at, COALESCE(SUM(l.quantity * l.unit_price), 0) AS total
             FROM orders o
             LEFT JOIN order_lines l ON l.order_id = o.id
             WHERE ' . $where . '
             GROUP BY o.id
             ORDER BY o.id DESC',
            $params
        );

        $this->app->render('customers/show', [
            'customer' => $customer,
            'orders' => $orders,
        ]);
    }

    /**
     * Affiche le formulaire vide.
     */
    public function create(): void
    {
        $this->renderForm(['name' => '', 'phone' => null, 'email' => null, 'address' => null], []);
    }

    /**
     * Reçoit le formulaire : jeton CSRF, validation, insertion, puis redirection (Post/Redirect/Get).
     */
    public function store(): void
    {
        $input = $this->app->request()->data->getData();
        $result = CustomerValidator::validate($input);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $errors = ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'];
            $this->renderForm($result['data'], $errors, 403);

            return;
        }

        if ($result['errors'] !== []) {
            $this->renderForm($result['data'], $result['errors'], 422);

            return;
        }

        $id = $this->customers($this->db)->add($result['data']);

        // On envoie vers la fiche du nouveau client : avec la pagination, il ne serait pas sur la première page de la liste.
        $this->flash->set('Le client « ' . $result['data']['name'] . ' » a été ajouté.');
        $this->app->redirect('/customers/' . $id);
    }

    /**
     * Affiche le formulaire de modification, rempli avec les données actuelles.
     *
     * @param string|int $id
     */
    public function edit($id): void
    {
        $customer = $this->findCustomer($id);
        if ($customer === null) {
            $this->app->notFound();
            return;
        }

        $this->renderForm([
            'name' => (string) $customer['name'],
            'phone' => $this->nullableString($customer['phone']),
            'email' => $this->nullableString($customer['email']),
            'address' => $this->nullableString($customer['address']),
        ], [], 200, (int) $customer['id']);
    }

    /**
     * Reçoit le formulaire de modification : mêmes règles que la création.
     *
     * @param string|int $id
     */
    public function update($id): void
    {
        $customer = $this->findCustomer($id);
        if ($customer === null) {
            $this->app->notFound();
            return;
        }
        $customerId = (int) $customer['id'];

        $input = $this->app->request()->data->getData();
        $result = CustomerValidator::validate($input);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $errors = ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'];
            $this->renderForm($result['data'], $errors, 403, $customerId);

            return;
        }

        if ($result['errors'] !== []) {
            $this->renderForm($result['data'], $result['errors'], 422, $customerId);

            return;
        }

        $this->customers($this->db)->change($customerId, $result['data']);

        $this->flash->set('Le client « ' . $result['data']['name'] . ' » a été modifié.');
        $this->app->redirect('/customers/' . $customerId);
    }

    /**
     * Page de confirmation : on ne supprime rien tant que l'utilisateur n'a pas confirmé.
     *
     * @param string|int $id
     */
    public function confirmDelete($id): void
    {
        $customer = $this->findCustomer($id);
        if ($customer === null) {
            $this->app->notFound();
            return;
        }

        $this->renderDelete($customer);
    }

    /**
     * Suppression logique : on remplit deleted_at, la ligne reste en base pour garder l'historique des commandes.
     *
     * @param string|int $id
     */
    public function delete($id): void
    {
        $customer = $this->findCustomer($id);
        if ($customer === null) {
            $this->app->notFound();
            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderDelete($customer, 'Le formulaire a expiré. Veuillez confirmer à nouveau.', 403);

            return;
        }

        // La suppression et sa ligne de journal s'écrivent ensemble. Si quelqu'un a supprimé ce client entre-temps
        // (aucune ligne changée), il n'y a rien à noter.
        $user = $this->auth->user();
        $actorId = $user !== null ? $user['id'] : null;
        $this->db->transaction(function (SimplePdo $db) use ($customer, $actorId): void {
            $deleted = $this->customers($db)->softDelete((int) $customer['id']);
            if ($deleted > 0) {
                $this->audit->record(
                    AuditLog::DELETE_SOFT,
                    $actorId,
                    AuditLog::TARGET_CUSTOMER,
                    (int) $customer['id'],
                    'Client « ' . (string) $customer['name'] . ' »'
                );
            }
        });

        $this->flash->set('Le client « ' . (string) $customer['name'] . ' » a été supprimé.');
        $this->app->redirect('/customers');
    }

    /**
     * Suppression définitive (administrateur seulement : route dans le groupe AdminMiddleware).
     * La ligne est effacée pour toujours (DELETE). Règle des données liées : on bloque si une commande existe encore
     * pour ce client (la base le refuse aussi avec ON DELETE RESTRICT). Le client reste alors seulement supprimé
     * logiquement, et ses commandes gardent leur historique.
     *
     * @param string|int $id
     */
    public function purge($id): void
    {
        $customer = $this->findCustomer($id);
        if ($customer === null) {
            $this->app->notFound();
            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderDelete($customer, 'Le formulaire a expiré. Veuillez confirmer à nouveau.', 403);

            return;
        }

        $customerId = (int) $customer['id'];
        $orders = (int) $this->db->fetchField('SELECT COUNT(*) FROM orders WHERE customer_id = ?', [$customerId]);
        if ($orders > 0) {
            $this->renderDelete($customer, $this->blockedMessage($orders), 409);

            return;
        }

        try {
            $user = $this->auth->user();
            $actorId = $user !== null ? $user['id'] : null;
            $this->db->transaction(function (SimplePdo $db) use ($customer, $customerId, $actorId): void {
                $db->delete('customers', 'id = ?', [$customerId]);
                $this->audit->record(
                    AuditLog::DELETE_HARD,
                    $actorId,
                    AuditLog::TARGET_CUSTOMER,
                    $customerId,
                    'Client « ' . (string) $customer['name'] . ' »'
                );
            });
        } catch (PDOException $e) {
            // Une commande a été créée entre-temps : la clé étrangère (RESTRICT) refuse l'effacement.
            $this->renderDelete($customer, $this->blockedMessage(1), 409);

            return;
        }

        $this->flash->set('Le client « ' . (string) $customer['name'] . ' » a été supprimé définitivement.');
        $this->app->redirect('/customers');
    }

    private function blockedMessage(int $orders): string
    {
        return 'Suppression définitive impossible : ' . $orders . ($orders > 1 ? ' commandes utilisent' : ' commande utilise')
            . ' encore ce client. Il reste supprimé seulement de la liste (suppression logique).';
    }

    /**
     * Client non supprimé, ou null s'il n'existe pas.
     *
     * @param string|int $id
     *
     * @return array<string, mixed>|null
     */
    private function findCustomer($id): ?array
    {
        return $this->customers($this->db)->findActive((int) $id);
    }

    /**
     * Le modèle des clients, sur la connexion donnée (celle de la transaction quand il y en a une).
     * Méthode à part pour pouvoir donner un faux modèle dans les tests.
     */
    protected function customers(SimplePdo $db): Customer
    {
        return new Customer($db);
    }

    /**
     * @param mixed $value
     */
    private function nullableString($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Formulaire de création (sans $customerId) ou de modification (avec).
     *
     * @param array{name: string, phone: string|null, email: string|null, address: string|null} $values
     * @param array<string, string> $errors
     */
    private function renderForm(array $values, array $errors, int $status = 200, ?int $customerId = null): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('customers/form', [
            'values' => $values,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
            'customer_id' => $customerId,
        ]);
    }

    /**
     * @param array<string, mixed> $customer
     */
    private function renderDelete(array $customer, ?string $error = null, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('customers/delete', [
            'customer' => $customer,
            'csrf_token' => $this->csrf->token(),
            'error' => $error,
        ]);
    }
}
