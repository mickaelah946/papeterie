<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Session;

/**
 * Protection CSRF des formulaires qui modifient des données (voir SECURITY.md).
 * Un jeton secret est gardé dans la session ; le formulaire le renvoie dans un champ caché,
 * et le serveur vérifie qu'il est identique. Un site tiers ne peut pas le deviner.
 */
final class CsrfGuard
{
    private const SESSION_KEY = 'csrf_token';

    /** @var Session */
    private $session;

    public function __construct(Session $session)
    {
        $this->session = $session;
    }

    /**
     * Jeton de la session en cours (créé au premier appel).
     */
    public function token(): string
    {
        $token = $this->session->get(self::SESSION_KEY);

        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $this->session->set(self::SESSION_KEY, $token);
        }

        return $token;
    }

    /**
     * @param mixed $submitted Valeur reçue dans le champ `csrf_token`
     */
    public function isValid($submitted): bool
    {
        $expected = $this->session->get(self::SESSION_KEY);

        return is_string($expected)
            && $expected !== ''
            && is_string($submitted)
            && hash_equals($expected, $submitted);
    }
}
