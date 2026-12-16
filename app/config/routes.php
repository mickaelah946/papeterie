<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine $app
 * @var \App\Utils\Config $config
 */

use App\Controller\AccountController;
use App\Controller\AuthController;
use App\Controller\CustomerController;
use App\Controller\DashboardController;
use App\Controller\EmailVerificationController;
use App\Controller\HomeController;
use App\Controller\JournalController;
use App\Controller\OrderController;
use App\Controller\PasswordResetController;
use App\Controller\ProductController;
use App\Controller\ProfileController;
use App\Middleware\AdminMiddleware;
use App\Middleware\LoggedInMiddleware;
use App\Middleware\ManagerMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Middleware\VerifiedEmailMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) use ($config) {
    $router->get('/', [HomeController::class, 'index']);

    // Toutes les routes ci-dessous ont besoin de la base de données (SimplePdo) : on les saute quand elle est désactivée.
    if (DatabaseFactory::isEnabled($config)) {
        // Comptes : inscription, connexion, déconnexion (la déconnexion est en POST, avec jeton CSRF)
        $router->get('/register', [AuthController::class, 'showRegister']);
        $router->post('/register', [AuthController::class, 'register']);
        $router->get('/login', [AuthController::class, 'showLogin']);
        $router->post('/login', [AuthController::class, 'login']);
        $router->post('/logout', [AuthController::class, 'logout']);

        // Mot de passe oublié : public (la personne n'est pas connectée). La demande du lien, puis le choix du
        // nouveau mot de passe avec le lien reçu par e-mail (le jeton est dans l'adresse).
        $router->get('/forgot-password', [PasswordResetController::class, 'showRequest']);
        $router->post('/forgot-password', [PasswordResetController::class, 'sendLink']);
        $router->get('/reset-password/@token', [PasswordResetController::class, 'showReset']);
        $router->post('/reset-password/@token', [PasswordResetController::class, 'saveNewPassword']);

        // Vérification de l'adresse e-mail : le lien reçu par e-mail s'ouvre sans être connecté (page de confirmation, puis bouton).
        $router->get('/verify-email/@token', [EmailVerificationController::class, 'showConfirm']);
        $router->post('/verify-email/@token', [EmailVerificationController::class, 'confirm']);

        // Catalogue des produits : public (visiteurs compris).
        $router->get('/products', [ProductController::class, 'index']);
        $router->get('/products/@id:[0-9]+', [ProductController::class, 'show']);

        // Voir les clients, voir, créer et modifier des commandes, et gérer son profil : utilisateur, gestionnaire et administrateur (il faut être connecté).
        // Un utilisateur ne voit et ne modifie que les commandes qu'il a saisies ; seule une commande « en cours » se modifie
        // (vérifié dans OrderController).
        $router->group('', function (Router $router) {
            $router->get('/customers', [CustomerController::class, 'index']);
            $router->get('/customers/@id:[0-9]+', [CustomerController::class, 'show']);

            $router->get('/orders', [OrderController::class, 'index']);
            $router->get('/orders/@id:[0-9]+', [OrderController::class, 'show']);

            // Créer et modifier une commande demande en plus une adresse e-mail vérifiée (page « Adresse e-mail à vérifier », code 403).
            $router->group('', function (Router $router) {
                $router->get('/orders/new', [OrderController::class, 'create']);
                $router->post('/orders', [OrderController::class, 'store']);
                $router->get('/orders/@id:[0-9]+/edit', [OrderController::class, 'edit']);
                $router->post('/orders/@id:[0-9]+', [OrderController::class, 'update']);
            }, [VerifiedEmailMiddleware::class]);

            // État de la vérification de l'adresse e-mail et nouveau lien.
            $router->get('/verify-email', [EmailVerificationController::class, 'showStatus']);
            $router->post('/verify-email', [EmailVerificationController::class, 'resend']);

            $router->get('/profile', [ProfileController::class, 'show']);
            $router->post('/profile', [ProfileController::class, 'update']);
            $router->post('/profile/password', [ProfileController::class, 'changePassword']);
        }, [LoggedInMiddleware::class]);

        // Gérer les comptes et les rôles, et lire le journal des actions sensibles : administrateur seulement.
        $router->group('', function (Router $router) {
            $router->get('/accounts', [AccountController::class, 'index']);
            $router->post('/accounts/@id:[0-9]+/role', [AccountController::class, 'updateRole']);

            $router->get('/admin/journal', [JournalController::class, 'index']);

            // Suppression définitive : administrateur seulement (la suppression normale reste logique, pour le gestionnaire).
            $router->post('/customers/@id:[0-9]+/purge', [CustomerController::class, 'purge']);
            $router->post('/products/@id:[0-9]+/purge', [ProductController::class, 'purge']);
        }, [AdminMiddleware::class]);

        // Créer, modifier, supprimer un client, créer, modifier ou supprimer (logiquement) un produit, changer le statut d'une commande (valider, livrer, annuler)
        // et voir le tableau de bord : gestionnaire et administrateur seulement.
        $router->group('', function (Router $router) {
            $router->get('/dashboard', [DashboardController::class, 'index']);

            $router->get('/customers/new', [CustomerController::class, 'create']);
            $router->post('/customers', [CustomerController::class, 'store']);
            $router->get('/customers/@id:[0-9]+/edit', [CustomerController::class, 'edit']);
            $router->post('/customers/@id:[0-9]+', [CustomerController::class, 'update']);
            $router->get('/customers/@id:[0-9]+/delete', [CustomerController::class, 'confirmDelete']);
            $router->post('/customers/@id:[0-9]+/delete', [CustomerController::class, 'delete']);

            $router->get('/products/new', [ProductController::class, 'create']);
            $router->post('/products', [ProductController::class, 'store']);
            $router->get('/products/@id:[0-9]+/edit', [ProductController::class, 'edit']);
            $router->post('/products/@id:[0-9]+', [ProductController::class, 'update']);
            $router->get('/products/@id:[0-9]+/delete', [ProductController::class, 'confirmDelete']);
            $router->post('/products/@id:[0-9]+/delete', [ProductController::class, 'delete']);

            // Changer le statut d'une commande la modifie : même règle que la création et la modification.
            $router->group('', function (Router $router) {
                $router->post('/orders/@id:[0-9]+/status', [OrderController::class, 'changeStatus']);
            }, [VerifiedEmailMiddleware::class]);
        }, [ManagerMiddleware::class]);

    }
}, [SecurityHeadersMiddleware::class]);