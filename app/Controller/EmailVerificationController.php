<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\EmailVerification;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use DomainException;
use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;
use PDOException;

/**
 * Vérification de l'adresse e-mail : la personne prouve que l'adresse est bien la sienne en ouvrant un lien reçu par e-mail.
 *
 * 1. La page d'état (showStatus) dit si l'adresse est vérifiée et permet de redemander un lien (resend).
 * 2. Le lien reçu ouvre une page de confirmation (showConfirm) ; le bouton « Confirmer » (confirm) vérifie l'adresse.
 *    Ouvrir le lien ne change rien : seule la confirmation (un POST avec jeton CSRF) écrit. Ainsi un logiciel qui ouvre les liens
 *    des e-mails à l'avance (antivirus, aperçu) ne peut pas vérifier l'adresse à la place de la personne.
 *
 * Le lien ne sert qu'une fois (un seul UPDATE conditionnel, dans la même transaction que l'écriture de email_verified_at)
 * et vaut 24 heures. Le jeton n'est jamais stocké en clair : la base garde son empreinte SHA-256.
 *
 * Changement d'adresse : le lien est envoyé à la NOUVELLE adresse (voir ProfileController). L'ancienne reste dans `users.email`
 * jusqu'à la confirmation ; à la confirmation, la nouvelle la remplace et devient l'adresse vérifiée.
 */
class EmailVerificationController
{
    /** Message de la page « lien invalide », selon l'état du lien (voir OneTimeToken::stateOf). */
    private const LINK_MESSAGES = [
        EmailVerification::STATE_EXPIRED => 'Ce lien a expiré. Un lien de vérification n\'est valable que 24 heures.',
        EmailVerification::STATE_USED => 'Ce lien n\'est plus valable : il a déjà servi. Un lien ne sert qu\'une seule fois.',
        EmailVerification::STATE_UNKNOWN => 'Ce lien n\'est pas valide. Vérifiez que l\'adresse est copiée en entier, ou demandez un nouveau lien.',
    ];

    public const VERIFIED_MESSAGE = 'Votre adresse e-mail est vérifiée.';
    public const ALREADY_VERIFIED_MESSAGE = 'Votre adresse e-mail est déjà vérifiée.';
    public const TOO_MANY_MESSAGE = 'Vous avez déjà demandé 3 liens dans la dernière heure. Réessayez un peu plus tard.';
    public const TAKEN_MESSAGE = 'Cette adresse e-mail est maintenant utilisée par un autre compte : elle ne peut pas être confirmée.';

    private const EXPIRED_FORM = 'Le formulaire a expiré. Veuillez le renvoyer.';

    /** État propre à ce contrôleur : la nouvelle adresse est déjà prise par un autre compte (pas un état du lien lui-même). */
    private const STATE_TAKEN = 'taken';

    /** Page d'arrivée d'une personne connectée, une fois l'adresse vérifiée. */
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

    /** @var EmailVerifier */
    private $verifier;

    public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, EmailVerifier $verifier)
    {
        $this->app = $app;
        $this->db = $db;
        $this->auth = $auth;
        $this->flash = $flash;
        $this->csrf = $csrf;
        $this->verifier = $verifier;
    }

    // ------------------------------------------------------------------
    // Page d'état et nouveau lien (il faut être connecté)
    // ------------------------------------------------------------------

    public function showStatus(): void
    {
        $account = $this->currentAccount();
        if ($account === null) {
            return;
        }

        $this->renderStatus($account, []);
    }

    public function resend(): void
    {
        $account = $this->currentAccount();
        if ($account === null) {
            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderStatus($account, ['form' => self::EXPIRED_FORM], 403);

            return;
        }

        // Une nouvelle adresse attend sa confirmation : c'est à elle qu'on renvoie le lien. Sinon, à l'adresse du compte, si elle n'est pas vérifiée.
        $pending = $this->verifier->pendingAddress((int) $account['id'], (string) $account['email']);
        if ($pending === null && $account['email_verified_at'] !== null) {
            $this->flash->set(self::ALREADY_VERIFIED_MESSAGE);
            $this->app->redirect('/verify-email');

            return;
        }

        $target = $pending ?? (string) $account['email'];
        // La personne est connectée : on peut lui dire franchement que la limite est atteinte.
        if (!$this->verifier->sendLink((int) $account['id'], (string) $account['name'], $target, $pending === null ? null : (string) $account['email'])) {
            $this->renderStatus($account, ['form' => self::TOO_MANY_MESSAGE], 429);

            return;
        }

        $this->flash->set('Un nouveau lien vient d\'être envoyé à ' . $target . '. Il est valable 24 heures.');
        $this->app->redirect('/verify-email');
    }

    // ------------------------------------------------------------------
    // Le lien reçu par e-mail (public : on peut l'ouvrir sans être connecté)
    // ------------------------------------------------------------------

    public function showConfirm(string $token): void
    {
        $link = $this->findLink($token);
        if ($link['state'] !== EmailVerification::STATE_USABLE || $link['row'] === null) {
            $this->renderInvalid($link['state']);

            return;
        }

        $account = $this->accountOf((int) $link['row']['user_id']);
        if ($account === null) {
            $this->renderInvalid(EmailVerification::STATE_UNKNOWN);

            return;
        }

        $this->renderConfirm($token, (string) $link['row']['email'], $account, []);
    }

    public function confirm(string $token): void
    {
        $link = $this->findLink($token);
        $row = $link['row'];
        if ($link['state'] !== EmailVerification::STATE_USABLE || $row === null) {
            $this->renderInvalid($link['state']);

            return;
        }

        $account = $this->accountOf((int) $row['user_id']);
        if ($account === null) {
            $this->renderInvalid(EmailVerification::STATE_UNKNOWN);

            return;
        }

        $input = $this->app->request()->data->getData();
        if (!$this->csrf->isValid($input['csrf_token'] ?? null)) {
            $this->renderConfirm($token, (string) $row['email'], $account, ['form' => self::EXPIRED_FORM], 403);

            return;
        }

        $now = $this->nowIso();
        $userId = (int) $row['user_id'];
        $email = strtolower((string) $row['email']);
        $accountEmail = strtolower((string) $account['email']);
        $linkId = (int) $row['id'];

        try {
            $done = $this->db->transaction(function (SimplePdo $db) use ($linkId, $userId, $email, $accountEmail, $now): bool {
                $links = $this->verifications($db);
                // Un seul des deux envois simultanés obtient 1 : l'autre n'écrit rien du tout.
                if ($links->consume($linkId, $now) !== 1) {
                    return false;
                }
                // Une seule écriture pour les deux cas. Adresse du compte = adresse du lien : on la marque vérifiée.
                // Adresse du lien différente (changement d'adresse) : la nouvelle remplace l'ancienne, et elle est vérifiée puisqu'on vient de la confirmer.
                // La condition sur l'adresse actuelle du compte refuse l'écriture si le compte a changé entre-temps.
                if ($db->update('users', ['email' => $email, 'email_verified_at' => $now], 'id = ? AND lower(email) = ?', [$userId, $accountEmail]) !== 1) {
                    throw new DomainException('adresse du compte différente de celle lue au début');
                }
                // Adresse nouvelle : les liens de l'ancienne adresse et des autres demandes n'ont plus de sens, on les annule tous.
                // Même adresse : on annule seulement les doublons ; un changement d'adresse en attente reste possible.
                if ($email !== $accountEmail) {
                    $links->invalidateUnusedOf($userId, $now);
                } else {
                    $links->invalidateUnusedFor($userId, $email, $now);
                }

                return true;
            });
        } catch (DomainException $e) {
            // La transaction est annulée : le lien n'est pas consommé, mais il ne servira plus à rien.
            $this->renderInvalid(EmailVerification::STATE_UNKNOWN);

            return;
        } catch (PDOException $e) {
            // Une autre personne a pris cette adresse depuis la demande : la contrainte UNIQUE de la base arrête l'écriture, tout est annulé.
            // Toute autre erreur de la base est une vraie panne : elle remonte.
            if (strpos($e->getMessage(), 'users.email') === false) {
                throw $e;
            }
            $this->renderInvalid(self::STATE_TAKEN, 409);

            return;
        }
        if ($done !== true) {
            $this->renderInvalid(EmailVerification::STATE_USED);

            return;
        }

        $this->flash->set(self::VERIFIED_MESSAGE);
        $this->app->redirect($this->auth->check() ? self::HOME_WHEN_LOGGED_IN : '/login');
    }

    // ------------------------------------------------------------------
    // Aides
    // ------------------------------------------------------------------

    /**
     * Retrouve le lien reçu et dit s'il peut servir.
     *
     * @return array{state: string, row: array<string, mixed>|null}
     */
    private function findLink(string $token): array
    {
        $row = $this->verifications($this->db)->findByToken($token);

        return ['state' => EmailVerification::stateOf($row, $this->nowIso()), 'row' => $row];
    }

    /**
     * Le compte à qui appartient le lien (nom et adresse actuelle), ou null s'il n'existe plus.
     *
     * @return array{name: string, email: string}|null
     */
    private function accountOf(int $userId): ?array
    {
        $rows = $this->db->fetchAll('SELECT name, email FROM users WHERE id = ?', [$userId]);
        if (!isset($rows[0])) {
            return null;
        }
        $row = $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];

        return ['name' => (string) $row['name'], 'email' => (string) $row['email']];
    }

    /**
     * Le compte de la personne connectée, relu dans la base. Sinon on la renvoie vers la connexion.
     *
     * @return array<string, mixed>|null
     */
    private function currentAccount(): ?array
    {
        $user = $this->auth->user();
        if ($user === null) {
            $this->app->redirect('/login');

            return null;
        }

        $rows = $this->db->fetchAll('SELECT id, name, email, email_verified_at FROM users WHERE id = ?', [$user['id']]);
        if (!isset($rows[0])) {
            $this->app->redirect('/login');

            return null;
        }

        return $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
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
     * Le modèle des liens, sur la connexion donnée (celle de la transaction quand il y en a une).
     * Méthode à part pour pouvoir donner un faux modèle dans les tests.
     */
    protected function verifications(SimplePdo $db): EmailVerification
    {
        return new EmailVerification($db);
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
     * @param array<string, mixed>  $account
     * @param array<string, string> $errors
     */
    private function renderStatus(array $account, array $errors, int $status = 200): void
    {
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/verify-email', [
            'email' => (string) $account['email'],
            'pending_email' => $this->verifier->pendingAddress((int) $account['id'], (string) $account['email']),
            'verified' => $account['email_verified_at'] !== null,
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }

    /**
     * @param array{name: string, email: string} $account le compte à qui appartient le lien
     * @param array<string, string>              $errors
     */
    private function renderConfirm(string $token, string $email, array $account, array $errors, int $status = 200): void
    {
        $this->protectTokenPage();
        if ($status !== 200) {
            $this->app->response()->status($status);
        }

        $this->app->render('auth/verify-email-confirm', [
            'token' => $token,
            'email' => $email,
            'change' => strtolower($email) !== strtolower($account['email']),
            'account_name' => $account['name'],
            'account_email' => $account['email'],
            'errors' => $errors,
            'csrf_token' => $this->csrf->token(),
        ]);
    }

    /**
     * Page « lien invalide » : code 410 (le lien existait ou n'a jamais existé, il ne marchera plus), ou 409 quand la nouvelle adresse est prise.
     */
    private function renderInvalid(string $state, int $status = 410): void
    {
        $this->protectTokenPage();
        $this->app->response()->status($status);

        $this->app->render('auth/verify-link-invalid', [
            'message' => $state === self::STATE_TAKEN
                ? self::TAKEN_MESSAGE
                : (self::LINK_MESSAGES[$state] ?? self::LINK_MESSAGES[EmailVerification::STATE_UNKNOWN]),
        ]);
    }
}
