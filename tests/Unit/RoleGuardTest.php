<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AdminMiddleware;
use App\Middleware\LoggedInMiddleware;
use App\Middleware\ManagerMiddleware;
use App\Middleware\RoleGuard;
use App\Utils\Auth;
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

    /** @var Auth */
    private $auth;

    protected function setUp(): void
    {
        // response / halt / forbidden sont des méthodes « magiques » d'Engine.
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['response', 'halt', 'forbidden'])
            ->getMock();

        $this->auth = new Auth(new ArraySession());
    }

    /**
     * @return array<string, array{class-string, string|null, string}>
     */
    public function accessProvider(): array
    {
        $logged = LoggedInMiddleware::class;
        $manager = ManagerMiddleware::class;
        $admin = AdminMiddleware::class;

        return [
            // Pas connecté : toujours renvoyé vers la connexion.
            'visiteur sur page connectée' => [$logged, null, self::LOGIN],
            'visiteur sur page gestionnaire' => [$manager, null, self::LOGIN],
            'visiteur sur page admin' => [$admin, null, self::LOGIN],

            // Page « connecté » : les 3 rôles passent.
            'utilisateur sur page connectée' => [$logged, 'utilisateur', self::PASS],
            'gestionnaire sur page connectée' => [$logged, 'gestionnaire', self::PASS],
            'admin sur page connectée' => [$logged, 'administrateur', self::PASS],

            // Page gestionnaire : l'utilisateur est refusé.
            'utilisateur sur page gestionnaire' => [$manager, 'utilisateur', self::FORBIDDEN],
            'gestionnaire sur page gestionnaire' => [$manager, 'gestionnaire', self::PASS],
            'admin sur page gestionnaire' => [$manager, 'administrateur', self::PASS],

            // Page admin : seul l'administrateur passe.
            'utilisateur sur page admin' => [$admin, 'utilisateur', self::FORBIDDEN],
            'gestionnaire sur page admin' => [$admin, 'gestionnaire', self::FORBIDDEN],
            'admin sur page admin' => [$admin, 'administrateur', self::PASS],

            // Un rôle inconnu ou truqué dans la session : traité comme « pas connecté ».
            'rôle inconnu' => [$logged, 'superadmin', self::LOGIN],
            'majuscules différentes' => [$admin, 'Administrateur', self::LOGIN],
        ];
    }

    /**
     * @dataProvider accessProvider
     *
     * @param class-string<RoleGuard> $middlewareClass
     */
    public function testAccessDependsOnRole(string $middlewareClass, ?string $role, string $expected): void
    {
        if ($role !== null) {
            $this->auth->login(1, 'Test', $role);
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

        $guard = new $middlewareClass($this->app, $this->auth);
        $guard->before([]);
    }
}