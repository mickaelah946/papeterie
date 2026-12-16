<?php

declare(strict_types=1);

namespace App\Controller;

use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use App\Utils\RegistrationValidator;
use flight\database\SimplePdo;
use flight\Engine;
use PDOException;
use RuntimeException;

/**
 * Inscription, connexion et déconnexion (étape 7).
 */
class AuthController
{
    /** Message volontairement identique que l'e-mail soit inconnu ou le mot de passe faux. */
    private const BAD_CREDENTIALS = 'Adresse e-mail ou mot de passe incorrect.';
    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';

    /** Page d'arrivée après une connexion ou une inscription. */
    private const HOME_AFTER_LOGIN = '/customers';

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

    /** @var EmailVerifier */
    private $verifier;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, AuditLog $audit, EmailVerifier $verifier)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->audit = $audit;
        $this->verifier = $verifier;
    }

    // ------------------------------------------------------------------
    // Inscription
    // ------------------------------------------------------------------

    public function showRegister(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $this->renderRegister(['name' => '', 'email' => ''], []);
    }

    public function register(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $input = $this->app->request()->data->getData();
        $result = RegistrationValidator::validate($input);
        // Le mot de passe n'est jamais renvoyé dans la page : seuls le nom et l'e-mail sont réaffichés.
        $values = ['name' => $result['data']['name'], 'email' => $result['data']['email']];

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderRegister($values, ['form' => self::EXPIRED_FORM], 403);

            return;
        }

        $errors = $result['errors'];
        if (!isset($errors['email']) && $this->emailExists($result['data']['email'])) {
            $errors['email'] = 'Cette adresse e-mail est déjà utilisée.';
        }
        if ($errors !== []) {
            $this->renderRegister($values, $errors, 422);

            return;
        }

        // Le rôle est imposé ici : jamais lu dans le formulaire, sinon n'importe qui se déclarerait administrateur.
        $role = Auth::ROLE_USER;

        try {
            $id = $this->db->insert('users', [
                'name' => $result['data']['name'],
                'email' => $result['data']['email'],
                'password_hash' => password_hash($result['data']['password'], PASSWORD_DEFAULT),
                'role' => $role,
            ]);
        } catch (PDOException $e) {
            // Deux inscriptions simultanées avec le même e-mail : la contrainte UNIQUE de la base arrête la seconde.
            $this->renderRegister($values, ['email' => 'Cette adresse e-mail est déjà utilisée.'], 422);

            return;
        }

        // Le lien de vérification de l'adresse est envoyé tout de suite. Si l'e-mail ne peut pas être écrit, le compte existe quand même :
        // la personne le sait et pourra demander un nouveau lien depuis la page « Mon adresse e-mail ».
        try {
            $this->verifier->sendLink((int) $id, $result['data']['name'], $result['data']['email']);
            $verification = ' Un e-mail vient de vous être envoyé pour vérifier votre adresse (lien valable 24 heures).';
        } catch (RuntimeException $e) {
            $verification = ' L\'e-mail de vérification n\'a pas pu être envoyé : demandez un nouveau lien depuis la page « Mon adresse e-mail ».';
        }

        $this->auth->login((int) $id, $result['data']['name'], $role);
        $this->flash->set('Bienvenue ' . $result['data']['name'] . ' ! Votre compte a été créé.' . $verification);
        $this->app->redirect(self::HOME_AFTER_LOGIN);
    }

    // ------------------------------------------------------------------
    // Connexion
    // ------------------------------------------------------------------

    public function showLogin(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $this->renderLogin('', null);
    }

    public function login(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $input = $this->app->request()->data->getData();
        $email = mb_strtolower(isset($input['email']) && is_string($input['email']) ? trim($input['email']) : '');
        $password = isset($input['password']) && is_string($input['password']) ? $input['password'] : '';

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderLogin($email, self::EXPIRED_FORM, 403);

            return;
        }

        if ($email === '' || $password === '') {
            $this->renderLogin($email, 'Saisissez votre adresse e-mail et votre mot de passe.', 422);

            return;
        }

        $rows = $this->db->fetchAll(
            'SELECT id, name, password_hash, role FROM users WHERE lower(email) = ?',
            [$email]
        );
        $user = $rows[0] ?? null;

        if ($user === null) {
            // Même durée de calcul que pour un vrai compte : on ne révèle pas si l'e-mail existe.
            password_hash($password, PASSWORD_DEFAULT);
            $this->recordFailedLogin($email, null);
            $this->renderLogin($email, self::BAD_CREDENTIALS, 401);

            return;
        }

        $hash = (string) $user['password_hash'];
        $role = (string) $user['role'];
        if (!password_verify($password, $hash) || !in_array($role, Auth::ACCOUNT_ROLES, true)) {
            $this->recordFailedLogin($email, (int) $user['id']);
            $this->renderLogin($email, self::BAD_CREDENTIALS, 401);

            return;
        }

        // L'algorithme de hachage par défaut de PHP a pu évoluer depuis l'inscription : on met le hash à jour.
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $this->db->update(
                'users',
                ['password_hash' => password_hash($password, PASSWORD_DEFAULT)],
                'id = ?',
                [(int) $user['id']]
            );
        }

        $this->auth->login((int) $user['id'], (string) $user['name'], $role);
        $this->flash->set('Bonjour ' . (string) $user['name'] . ', vous êtes connecté.');
        $this->app->redirect(self::HOME_AFTER_LOGIN);
    }

    // ------------------------------------------------------------------
    // Déconnexion
    // ------------------------------------------------------------------

    public function logout(): void
    {
        $input = $this->app->request()->data->getData();

        // Sans jeton valide (formulaire d'un autre site), on ne déconnecte pas.
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->app->redirect('/');

            return;
        }

        $this->auth->logout();
        $this->flash->set('Vous êtes déconnecté.');
        $this->app->redirect('/login');
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /**
     * Un utilisateur déjà connecté n'a rien à faire sur les pages de connexion et d'inscription.
     */
    private function redirectIfLoggedIn(): bool
    {
        if (!$this->auth->check()) {
            return false;
        }

        $this->app->redirect(self::HOME_AFTER_LOGIN);

        return true;
    }

    /**
     * Note une connexion échouée dans le journal : personne n'est connecté, et le compte visé est indiqué s'il existe.
     *
     * L'adresse saisie est notée seulement si elle a la forme d'une adresse e-mail : un mot de passe tapé par
     * erreur dans ce champ n'entre jamais dans le journal. Le mot de passe saisi n'est jamais noté.
     */
    private function recordFailedLogin(string $email, ?int $accountId): void
    {
        $looksLikeAnEmail = mb_strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

        $this->audit->record(
            AuditLog::LOGIN_FAILED,
            null,
            $accountId !== null ? AuditLog::TARGET_USER : null,
            $accountId,
            $looksLikeAnEmail ? 'E-mail saisi : ' . $email : 'E-mail saisi : adresse non valide'
        );
    }

    private function emailExists(string $email): bool
    {
        return $this->db->fetchAll('SELECT id FROM users WHERE lower(email) = ?', [$email]) !== [];
    }

    /**
     * @param array{name: string, email: string} $values
     * @param array<string, string> $errors
     */
    private function renderRegister(array $values, array $errors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/register', [
            'values' => $values,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }

    private function renderLogin(string $email, ?string $error, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/login', [
            'email' => $email,
            'error' => $error,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
