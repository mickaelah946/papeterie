<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\PasswordReset;
use App\Utils\Auth;
use App\Utils\Config;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Mailer;
use App\Utils\PasswordResetValidator;
use App\Utils\SecureToken;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;

/**
 * Mot de passe oublié, première partie : la demande du lien.
 *
 * La personne tape son adresse e-mail. Si un compte existe (et qu'elle n'a pas déjà fait trop de demandes), on crée un jeton
 * aléatoire valable 1 heure et on « envoie » le lien par e-mail (simulé : écrit dans app/log/mail.log, voir App\Utils\Mailer).
 * Dans tous les cas, la page répond exactement la même chose : on ne révèle pas quelles adresses ont un compte.
 *
 * Le jeton n'est jamais stocké en clair : la base garde son empreinte SHA-256 (voir App\Utils\SecureToken).
 */
class PasswordResetController
{
    /** Même message que l'adresse ait un compte ou non, que la limite de demandes soit atteinte ou non. */
    public const SENT_MESSAGE = 'Si un compte existe avec cette adresse, un lien de réinitialisation vient d\'être envoyé. Il est valable 1 heure.';

    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';

    /** Page d'arrivée d'une personne déjà connectée (elle n'a rien à réinitialiser). */
    private const HOME_WHEN_LOGGED_IN = '/customers';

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

    /** @var Config */
    private $config;

    /** @var Mailer */
    private $mailer;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, Config $config, Mailer $mailer)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->config = $config;
        $this->mailer = $mailer;
    }

    public function showRequest(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $this->renderRequest('', []);
    }

    public function sendLink(): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $input = $this->app->request()->data->getData();
        $result = PasswordResetValidator::validateRequest($input);

        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderRequest($result['email'], ['form' => self::EXPIRED_FORM], 403);

            return;
        }
        if ($result['errors'] !== []) {
            $this->renderRequest($result['email'], $result['errors'], 422);

            return;
        }

        $rows = $this->db->fetchAll('SELECT id, name, email FROM users WHERE lower(email) = ?', [$result['email']]);
        if (isset($rows[0])) {
            $this->issueLink($rows[0]);
        }

        // Même réponse dans tous les cas : le compte existe, n'existe pas, ou la limite de demandes est atteinte.
        $this->flash->set(self::SENT_MESSAGE);
        $this->app->redirect('/login');
    }

    /**
     * Crée la demande et envoie le lien, sauf si ce compte a déjà fait MAX_REQUESTS demandes dans la dernière heure.
     * La demande et l'e-mail vont ensemble : si l'écriture de l'e-mail échoue, la demande n'est pas gardée.
     *
     * @param array<string, mixed>|Collection $user La ligne du compte (id, name, email)
     */
    private function issueLink($user): void
    {
        $now = $this->now();
        $userId = (int) $user['id'];
        $since = gmdate('Y-m-d\TH:i:s\Z', $now - PasswordReset::LIFETIME_SECONDS);
        if ($this->resets($this->db)->countSince($userId, $since) >= PasswordReset::MAX_REQUESTS) {
            return;
        }

        $token = SecureToken::generate();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + PasswordReset::LIFETIME_SECONDS);
        $body = $this->mailBody((string) $user['name'], $this->linkFor($token));

        $this->db->transaction(function (SimplePdo $db) use ($userId, $token, $expiresAt, $user, $body): void {
            $this->resets($db)->add([
                'user_id' => $userId,
                'token_hash' => SecureToken::hash($token),
                'expires_at' => $expiresAt,
            ]);
            $this->mailer->send((string) $user['email'], 'Réinitialisation de votre mot de passe', $body);
        });
    }

    /**
     * Le lien complet de la page « nouveau mot de passe ». L'adresse du site vient du réglage APP_URL ; s'il est vide
     * (poste de travail), on prend celle de la requête.
     */
    private function linkFor(string $token): string
    {
        $site = $this->config->appUrl();
        if ($site === '') {
            $request = $this->app->request();
            $site = $request->scheme . '://' . $request->host;
        }

        return $site . rtrim($this->config->baseUrl(), '/') . '/reset-password/' . $token;
    }

    private function mailBody(string $name, string $link): string
    {
        return 'Bonjour ' . $name . ",\n\n"
            . "Une demande de réinitialisation du mot de passe de votre compte Papeterie a été faite.\n"
            . "Pour choisir un nouveau mot de passe, ouvrez ce lien (valable 1 heure, il ne sert qu'une seule fois) :\n\n"
            . $link . "\n\n"
            . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message : votre mot de passe ne change pas.\n";
    }

    /**
     * L'heure actuelle (secondes Unix). Méthode à part pour pouvoir fixer l'heure dans les tests.
     */
    protected function now(): int
    {
        return time();
    }

    /**
     * Le modèle des demandes, sur la connexion donnée (celle de la transaction quand il y en a une).
     * Méthode à part pour pouvoir donner un faux modèle dans les tests.
     */
    protected function resets(SimplePdo $db): PasswordReset
    {
        return new PasswordReset($db);
    }

    /**
     * Une personne déjà connectée n'a rien à faire sur cette page : elle change son mot de passe depuis son profil.
     */
    private function redirectIfLoggedIn(): bool
    {
        if (!$this->auth->check()) {
            return false;
        }

        $this->app->redirect(self::HOME_WHEN_LOGGED_IN);

        return true;
    }

    /**
     * @param array<string, string> $errors
     */
    private function renderRequest(string $email, array $errors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/forgot-password', [
            'email' => $email,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }
}
