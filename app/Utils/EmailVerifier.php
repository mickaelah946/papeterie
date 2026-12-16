<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\EmailVerification;
use flight\database\SimplePdo;
use flight\Engine;
use RuntimeException;

/**
 * Envoie un lien de vérification d'adresse e-mail : crée le jeton, écrit son empreinte dans `email_verifications`
 * et « envoie » le lien (e-mail simulé : App\Utils\Mailer l'écrit dans app/log/mail.log).
 *
 * Utilisé à l'inscription, quand la personne demande un nouveau lien, et quand elle change d'adresse.
 * Le jeton n'est jamais stocké en clair : la base garde son empreinte SHA-256 (voir App\Utils\SecureToken).
 */
class EmailVerifier
{
    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Config */
    private $config;

    /** @var Mailer */
    private $mailer;

    public function __construct(Engine $app, SimplePdo $db, Config $config, Mailer $mailer)
    {
        $this->app = $app;
        $this->db = $db;
        $this->config = $config;
        $this->mailer = $mailer;
    }

    /**
     * Envoie un lien de vérification pour cette adresse, sauf si ce compte a déjà fait MAX_REQUESTS demandes dans la dernière heure.
     * La demande et l'e-mail vont ensemble : si l'écriture de l'e-mail échoue, la demande n'est pas gardée.
     *
     * @param string      $name         le nom de la personne (pour « Bonjour … »)
     * @param string      $email        l'adresse à vérifier (celle du compte, ou la nouvelle adresse)
     * @param string|null $currentEmail l'adresse actuelle du compte, seulement pour un CHANGEMENT d'adresse : l'e-mail le dit clairement,
     *                                  pour que la personne qui reçoit le lien sache à quel compte la nouvelle adresse sera liée
     *
     * @return bool true si un e-mail est parti, false si la limite de demandes est atteinte (rien n'est écrit)
     *
     * @throws RuntimeException si l'e-mail ne peut pas être écrit
     */
    public function sendLink(int $userId, string $name, string $email, ?string $currentEmail = null): bool
    {
        $now = $this->now();
        $since = gmdate('Y-m-d\TH:i:s\Z', $now - EmailVerification::WINDOW_SECONDS);
        if ($this->verifications($this->db)->countSince($userId, $since) >= EmailVerification::MAX_REQUESTS) {
            return false;
        }

        $token = SecureToken::generate();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + EmailVerification::LIFETIME_SECONDS);
        $body = $this->mailBody($name, SiteLink::to($this->app, $this->config, 'verify-email/' . $token), $currentEmail);

        $this->db->transaction(function (SimplePdo $db) use ($userId, $email, $token, $expiresAt, $body): void {
            $this->verifications($db)->add([
                'user_id' => $userId,
                'email' => $email,
                'token_hash' => SecureToken::hash($token),
                'expires_at' => $expiresAt,
            ]);
            $this->mailer->send($email, 'Vérification de votre adresse e-mail', $body);
        });

        return true;
    }

    /**
     * La nouvelle adresse en attente de confirmation pour ce compte, ou null s'il n'y en a pas.
     */
    public function pendingAddress(int $userId, string $currentEmail): ?string
    {
        return $this->verifications($this->db)->pendingAddress($userId, $currentEmail, gmdate('Y-m-d\TH:i:s\Z', $this->now()));
    }

    private function mailBody(string $name, string $link, ?string $currentEmail): string
    {
        if ($currentEmail !== null) {
            return 'Bonjour ' . $name . ",\n\n"
                . 'Vous avez demandé à remplacer l\'adresse e-mail de votre compte (actuellement ' . $currentEmail . ") par cette adresse.\n"
                . "Pour confirmer que cette nouvelle adresse est bien la vôtre, ouvrez ce lien (valable 24 heures, il ne sert qu'une seule fois) :\n\n"
                . $link . "\n\n"
                . "Tant que vous n'avez pas confirmé, votre adresse actuelle reste utilisée.\n"
                . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message : rien ne changera.\n";
        }

        return 'Bonjour ' . $name . ",\n\n"
            . "Pour confirmer que cette adresse e-mail est bien la vôtre, ouvrez ce lien (valable 24 heures, il ne sert qu'une seule fois) :\n\n"
            . $link . "\n\n"
            . "Si vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n";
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
}
