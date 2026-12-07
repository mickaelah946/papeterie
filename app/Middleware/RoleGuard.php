<?php

declare(strict_types=1);

namespace App\Middleware;

use flight\Engine;
use flight\Session;

/**
 * Gardien d'accès : tout est refusé par défaut, sauf pour les rôles autorisés.
 *
 * Il lit deux valeurs dans la session, écrites par la connexion :
 *  - user_id : l'identifiant de l'utilisateur connecté ;
 *  - role    : « utilisateur », « gestionnaire » ou « administrateur ».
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
    public const SESSION_USER_ID = 'user_id';
    public const SESSION_ROLE = 'role';

    public const ROLE_USER = 'utilisateur';
    public const ROLE_MANAGER = 'gestionnaire';
    public const ROLE_ADMIN = 'administrateur';

    /** @var Engine<object> */
    private $app;

    /** @var Session */
    private $session;

    /**
     * @param Engine<object> $app
     */
    public function __construct(Engine $app, Session $session)
    {
        $this->app = $app;
        $this->session = $session;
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
        $userId = $this->session->get(self::SESSION_USER_ID);
        $role = $this->session->get(self::SESSION_ROLE);

        // Pas connecté (ou session incomplète) : on envoie vers la connexion.
        if ($userId === null || !is_string($role)) {
            $this->app->response()->header('Location', '/login');
            $this->app->halt(302);

            return;
        }

        // Connecté, mais ce rôle n'a pas le droit d'ouvrir cette page.
        if (!in_array($role, $this->allowedRoles(), true)) {
            $this->app->forbidden();
        }
    }
}