<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AdminMiddleware;
use App\Middleware\LoggedInMiddleware;
use App\Middleware\ManagerMiddleware;
use App\Middleware\RoleGuard;
use flight\Engine;
use flight\net\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class RoleGuardTest extends TestCase
{
    private const PASS = 'pass';
    private const FORBIDDEN = 'forbidden';
    private const LOGIN = 'login';

    /** @var Engine&MockObject */
    private $app;

    /** @var ArraySession */
    private $session;

    protected function setUp(): void
    {
        // response / halt / forbidden sont des méthodes « magiques » d'Engine.
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['response', 'halt', 'forbidden'])
            ->getMock();

        $this->session = new ArraySession();
    }

    /**
     * @return array<string, array{class-string, mixed, mixed, string}>
     */
    public function accessProvider(): array
    {
        $logged = LoggedInMiddleware::class;
        $manager = ManagerMiddleware::class;
        $admin = AdminMiddleware::class;

        return [
            // Pas connecté : toujours renvoyé vers la connexion.
            'visiteur sur page connectée' => [$logged, null, null, self::LOGIN],
            'visiteur sur page gestionnaire' => [$manager, null, null, self::LOGIN],
            'visiteur sur page admin' => [$admin, null, null, self::LOGIN],
            'identifiant sans rôle' => [$logged, 1, null, self::LOGIN],
            'rôle sans identifiant' => [$logged, null, 'administrateur', self::LOGIN],
            'rôle qui n\'est pas du texte' => [$logged, 1, 3, self::LOGIN],

            // Page « connecté » : les 3 rôles passent.
            'utilisateur sur page connectée' => [$logged, 1, 'utilisateur', self::PASS],
            'gestionnaire sur page connectée' => [$logged, 2, 'gestionnaire', self::PASS],
            'admin sur page connectée' => [$logged, 3, 'administrateur', self::PASS],

            // Page gestionnaire : l'utilisateur est refusé.
            'utilisateur sur page gestionnaire' => [$manager, 1, 'utilisateur', self::FORBIDDEN],
            'gestionnaire sur page gestionnaire' => [$manager, 2, 'gestionnaire', self::PASS],
            'admin sur page gestionnaire' => [$manager, 3, 'administrateur', self::PASS],

            // Page admin : seul l'administrateur passe.
            'utilisateur sur page admin' => [$admin, 1, 'utilisateur', self::FORBIDDEN],
            'gestionnaire sur page admin' => [$admin, 2, 'gestionnaire', self::FORBIDDEN],
            'admin sur page admin' => [$admin, 3, 'administrateur', self::PASS],

            // Un rôle inconnu ou truqué est refusé (tout est refusé par défaut).
            'rôle inconnu' => [$logged, 1, 'superadmin', self::FORBIDDEN],
            'rôle visiteur dans la session' => [$logged, 1, 'visiteur', self::FORBIDDEN],
            'majuscules différentes' => [$admin, 1, 'Administrateur', self::FORBIDDEN],
        ];
    }

    /**
     * @dataProvider accessProvider
     *
     * @param class-string $middlewareClass
     * @param mixed        $userId
     * @param mixed        $role
     */
    public function testAccessDependsOnRole(string $middlewareClass, $userId, $role, string $expected): void
    {
        if ($userId !== null) {
            $this->session->set(RoleGuard::SESSION_USER_ID, $userId);
        }
        if ($role !== null) {
            $this->session->set(RoleGuard::SESSION_ROLE, $role);
        }

        $response = $this->createMock(Response::class);
        $this->app->method('response')->willReturn($response);

        if ($expected === self::LOGIN) {
            $response->expects($this->once())->method('header')->with('Location', '/login');
            $this->app->expects($this->once())->method('halt')->with(302);
            $this->app->expects($this->never())->method('forbidden');
        } elseif ($expected === self::FORBIDDEN) {
            $response->expects($this->never())->method('header');
            $this->app->expects($this->never())->method('halt');
            $this->app->expects($this->once())->method('forbidden');
        } else {
            $response->expects($this->never())->method('header');
            $this->app->expects($this->never())->method('halt');
            $this->app->expects($this->never())->method('forbidden');
        }

        /** @var RoleGuard $guard */
        $guard = new $middlewareClass($this->app, $this->session);
        $guard->before([]);
    }
}