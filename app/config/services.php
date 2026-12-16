<?php

/**
 * Services + Dice DI wiring.
 *
 * Bootstrap (web) provides:
 *   @var \flight\Engine $app
 *   @var \App\Utils\Config      $config
 *   @var string                 $projectRoot
 *   @var string                 $ds
 *   @var string                 $nonce
 *
 * Runway 1.x also requires this file after loading config.php, with $config as
 * the raw array and no $app. Skip full wiring in that CLI context.
 */

use App\Utils\Auth;
use App\Utils\Config;
use App\Utils\CsrfGuard;
use App\Utils\DatabaseFactory;
use App\Utils\EmailStatus;
use App\Utils\Flash;
use App\Utils\Format;
use Dice\Dice;
use flight\database\SimplePdo;
use flight\debug\tracy\TracyExtensionLoader;
use flight\Engine;
use flight\Session;
use Tracy\Debugger;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

// Runway loads config.php then services.php for config:get/set. No Engine yet.
if (!isset($app) || !($app instanceof Engine) || !($config instanceof Config)) {
    return;
}

// ---------------------------------------------------------------------------
// Tracy
// ---------------------------------------------------------------------------
$logDir = $projectRoot . $ds . 'app' . $ds . 'log';
if (!is_dir($logDir)) {
    mkdir($logDir, 0775, true);
}

if ($config->isDebug()) {
    Debugger::enable(Debugger::Development);
} else {
    Debugger::enable(Debugger::Production);
}
Debugger::$logDirectory = $logDir;
Debugger::$strictMode = true;

if (Debugger::$showBar === true && PHP_SAPI !== 'cli' && class_exists(TracyExtensionLoader::class)) {
    new TracyExtensionLoader($app);
}

// ---------------------------------------------------------------------------
// Database (SimplePdo) — optional if driver is empty
// ---------------------------------------------------------------------------
$db = null;
if (DatabaseFactory::isEnabled($config)) {
    $db = DatabaseFactory::create($config);
    // Optional Flight::db() for ecosystem code; app layer should inject SimplePdo
    $app->map('db', function () use ($db) {
        return $db;
    });
}

// ---------------------------------------------------------------------------
// Twig
// ---------------------------------------------------------------------------
$viewsPath = $projectRoot . $ds . 'app' . $ds . 'views';
$twigCache = $projectRoot . $ds . 'app' . $ds . 'cache' . $ds . 'twig';
if (!is_dir($twigCache)) {
    mkdir($twigCache, 0775, true);
}

$loader = new FilesystemLoader($viewsPath);
$twig = new Environment($loader, [
    'cache' => $config->isDebug() ? false : $twigCache,
    'debug' => $config->isDebug(),
    'auto_reload' => $config->isDebug(),
]);

$twig->addGlobal('csp_nonce', $nonce);
$twig->addGlobal('app_env', $config->env());
// Always trailing slash so {{ base_url }}posts joins correctly under subpaths
$twig->addGlobal('base_url', $config->baseUrl());

// Adresse de la page affichée (sans le dossier de base ni les paramètres) : sert à repérer le lien actif du menu.
$requestPath = parse_url($app->request()->url, PHP_URL_PATH);
$twig->addGlobal('current_path', is_string($requestPath) && $requestPath !== '' ? $requestPath : '/');

// Filtres d'affichage : {{ total|ar }} (131 000), {{ date|date_fr }} (07/12/2026), {{ date|datetime_fr }} (07/12/2026 12:15),
// {{ status|status_label }}.
$twig->addFilter(new TwigFilter('ar', [Format::class, 'money']));
$twig->addFilter(new TwigFilter('date_fr', [Format::class, 'dateFr']));
$twig->addFilter(new TwigFilter('datetime_fr', [Format::class, 'dateTimeFr']));
$twig->addFilter(new TwigFilter('status_label', [Format::class, 'statusLabel']));

// Map Flight render → Twig (single documented view path)
$app->map('render', function (string $template, array $data = []) use ($app, $twig) {
    // Allow "welcome" or "welcome.twig"
    if (substr($template, -5) !== '.twig') {
        $template .= '.twig';
    }
    $app->response()->write($twig->render($template, $data));
});

// Page 404 personnalisée : adresse inconnue ou client introuvable.
// Le message reste le même dans les deux cas (il ne dit pas si la ressource a existé).
$app->map('notFound', function () use ($app, $twig) {
    $app->halt(404, $twig->render('errors/404.twig'));
});

// Page 403 : la personne est connectée, mais son rôle n'a pas le droit d'ouvrir cette page.
$app->map('forbidden', function () use ($app, $twig) {
    $app->halt(403, $twig->render('errors/403.twig'));
});

// Page 500 : en production, une erreur inattendue affiche un message simple, sans aucun détail technique
// (pas de fichier, de ligne ni de requête SQL). Le détail complet est écrit dans app/log (journal de Tracy).
// En mode debug, on garde la page de Tracy pour que le développeur voie l'erreur.
if (!$config->isDebug()) {
    $app->map('error', function (Throwable $exception) use ($app, $twig) {
        Debugger::log($exception, Debugger::EXCEPTION);

        try {
            $html = $twig->render('errors/500.twig');
        } catch (Throwable $renderError) {
            // Même la page d'erreur a échoué : texte brut, toujours sans détail technique.
            $html = '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Erreur</title></head>'
                . '<body><h1>Un problème est survenu</h1><p>Réessayez dans un instant.</p></body></html>';
        }

        $app->halt(500, $html);
    });
}

// ---------------------------------------------------------------------------
// Session (flightphp/session)
// ---------------------------------------------------------------------------
$sessionOptions = [
    'prefix' => (string) $config->get('session.prefix', 'flight_sess_'),
    'auto_commit' => true,
];
$savePath = $config->get('session.save_path');
if ($savePath !== null && $savePath !== '') {
    $sessionOptions['save_path'] = (string) $savePath;
}
// Defer session start on CLI
if (PHP_SAPI === 'cli') {
    $sessionOptions['start_session'] = false;
} else {
    // Cookie de session : invisible du JavaScript (HttpOnly), non envoyé par les sites tiers (SameSite),
    // et réservé au HTTPS quand le site est servi en HTTPS (Secure).
    // À appeler avant le démarrage de la session.
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $app->request()->secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
$session = new Session($sessionOptions);

// Connexion des utilisateurs, messages « flash » et jeton CSRF : un seul exemplaire de chacun, partagé
// par les contrôleurs (injection) et par les pages Twig (menu du haut).
$auth = new Auth($session);
$flash = new Flash($session);
$csrf = new CsrfGuard($session);
$twig->addGlobal('auth', $auth);
$twig->addGlobal('flash', $flash);
$twig->addGlobal('csrf', $csrf);

// L'adresse e-mail de la personne connectée est-elle vérifiée ? Sert au bandeau « Vérifiez votre adresse » et au garde des commandes.
$emailStatus = null;
if ($db instanceof SimplePdo) {
    $emailStatus = new EmailStatus($auth, $db);
    $twig->addGlobal('email_status', $emailStatus);
}

// ---------------------------------------------------------------------------
// Dice + Engine substitutions (required — see Flight DI docs)
// ---------------------------------------------------------------------------
$container = new Dice();

// Critical: reuse the same Engine instance; do not construct a new one
$substitutions = [
    Engine::class => $app,
    Config::class => $config,
    Environment::class => $twig,
    Session::class => $session,
    Auth::class => $auth,
    Flash::class => $flash,
    CsrfGuard::class => $csrf,
];

if ($db instanceof SimplePdo) {
    $substitutions[SimplePdo::class] = $db;
}
if ($emailStatus !== null) {
    $substitutions[EmailStatus::class] = $emailStatus;
}

$container = $container->addRule('*', [
    'substitutions' => $substitutions,
]);

// Shared rules for classes resolved by name (belt + suspenders)
$container = $container->addRule(Config::class, ['shared' => true]);
$container = $container->addRule(Environment::class, ['shared' => true]);
$container = $container->addRule(Session::class, ['shared' => true]);
$container = $container->addRule(Auth::class, ['shared' => true]);
$container = $container->addRule(Flash::class, ['shared' => true]);
$container = $container->addRule(CsrfGuard::class, ['shared' => true]);
if ($db instanceof SimplePdo) {
    $container = $container->addRule(SimplePdo::class, ['shared' => true]);
}

$app->registerContainerHandler(function ($class, $params) use ($container) {
    return $container->create($class, $params);
});

// Helper for non-route code: $app->make(SomeClass::class)
$app->map('make', function ($class, $params = []) use ($container) {
    return $container->create($class, $params);
});