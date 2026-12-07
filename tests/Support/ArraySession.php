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

    /** @var int Nombre de fois où le numéro de session a changé. */
    public $regenerations = 0;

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

    public function clear(): self
    {
        $this->store = [];

        return $this;
    }

    public function regenerate(bool $deleteOldFile = false): self
    {
        $this->regenerations++;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getAll(): array
    {
        return $this->store;
    }
}
