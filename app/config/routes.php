<?php

/**
 * Application routes.
 *
 * @var \flight\net\Router $router
 * @var \flight\Engine<object> $app
 * @var \App\Utils\Config $config
 */

use App\Controller\AuthController;
use App\Controller\CustomerController;
use App\Controller\HomeController;
use App\Controller\PostController;
use App\Middleware\LoggedInMiddleware;
use App\Middleware\ManagerMiddleware;
use App\Middleware\SecurityHeadersMiddleware;
use App\Utils\DatabaseFactory;
use flight\net\Router;

$router->group('', function (Router $router) use ($config) {
    $router->get('/', [HomeController::class, 'index']);

    // Posts demo requires SimplePdo (PostController). Skip when DB is disabled.
    if (DatabaseFactory::isEnabled($config)) {
        // Comptes : inscription, connexion, déconnexion (la déconnexion est en POST, avec jeton CSRF)
        $router->get('/register', [AuthController::class, 'showRegister']);
        $router->post('/register', [AuthController::class, 'register']);
        $router->get('/login', [AuthController::class, 'showLogin']);
        $router->post('/login', [AuthController::class, 'login']);
        $router->post('/logout', [AuthController::class, 'logout']);

        // Voir les clients : utilisateur, gestionnaire et administrateur (il faut être connecté).
        $router->group('', function (Router $router) {
            $router->get('/customers', [CustomerController::class, 'index']);
            $router->get('/customers/@id:[0-9]+', [CustomerController::class, 'show']);
        }, [LoggedInMiddleware::class]);

        // Créer, modifier, supprimer un client : gestionnaire et administrateur seulement.
        $router->group('', function (Router $router) {
            $router->get('/customers/new', [CustomerController::class, 'create']);
            $router->post('/customers', [CustomerController::class, 'store']);
            $router->get('/customers/@id:[0-9]+/edit', [CustomerController::class, 'edit']);
            $router->post('/customers/@id:[0-9]+', [CustomerController::class, 'update']);
            $router->get('/customers/@id:[0-9]+/delete', [CustomerController::class, 'confirmDelete']);
            $router->post('/customers/@id:[0-9]+/delete', [CustomerController::class, 'delete']);
        }, [ManagerMiddleware::class]);

        $router->get('/posts', [PostController::class, 'index']);
        $router->get('/posts/@id:[0-9]+', [PostController::class, 'show']);

        $router->group('/api', function (Router $router) {
            $router->get('/posts', [PostController::class, 'apiIndex']);
            $router->get('/posts/@id:[0-9]+', [PostController::class, 'apiShow']);
        });
    }
}, [SecurityHeadersMiddleware::class]);