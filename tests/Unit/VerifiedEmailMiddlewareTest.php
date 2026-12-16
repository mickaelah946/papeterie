<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\VerifiedEmailMiddleware;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailStatus;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Response;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Créer et modifier des commandes demande une adresse e-mail vérifiée : le garde est essayé avec une vraie base,
 * le vrai Twig et la vraie page « Adresse e-mail à vérifier ». Les routes qu'il protège sont vérifiées dans OrderAccessRoutesTest.
 */
class VerifiedEmailMiddlewareTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var ArraySession */
    private $session;

    /** @var Auth */
    private $auth;

    /** @var Response */
    private $response;

    /** @var int|null Le code donné à halt(), null si la page est passée. */
    private $haltCode;

    /** @var string */
    private $haltBody = '';

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (['database/schema.sql', 'database/seed.sql'] as $file) {
            $sql = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            $this->assertIsString($sql);
            $this->db->exec($sql);
        }
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->response = new Response();

        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['response', 'halt'])
            ->getMock();
        $this->app->method('response')->willReturn($this->response);
        $this->app->method('halt')->willReturnCallback(function (int $code, string $body = ''): void {
            $this->haltCode = $code;
            $this->haltBody = $body;
        });
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/app/views'), ['cache' => false]);
        $twig->addGlobal('csp_nonce', 'nonce');
        $twig->addGlobal('app_env', 'test');
        $twig->addGlobal('base_url', '/');
        $twig->addGlobal('current_path', '/orders/new');
        $twig->addGlobal('auth', $this->auth);
        $twig->addGlobal('flash', new Flash($this->session));
        $twig->addGlobal('csrf', new CsrfGuard($this->session));
        $twig->addGlobal('email_status', new EmailStatus($this->auth, $this->db));

        return $twig;
    }

    private function callGuard(): void
    {
        $this->haltCode = null;
        $this->haltBody = '';
        (new VerifiedEmailMiddleware($this->app, $this->auth, new EmailStatus($this->auth, $this->db), $this->twig()))->before([]);
    }

    public function testAVerifiedAccountPasses(): void
    {
        foreach ([[2, 'gestionnaire'], [1, 'administrateur']] as [$id, $role]) {
            $this->auth->login($id, 'Compte', $role);

            $this->callGuard();

            $this->assertNull($this->haltCode, 'compte n° ' . $id . ' : la page doit s\'afficher');
        }
    }

    public function testAnUnverifiedAccountIsRefusedWithAClearPage(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $this->callGuard();

        $this->assertSame(403, $this->haltCode);
        $this->assertStringContainsString('Adresse e-mail à vérifier', $this->haltBody);
        $this->assertStringContainsString('créer ou modifier une commande', $this->haltBody);
        $this->assertStringContainsString('href="/verify-email"', $this->haltBody);
    }

    public function testTheRoleDoesNotReplaceTheVerification(): void
    {
        // Un gestionnaire dont l'adresse n'est pas vérifiée est refusé comme un utilisateur.
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [2]);
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');

        $this->callGuard();

        $this->assertSame(403, $this->haltCode);
    }

    public function testAVisitorIsSentToTheLoginPage(): void
    {
        $this->callGuard();

        $this->assertSame(302, $this->haltCode);
        $this->assertSame('/login', $this->response->headers()['Location'] ?? null);
        $this->assertSame('', $this->haltBody);
    }

    public function testTheVerificationIsReadAgainAtEveryRequest(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->callGuard();
        $this->assertSame(403, $this->haltCode);

        // L'adresse est confirmée : la requête suivante passe, sans nouvelle connexion.
        $this->db->update('users', ['email_verified_at' => '2026-12-16T14:00:00Z'], 'id = ?', [3]);
        $this->callGuard();

        $this->assertNull($this->haltCode);
    }

    public function testAnAccountThatNoLongerExistsIsRefused(): void
    {
        $this->auth->login(99, 'Fantôme', 'administrateur');

        $this->callGuard();

        $this->assertSame(403, $this->haltCode);
    }
}
