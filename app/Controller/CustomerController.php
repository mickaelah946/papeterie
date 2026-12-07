<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\CsrfGuard;
use App\Utils\CustomerValidator;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Clients : liste avec pagination, détail et création (étape 6).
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
        // Un client supprimé (deleted_at rempli) est traité comme introuvable.
        $rows = $this->db->fetchAll(
            'SELECT id, name, phone, email, address, created_at
             FROM customers
             WHERE id = ? AND deleted_at IS NULL',
            [(int) $id]
        );

        // Aucune ligne : l'identifiant n'existe pas. Page 404 améliorée au prochain morceau.
        if (count($rows) === 0) {
            $this->app->halt(404, 'Client introuvable');
            return;
        }

        $this->app->render('customers/show', [
            'customer' => $rows[0],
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
     * @param array{name: string, phone: string|null, email: string|null, address: string|null} $values
     * @param array<string, string> $errors
     */
    private function renderForm(array $values, array $errors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('customers/form', [
            'values' => $values,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
