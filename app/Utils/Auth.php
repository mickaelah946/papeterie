<?php

declare(strict_types=1);

namespace App\Utils;

use flight\Session;

/**
 * Qui est connecté ? L'utilisateur est gardé dans la session (jamais le mot de passe).
 *
 * Les 4 profils de l'application :
 *   - visiteur       : personne n'est connecté (rien n'est stocké en session)
 *   - utilisateur    : compte créé par l'inscription
 *   - gestionnaire   : attribué par un administrateur
 *   - administrateur : attribué par un administrateur
 * Les 3 derniers sont les valeurs de la colonne users.role (voir database/schema.sql).
 */
final class Auth
{
    public const ROLE_VISITOR = 'visiteur';
    public const ROLE_USER = 'utilisateur';
    public const ROLE_MANAGER = 'gestionnaire';
    public const ROLE_ADMIN = 'administrateur';

    /** Rôles qu'un compte enregistré peut avoir. */
    public const ACCOUNT_ROLES = [self::ROLE_USER, self::ROLE_MANAGER, self::ROLE_ADMIN];

    private const SESSION_KEY = 'user';

    /** @var Session */
    private $session;

    public function __construct(Session $session)
    {
        $this->session = $session;
    }

    /**
     * L'utilisateur connecté, ou null pour un visiteur.
     *
     * @return array{id: int, name: string, role: string}|null
     */
    public function user(): ?array
    {
        $user = $this->session->get(self::SESSION_KEY);

        if (
            !is_array($user)
            || !isset($user['id'], $user['name'], $user['role'])
            || !is_int($user['id'])
            || !is_string($user['name'])
            || !is_string($user['role'])
            || !in_array($user['role'], self::ACCOUNT_ROLES, true)
        ) {
            return null;
        }

        return ['id' => $user['id'], 'name' => $user['name'], 'role' => $user['role']];
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Profil courant : un des 4 rôles, « visiteur » si personne n'est connecté.
     */
    public function role(): string
    {
        $user = $this->user();

        return $user !== null ? $user['role'] : self::ROLE_VISITOR;
    }

    /**
     * Ouvre la session de l'utilisateur. Le numéro de session change (protection contre la fixation de session).
     */
    public function login(int $id, string $name, string $role): void
    {
        $this->session->regenerate(true);
        $this->session->set(self::SESSION_KEY, ['id' => $id, 'name' => $name, 'role' => $role]);
    }

    /**
     * Ferme la session : toutes les données sont effacées et le numéro de session change.
     */
    public function logout(): void
    {
        $this->session->clear();
        $this->session->regenerate(true);
    }
}
