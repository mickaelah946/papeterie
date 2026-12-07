<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\CsrfGuard;
use App\Utils\CustomerValidator;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use flight\util\Collection;

/**
 * Clients : liste avec pagination, détail, création, modification et suppression (étape 6).
 */
class CustomerController
{
    /** Nombre de clients affichés par page. */
    private const PER_PAGE = 3;

    private const FLASH_KEY = 'flash_success';

    /** @var Engine<object> */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session */
    private $session;

    /** @var CsrfGuard */
    private $csrf;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app, SimplePdo $db, Session $session, CsrfGuard $csrf)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
        $this->csrf = $csrf;
    }

    public function index(): void
    {
        // Numéro de page demandé (?page=2). Absent ou invalide : page 1.
        $page = filter_var($this->app->request()->query->page, FILTER_VALIDATE_INT);
        if ($page === false || $page < 1) {
            $page = 1;
        }

        // Les clients supprimés (deleted_at rempli) ne sont pas comptés.
        $total = (int) $this->db->fetchField(
            'SELECT COUNT(*) FROM customers WHERE deleted_at IS NULL'
        );
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));

        // Page trop grande : on affiche la dernière page.
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * self::PER_PAGE;

        $customers = $this->db->fetchAll(
            'SELECT id, name, phone, email, created_at
             FROM customers
             WHERE deleted_at IS NULL
             ORDER BY id
             LIMIT ? OFFSET ?',
            [self::PER_PAGE, $offset]
        );

        $this->app->render('customers/index', [
            'customers' => $customers,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'success' => $this->takeFlash(),
        ]);
    }

    /**
     * Détail d'un client (adresse /customers/1).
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

        $this->app->render('customers/show', [
            'customer' => $customer,
            'success' => $this->takeFlash(),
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

        $id = $this->db->insert('customers', $result['data']);

        // On envoie vers la fiche du nouveau client : avec la pagination, il ne serait pas sur la première page de la liste.
        $this->session->set(self::FLASH_KEY, 'Le client « ' . $result['data']['name'] . ' » a été ajouté.');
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

        $this->db->update('customers', $result['data'], 'id = ? AND deleted_at IS NULL', [$customerId]);

        $this->session->set(self::FLASH_KEY, 'Le client « ' . $result['data']['name'] . ' » a été modifié.');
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

        $this->db->update(
            'customers',
            ['deleted_at' => gmdate('Y-m-d\TH:i:s\Z')],
            'id = ? AND deleted_at IS NULL',
            [(int) $customer['id']]
        );

        $this->session->set(self::FLASH_KEY, 'Le client « ' . (string) $customer['name'] . ' » a été supprimé.');
        $this->app->redirect('/customers');
    }

    /**
     * Client non supprimé, ou null s'il n'existe pas.
     *
     * @param string|int $id
     *
     * @return Collection|array<string, mixed>|null
     */
    private function findCustomer($id)
    {
        $rows = $this->db->fetchAll(
            'SELECT id, name, phone, email, address, created_at
             FROM customers
             WHERE id = ? AND deleted_at IS NULL',
            [(int) $id]
        );

        return $rows[0] ?? null;
    }

    /**
     * @param mixed $value
     */
    private function nullableString($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Message de succès laissé par une action précédente : lu une seule fois, puis effacé.
     */
    private function takeFlash(): ?string
    {
        $message = $this->session->get(self::FLASH_KEY);
        if ($message === null) {
            return null;
        }

        $this->session->delete(self::FLASH_KEY);

        return is_string($message) ? $message : null;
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
     * @param Collection|array<string, mixed> $customer
     */
    private function renderDelete($customer, ?string $error = null, int $status = 200): void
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
