<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use App\Utils\ProfileValidator;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use RuntimeException;

/**
 * Profil de la personne connectée : changer son nom, son e-mail et son mot de passe (étape 7).
 *
 * Le rôle n'est JAMAIS lu dans la requête : seuls `name`, `email` et les mots de passe sont pris,
 * et la requête SQL ne met à jour que `name` et `password_hash`. Le rôle ne change que par la page « Comptes » (administrateur).
 *
 * Changer d'adresse e-mail n'écrit PAS `users.email` : un lien de confirmation est envoyé à la NOUVELLE adresse (EmailVerifier) et
 * l'ancienne reste utilisée jusqu'à ce que la personne ouvre le lien (voir EmailVerificationController::confirm). Ainsi une faute
 * de frappe ou l'adresse d'un tiers ne remplace jamais une adresse qui fonctionne.
 */
class ProfileController
{
    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';
    private const EMAIL_TAKEN = 'Cette adresse e-mail est déjà utilisée.';
    public const MAIL_FAILED = 'Le lien de confirmation n\'a pas pu être envoyé à la nouvelle adresse. Réessayez dans un moment.';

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

    /** @var EmailVerifier */
    private $verifier;

    /** @var string|null La nouvelle adresse en attente de confirmation (relue avec le compte), pour l'afficher. */
    private $pendingEmail;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, EmailVerifier $verifier)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->verifier = $verifier;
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
     * Change le nom, et demande le changement d'e-mail. Le rôle envoyé dans la requête, s'il y en a un, est ignoré.
     *
     * Le nom change tout de suite. Une nouvelle adresse reçoit un lien de confirmation ; tant qu'il n'est pas ouvert, l'adresse du compte ne change pas.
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

        $currentEmail = (string) $account['email'];
        $newEmail = $result['data']['email'];
        $emailChanged = strtolower($newEmail) !== strtolower($currentEmail);

        // Le lien part en premier : s'il ne peut pas partir, rien n'est enregistré (ni le nom, ni la demande).
        if ($emailChanged) {
            try {
                $sent = $this->verifier->sendLink((int) $account['id'], $result['data']['name'], $newEmail, $currentEmail);
            } catch (RuntimeException $e) {
                $this->renderPage($result['data'], ['email' => self::MAIL_FAILED], [], 503);

                return;
            }
            if (!$sent) {
                $this->renderPage($result['data'], ['email' => EmailVerificationController::TOO_MANY_MESSAGE], [], 429);

                return;
            }
        }

        // Liste blanche : seule la colonne `name` change ici. L'adresse ne change qu'à la confirmation du lien.
        $this->db->update('users', ['name' => $result['data']['name']], 'id = ?', [(int) $account['id']]);

        $this->refreshSession((int) $account['id'], $result['data']['name']);
        $this->flash->set(
            $emailChanged
                ? 'Votre profil a été mis à jour. Un lien de confirmation vient d\'être envoyé à ' . $newEmail
                    . ' : votre adresse actuelle (' . $currentEmail . ') reste utilisée jusqu\'à la confirmation.'
                : 'Votre profil a été mis à jour.'
        );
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

        $this->pendingEmail = $this->verifier->pendingAddress((int) $rows[0]['id'], (string) $rows[0]['email']);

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
            'pending_email' => $this->pendingEmail,
            'errors' => $errors,
            'password_errors' => $passwordErrors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
