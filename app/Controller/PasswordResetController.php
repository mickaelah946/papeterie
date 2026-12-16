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
 * Mot de passe oublié : la demande du lien, puis le choix du nouveau mot de passe.
 *
 * 1. La demande (showRequest, sendLink). La personne tape son adresse e-mail. Si un compte existe (et qu'elle n'a pas déjà fait trop de demandes), on crée un jeton
 * aléatoire valable 1 heure et on « envoie » le lien par e-mail (simulé : écrit dans app/log/mail.log, voir App\Utils\Mailer).
 * Dans tous les cas, la page répond exactement la même chose : on ne révèle pas quelles adresses ont un compte.
 *
 * 2. Le nouveau mot de passe (showReset, saveNewPassword). La personne ouvre le lien reçu. Si le jeton est connu, pas expiré
 * et pas encore utilisé, elle choisit un mot de passe. Le jeton est « consommé » par un seul UPDATE conditionnel dans la même
 * transaction que le changement du mot de passe : un lien ne sert qu'une fois, même si le formulaire est envoyé deux fois en
 * même temps. Les autres liens non utilisés du même compte sont annulés. La personne n'est pas connectée automatiquement :
 * elle se connecte avec son nouveau mot de passe.
 *
 * Le jeton n'est jamais stocké en clair : la base garde son empreinte SHA-256 (voir App\Utils\SecureToken).
 */
class PasswordResetController
{
    /** Même message que l'adresse ait un compte ou non, que la limite de demandes soit atteinte ou non. */
    public const SENT_MESSAGE = 'Si un compte existe avec cette adresse, un lien de réinitialisation vient d\'être envoyé. Il est valable 1 heure.';

    /** Message de la page « lien invalide », selon l'état du lien (voir PasswordReset::stateOf). */
    private const LINK_MESSAGES = [
        PasswordReset::STATE_EXPIRED => 'Ce lien a expiré. Un lien n\'est valable que 1 heure.',
        PasswordReset::STATE_USED => 'Ce lien n\'est plus valable : il a déjà servi, ou votre mot de passe a été changé depuis. Un lien ne sert qu\'une seule fois.',
        PasswordReset::STATE_UNKNOWN => 'Ce lien n\'est pas valide. Vérifiez que l\'adresse est copiée en entier, ou demandez un nouveau lien.',
    ];

    /** Message affiché après le changement du mot de passe. */
    public const CHANGED_MESSAGE = 'Votre mot de passe a été changé. Vous pouvez maintenant vous connecter.';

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
     * Page du nouveau mot de passe, ouverte avec le lien reçu par e-mail.
     */
    public function showReset(string $token): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $link = $this->findLink($token);
        if ($link['state'] !== PasswordReset::STATE_USABLE) {
            $this->renderInvalid($link['state']);

            return;
        }

        $this->renderReset($token, []);
    }

    /**
     * Enregistre le nouveau mot de passe. Les tests se font dans cet ordre : lien utilisable, jeton de formulaire,
     * règles du mot de passe. Tant qu'une erreur reste à corriger, le lien n'est pas consommé.
     */
    public function saveNewPassword(string $token): void
    {
        if ($this->redirectIfLoggedIn()) {
            return;
        }

        $link = $this->findLink($token);
        $row = $link['row'];
        if ($link['state'] !== PasswordReset::STATE_USABLE || $row === null) {
            $this->renderInvalid($link['state']);

            return;
        }

        $accounts = $this->db->fetchAll('SELECT id, email FROM users WHERE id = ?', [(int) $row['user_id']]);
        if (!isset($accounts[0])) {
            $this->renderInvalid(PasswordReset::STATE_UNKNOWN);

            return;
        }
        $userId = (int) $accounts[0]['id'];

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderReset($token, ['form' => self::EXPIRED_FORM], 403);

            return;
        }

        $result = PasswordResetValidator::validateNewPassword($input, (string) $accounts[0]['email']);
        if ($result['errors'] !== []) {
            $this->renderReset($token, $result['errors'], 422);

            return;
        }

        // Le hachage est lent (voulu) : on le fait avant la transaction, pour ne pas garder la base bloquée pendant ce temps.
        $hash = password_hash($result['password'], PASSWORD_DEFAULT);
        $now = $this->nowIso();
        $resetId = (int) $row['id'];

        $done = $this->db->transaction(function (SimplePdo $db) use ($resetId, $userId, $hash, $now): bool {
            $resets = $this->resets($db);
            // Un seul des deux envois simultanés obtient 1 : l'autre n'écrit rien du tout.
            if ($resets->consume($resetId, $now) !== 1) {
                return false;
            }
            $db->update('users', ['password_hash' => $hash], 'id = ?', [$userId]);
            $resets->invalidateUnusedOf($userId, $now);

            return true;
        });
        if ($done !== true) {
            $this->renderInvalid(PasswordReset::STATE_USED);

            return;
        }

        $this->flash->set(self::CHANGED_MESSAGE);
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
     * Retrouve le lien reçu et dit s'il peut servir.
     *
     * @return array{state: string, row: array<string, mixed>|null}
     */
    private function findLink(string $token): array
    {
        $row = $this->resets($this->db)->findByToken($token);

        return ['state' => PasswordReset::stateOf($row, $this->nowIso()), 'row' => $row];
    }

    /**
     * L'heure actuelle au format des dates de la base (ISO 8601, UTC).
     */
    private function nowIso(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $this->now());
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
     * Les pages qui contiennent le jeton dans leur adresse ne doivent ni être gardées en mémoire par le navigateur,
     * ni envoyer cette adresse à un autre site (en-tête Referer).
     */
    private function protectTokenPage(): void
    {
        $response = $this->app->response();
        $response->header('Cache-Control', 'no-store');
        $response->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * @param array<string, string> $errors
     */
    private function renderReset(string $token, array $errors, int $status = 200): void
    {
        $this->protectTokenPage();
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/reset-password', [
            'token' => $token,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }

    /**
     * Page « lien invalide » : code 410 (le lien existait ou n'a jamais existé, il ne marchera plus).
     */
    private function renderInvalid(string $state): void
    {
        $this->protectTokenPage();
        $this->app->response()->status(410);

        $this->app->render('auth/reset-link-invalid', [
            'message' => self::LINK_MESSAGES[$state] ?? self::LINK_MESSAGES[PasswordReset::STATE_UNKNOWN],
        ]);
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
