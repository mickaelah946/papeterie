<?php

declare(strict_types=1);

namespace App\Utils;

use RuntimeException;

/**
 * Envoi d'e-mails SIMULÉ : aucun message ne part vraiment, chaque e-mail est écrit dans un fichier (app/log/mail.log).
 *
 * Pourquoi : le projet tourne sur un poste de travail, sans serveur d'e-mail. Pour essayer « mot de passe oublié », on ouvre
 * le fichier et on copie le lien. Pour envoyer de vrais e-mails plus tard, il suffira de remplacer le contenu de send()
 * (le reste de l'application ne change pas).
 *
 * Attention : le fichier contient les liens en clair. Il est ignoré par Git (dossier app/log/) et ne doit jamais être publié.
 */
class Mailer
{
    /** @var string */
    private $file;

    /**
     * @param string|null $file Fichier où écrire les messages (par défaut app/log/mail.log)
     */
    public function __construct(?string $file = null)
    {
        $this->file = $file ?? dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'mail.log';
    }

    /**
     * « Envoie » un message : l'ajoute à la fin du fichier.
     *
     * @throws RuntimeException si le fichier ne peut pas être écrit
     */
    public function send(string $to, string $subject, string $body): void
    {
        $entry = str_repeat('=', 64) . "\n"
            . 'Date  : ' . gmdate('Y-m-d\TH:i:s\Z') . "\n"
            . 'À     : ' . self::oneLine($to) . "\n"
            . 'Objet : ' . self::oneLine($subject) . "\n"
            . str_repeat('-', 64) . "\n"
            . rtrim($body) . "\n\n";

        $folder = dirname($this->file);
        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new RuntimeException('Impossible de créer le dossier des e-mails : ' . $folder);
        }
        if (file_put_contents($this->file, $entry, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Impossible d\'écrire l\'e-mail dans ' . $this->file);
        }
    }

    /**
     * Une valeur d'en-tête sur une seule ligne : un retour à la ligne ne peut pas fabriquer un faux en-tête.
     */
    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/[\r\n]+/', ' ', $value));
    }
}
