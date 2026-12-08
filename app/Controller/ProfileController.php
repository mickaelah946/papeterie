<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\ProfileValidator;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use PDOException;

/**
 * Profil de la personne connectée : changer son nom, son e-mail et son mot de passe (étape 7).
 *
 * Le rôle n'est JAMAIS lu dans la requête : seuls `name`, `email` et les mots de passe sont pris,
 * et la requête SQL ne met à jour que ces colonnes. Le rôle ne change que par la page « Comptes » (administrateur).
 */
class ProfileController
{
    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';
    private const EMAIL_TAKEN = 'Cette adresse e-mail est déjà utilisée.';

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

    /**
     * Affiche la page : les informations actuelles et le formulaire de mot de passe.
     */
    public function show(): void
    {
        $account = $this->currentAccount();
        if ($account === null) {
            return;
        }

        $this->renderPage($this->infoValues($account), [], []);
    }

    /**
     * Change le nom et l'e-mail. Le rôle envoyé dans la requête, s'il y en a un, est ignoré.
     */
    public function update(): void
    {
        $account = $this->currentAccount();
        if ($account === null) {
            return;
        }

        $input = $this->app->request()->data->getData();
        $result = ProfileValidator::validateInfo($input);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderPage($result['data'], ['form' => self::EXPIRED_FORM], [], 403);

            return;
        }

        $errors = $result['errors'];
        if (!isset($errors['email']) && $this->emailUsedByAnother($result['data']['email'], (int) $account['id'])) {
            $errors['email'] = self::EMAIL_TAKEN;
        }
        if ($errors !== []) {
            $this->renderPage($result['data'], $errors, [], 422);

            return;
        }

        try {
            // Liste blanche : seules ces deux colonnes peuvent changer.
            $this->db->update(
                'users',
                ['name' => $result['data']['name'], 'email' => $result['data']['email']],
                'id = ?',
                [(int) $account['id']]
            );
        } catch (PDOException $e) {
            // Deux personnes qui prennent la même adresse en même temps : la contrainte UNIQUE de la base arrête la seconde.
            $this->renderPage($result['data'], ['email' => self::EMAIL_TAKEN], [], 422);

            return;
        }

        $this->refreshSession((int) $account['id'], $result['data']['name']);
        $this->flash->set('Votre profil a été mis à jour.');
        $this->app->redirect('/profile');
    }

    /**
     * Change le mot de passe : l'ancien doit être saisi et correct.
     */
    public function changePassword(): void
    {
        $account = $this->currentAccount();
        if ($account === null) {
            return;
        }

        $input = $this->app->request()->data->getData();
        $result = ProfileValidator::validatePassword($input, (string) $account['email']);
        $values = $this->infoValues($account);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderPage($values, [], ['form' => self::EXPIRED_FORM], 403);

            return;
        }

        $errors = $result['errors'];
        if (!isset($errors['current_password']) && !password_verify($result['current'], (string) $account['password_hash'])) {
            $errors['current_password'] = 'Le mot de passe actuel est incorrect.';
        }
        if ($errors !== []) {
            $this->renderPage($values, [], $errors, 422);

            return;
        }

        $this->db->update(
            'users',
            ['password_hash' => password_hash($result['new'], PASSWORD_DEFAULT)],
            'id = ?',
            [(int) $account['id']]
        );

        // Nouveau numéro de session après un changement de mot de passe.
        $this->refreshSession((int) $account['id'], (string) $account['name']);
        $this->flash->set('Votre mot de passe a été modifié.');
        $this->app->redirect('/profile');
    }

    /**
     * Le compte de la personne connectée, relu dans la base. Sinon on la renvoie vers la connexion.
     *
     * @return Collection|array<string, mixed>|null
     */
    private function currentAccount()
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return null;
        }

        $rows = $this->db->fetchAll('SELECT id, name, email, password_hash FROM users WHERE id = ?', [$user['id']]);
        if (count($rows) === 0) {
            // Le compte n'existe plus : on ferme la session.
            $this->auth->logout();
            $this->app->redirect('/login');

            return null;
        }

        return $rows[0];
    }

    /**
     * Remet à jour le nom gardé dans la session. Le rôle reste celui de la session : il n'est lu ni dans la requête ni ici dans la base.
     */
    private function refreshSession(int $id, string $name): void
    {
        $user = $this->auth->user();
        if ($user !== null) {
            $this->auth->login($id, $name, $user['role']);
        }
    }

    private function emailUsedByAnother(string $email, int $myId): bool
    {
        return $this->db->fetchAll('SELECT id FROM users WHERE lower(email) = ? AND id <> ?', [$email, $myId]) !== [];
    }

    /**
     * @param Collection|array<string, mixed> $account
     *
     * @return array{name: string, email: string}
     */
    private function infoValues($account): array
    {
        return ['name' => (string) $account['name'], 'email' => (string) $account['email']];
    }

    /**
     * @param array{name: string, email: string} $values
     * @param array<string, string> $errors         Erreurs du formulaire « informations »
     * @param array<string, string> $passwordErrors Erreurs du formulaire « mot de passe »
     */
    private function renderPage(array $values, array $errors, array $passwordErrors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('profile/index', [
            'values' => $values,
            'errors' => $errors,
            'password_errors' => $passwordErrors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
