<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\CsrfGuard;
use App\Utils\CustomerValidator;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Clients : liste et création (étape 6).
 */
class CustomerController
{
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
        // Les clients supprimés (deleted_at rempli) ne sont pas affichés.
        $customers = $this->db->fetchAll(
            'SELECT id, name, phone, email, created_at
             FROM customers
             WHERE deleted_at IS NULL
             ORDER BY id'
        );

        // Message de succès laissé par une action précédente : affiché une seule fois.
        $success = $this->session->get(self::FLASH_KEY);
        if ($success !== null) {
            $this->session->delete(self::FLASH_KEY);
        }

        $this->app->render('customers/index', [
            'customers' => $customers,
            'success' => is_string($success) ? $success : null,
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

        $this->db->insert('customers', $result['data']);

        $this->session->set(self::FLASH_KEY, 'Le client « ' . $result['data']['name'] . ' » a été ajouté.');
        $this->app->redirect('/customers');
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
