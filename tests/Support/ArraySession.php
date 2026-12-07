<?php

declare(strict_types=1);

namespace Tests\Support;

use flight\Session;

/**
 * Session de test : garde tout en mémoire, sans cookie ni fichier.
 */
final class ArraySession extends Session
{
    /** @var array<string, mixed> */
    private $store = [];

    public function __construct()
    {
        // Volontairement vide : on ne démarre pas la vraie session PHP.
    }

    public function get(string $key, $default = null)
    {
        return $this->store[$key] ?? $default;
    }

    public function set(string $key, $value): self
    {
        $this->store[$key] = $value;

        return $this;
    }

    public function delete(string $key): self
    {
        unset($this->store[$key]);

        return $this;
    }
}
