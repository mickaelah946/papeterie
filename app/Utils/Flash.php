<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Session;

/**
 * Message de succès affiché une seule fois, après une redirection.
 * Même clé de session que celle utilisée par CustomerController.
 */
final class Flash
{
    private const SESSION_KEY = 'flash_success';

    /** @var Session */
    private $session;

    public function __construct(Session $session)
    {
        $this->session = $session;
    }

    public function set(string $message): void
    {
        $this->session->set(self::SESSION_KEY, $message);
    }

    /**
     * Lit le message puis l'efface : il ne s'affiche qu'une fois.
     */
    public function take(): ?string
    {
        $message = $this->session->get(self::SESSION_KEY);
        if ($message === null) {
            return null;
        }

        $this->session->delete(self::SESSION_KEY);

        return is_string($message) ? $message : null;
    }
}
