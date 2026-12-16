<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Jeton aléatoire pour les liens envoyés par e-mail (mot de passe oublié, vérification de l'adresse).
 *
 * Le jeton en clair n'existe que dans le lien de l'e-mail. La base ne garde que son empreinte (SHA-256) : si quelqu'un lit
 * la base, il ne peut pas reconstituer les liens. SHA-256 suffit ici (et pas password_hash) : le jeton est aléatoire sur
 * 256 bits, on ne peut pas le deviner, et on doit pouvoir retrouver la ligne à partir du lien.
 */
final class SecureToken
{
    /** Nombre d'octets aléatoires : 32 octets = 256 bits, écrits en 64 caractères hexadécimaux. */
    public const BYTES = 32;

    /**
     * Un jeton neuf, imprévisible (random_bytes utilise le générateur sûr du système).
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(self::BYTES));
    }

    /**
     * L'empreinte à stocker dans la base pour ce jeton.
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Vrai si le texte a la forme d'un jeton (64 caractères hexadécimaux en minuscules).
     * Sert à refuser tout de suite un lien fabriqué à la main, sans interroger la base.
     * `\z` (vraie fin du texte) et non `$` : `$` accepterait aussi un retour à la ligne en trop à la fin.
     */
    public static function looksValid(string $token): bool
    {
        return preg_match('/^[0-9a-f]{' . (self::BYTES * 2) . '}\z/', $token) === 1;
    }
}
