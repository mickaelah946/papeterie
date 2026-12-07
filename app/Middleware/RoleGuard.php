<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Auth;
use flight\Engine;

/**
 * Gardien d'accès : tout est refusé par défaut, sauf pour les rôles autorisés.
 *
 * Il demande à la classe Auth qui est connecté (l'utilisateur est gardé dans la session).
 *
 * Résultat :
 *  - pas connecté            -> redirection vers /login (code 302) ;
 *  - connecté, mauvais rôle  -> page « Accès refusé » (code 403) ;
 *  - connecté, bon rôle      -> la page s'affiche.
 *
 * Le contrôle se fait côté serveur, à chaque requête : cacher un bouton ne suffit pas.
 */
abstract class RoleGuard
{
    public const ROLE_USER = Auth::ROLE_USER;
    public const ROLE_MANAGER = Auth::ROLE_MANAGER;
    public const ROLE_ADMIN = Auth::ROLE_ADMIN;

    /** @var Engine<object> */
    private $app;

    /** @var Auth */
    private $auth;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app, Auth $auth)
    {
        $this->app = $app;
        $this->auth = $auth;
    }

    /**
     * Rôles autorisés à ouvrir les pages protégées par ce gardien.
     *
     * @return string[]
     */
    abstract protected function allowedRoles(): array;

    /**
     * @param array<string,mixed> $params
     */
    public function before(array $params): void
    {
        // Auth::user() renvoie null si personne n'est connecté, ou si la session contient un rôle inconnu.
        $user = $this->auth->user();

        if ($user === null) {
            $this->app->response()->header('Location', '/login');
            $this->app->halt(302);

            return;
        }

        // Connecté, mais ce rôle n'a pas le droit d'ouvrir cette page.
        if (!in_array($user['role'], $this->allowedRoles(), true)) {
            $this->app->forbidden();
        }
    }
}