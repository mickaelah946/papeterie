<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Utils\Auth;
use App\Utils\EmailStatus;
use flight\Engine;
use Twig\Environment;

/**
 * Créer et modifier des commandes demande une adresse e-mail vérifiée.
 *
 * Règle retenue : on peut se connecter, consulter l'application et gérer son profil sans avoir vérifié son adresse,
 * mais pas créer ni modifier de commande (ni changer leur statut). Un compte créé avec une adresse fausse ou qui n'est pas
 * à la personne (faute de frappe, adresse d'un tiers) ne peut donc pas saisir de commande.
 *
 * Résultat :
 *  - pas connecté            -> redirection vers /login (code 302), comme les autres gardes ;
 *  - adresse non vérifiée    -> page « Adresse e-mail à vérifier » (code 403) ;
 *  - adresse vérifiée        -> la page s'affiche.
 *
 * L'état de la vérification est relu dans la base à chaque requête (EmailStatus) : cacher un bouton ne suffit pas.
 * Ce garde s'ajoute à celui du rôle (LoggedInMiddleware, ManagerMiddleware) ; il ne le remplace pas.
 */
final class VerifiedEmailMiddleware
{
    /** @var Engine */
    private $app;

    /** @var Auth */
    private $auth;

    /** @var EmailStatus */
    private $status;

    /** @var Environment */
    private $twig;

    public function __construct(Engine $app, Auth $auth, EmailStatus $status, Environment $twig)
    {
        $this->app = $app;
        $this->auth = $auth;
        $this->status = $status;
        $this->twig = $twig;
    }

    /**
     * @param array<string,mixed> $params
     */
    public function before(array $params): void
    {
        if ($this->auth->user() === null) {
            $this->app->response()->header('Location', '/login');
            $this->app->halt(302);

            return;
        }

        if (!$this->status->isVerified()) {
            $this->app->halt(403, $this->twig->render('auth/email-required.twig'));
        }
    }
}
