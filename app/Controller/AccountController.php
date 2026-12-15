<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;

/**
 * Comptes et rôles (administrateur seulement) : changer le rôle d'un compte.
 *
 * Le nouveau rôle s'applique à la prochaine connexion de la personne (le rôle est gardé dans sa session).
 */
class AccountController
{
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

    /** @var AuditLog */
    private $audit;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, AuditLog $audit)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->audit = $audit;
    }

    public function index(): void
    {
        $this->renderIndex(null);
    }

    /**
     * @param string|int $id
     */
    public function updateRole($id): void
    {
        $me = $this->auth->user();
        if ($me === null) {
            $this->app->redirect('/login');

            return;
        }

        $rows = $this->db->fetchAll('SELECT id, name, role FROM users WHERE id = ?', [(int) $id]);
        $target = $rows[0] ?? null;
        if ($target === null) {
            $this->app->notFound();

            return;
        }

        $input = $this->app->request()->data->getData();

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderIndex('Le formulaire a expiré. Veuillez le renvoyer.', 403);

            return;
        }

        // Personne ne peut se retirer ses propres droits : il resterait peut-être sans administrateur.
        if ((int) $target['id'] === $me['id']) {
            $this->renderIndex('Vous ne pouvez pas changer votre propre rôle.', 403);

            return;
        }

        $role = isset($input['role']) && is_string($input['role']) ? $input['role'] : '';
        if (!in_array($role, Auth::ACCOUNT_ROLES, true)) {
            $this->renderIndex('Rôle inconnu.', 422);

            return;
        }

        // Le changement de rôle et sa ligne de journal s'écrivent ensemble : si l'un échoue, l'autre n'est pas écrit.
        // Si le rôle est déjà celui demandé, rien n'est changé et rien n'est noté.
        $oldRole = (string) $target['role'];
        if ($role !== $oldRole) {
            $this->db->transaction(function (SimplePdo $db) use ($target, $role, $oldRole, $me): void {
                $db->update('users', ['role' => $role], 'id = ?', [(int) $target['id']]);
                $this->audit->record(
                    AuditLog::ROLE_CHANGED,
                    $me['id'],
                    AuditLog::TARGET_USER,
                    (int) $target['id'],
                    'Compte « ' . (string) $target['name'] . ' » : de « ' . $oldRole . ' » à « ' . $role . ' »'
                );
            });
        }

        $this->flash->set(
            'Le rôle de « ' . (string) $target['name'] . ' » est maintenant « ' . $role . ' ». Il s\'applique à sa prochaine connexion.'
        );
        $this->app->redirect('/accounts');
    }

    private function renderIndex(?string $error, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('accounts/index', [
            'users' => $this->db->fetchAll('SELECT id, name, email, role, created_at FROM users ORDER BY id'),
            'roles' => Auth::ACCOUNT_ROLES,
            'error' => $error,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
