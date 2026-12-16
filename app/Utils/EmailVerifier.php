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
     * @param string $name  le nom de la personne (pour « Bonjour … »)
     * @param string $email l'adresse à vérifier (celle du compte, ou la nouvelle adresse)
     *
     * @return bool true si un e-mail est parti, false si la limite de demandes est atteinte (rien n'est écrit)
     *
     * @throws RuntimeException si l'e-mail ne peut pas être écrit
     */
    public function sendLink(int $userId, string $name, string $email): bool
    {
        $now = $this->now();
        $since = gmdate('Y-m-d\TH:i:s\Z', $now - EmailVerification::WINDOW_SECONDS);
        if ($this->verifications($this->db)->countSince($userId, $since) >= EmailVerification::MAX_REQUESTS) {
            return false;
        }

        $token = SecureToken::generate();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $now + EmailVerification::LIFETIME_SECONDS);
        $body = $this->mailBody($name, SiteLink::to($this->app, $this->config, 'verify-email/' . $token));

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

    private function mailBody(string $name, string $link): string
    {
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
