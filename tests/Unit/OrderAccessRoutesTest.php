<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Créer et modifier une commande (et changer son statut) demandent une adresse e-mail vérifiée : ces cinq routes doivent rester
 * dans un groupe de routes protégé par VerifiedEmailMiddleware, à l'intérieur du groupe de leur rôle. Les routes qui ne font que lire
 * (liste et fiche d'une commande) n'ont pas ce garde. Le test lit app/config/routes.php, comme JournalAccessTest.
 */
class OrderAccessRoutesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public function protectedRoutesProvider(): array
    {
        return [
            'nouvelle commande (formulaire)' => ["\$router->get('/orders/new', [OrderController::class, 'create']);"],
            'nouvelle commande (envoi)' => ["\$router->post('/orders', [OrderController::class, 'store']);"],
            'modifier (formulaire)' => ["\$router->get('/orders/@id:[0-9]+/edit', [OrderController::class, 'edit']);"],
            'modifier (envoi)' => ["\$router->post('/orders/@id:[0-9]+', [OrderController::class, 'update']);"],
            'changer le statut' => ["\$router->post('/orders/@id:[0-9]+/status', [OrderController::class, 'changeStatus']);"],
        ];
    }

    /** @return array<string, array{string}> */
    public function readOnlyRoutesProvider(): array
    {
        return [
            'liste' => ["\$router->get('/orders', [OrderController::class, 'index']);"],
            'fiche' => ["\$router->get('/orders/@id:[0-9]+', [OrderController::class, 'show']);"],
        ];
    }

    private function routes(): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/app/config/routes.php');
        $this->assertIsString($content, 'routes.php est introuvable');

        return $content;
    }

    /**
     * Le texte de chaque groupe de routes protégé par VerifiedEmailMiddleware (de `group(` jusqu'à la liste de gardes qui le ferme),
     * sans les groupes qui contiennent un autre groupe : on ne garde que le groupe le plus intérieur.
     *
     * @return list<string>
     */
    private function verifiedGroups(): array
    {
        $this->assertGreaterThan(0, preg_match_all('/\$router->group\(\'\', function \(Router \$router\) \{((?:(?!\$router->group\().)*?)\}, \[VerifiedEmailMiddleware::class\]\);/s', $this->routes(), $found));

        return $found[1];
    }

    private function inVerifiedGroup(string $line): bool
    {
        $this->assertSame(1, substr_count($this->routes(), $line), 'La route doit être déclarée une seule fois : ' . $line);
        foreach ($this->verifiedGroups() as $group) {
            if (strpos($group, $line) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @dataProvider protectedRoutesProvider
     */
    public function testTheRouteIsInTheGroupProtectedByTheVerifiedEmailGuard(string $line): void
    {
        $this->assertTrue($this->inVerifiedGroup($line), 'Cette route doit demander une adresse e-mail vérifiée : ' . $line);
    }

    public function testTheVerifiedEmailGuardIsInsideTheGroupOfTheRole(): void
    {
        $routes = $this->routes();

        // Création et modification : groupe « connecté » (LoggedInMiddleware) ; statut : groupe gestionnaire (ManagerMiddleware).
        $this->assertSame(1, preg_match('/\$router->group\(.*?\/orders\/new.*?\}, \[VerifiedEmailMiddleware::class\]\);.*?\}, \[(\w+)::class\]\);/s', $routes, $user));
        $this->assertSame('LoggedInMiddleware', $user[1] ?? '');
        $this->assertSame(1, preg_match('/\/orders\/@id:\[0-9\]\+\/status.*?\}, \[VerifiedEmailMiddleware::class\]\);.*?\}, \[(\w+)::class\]\);/s', $routes, $manager));
        $this->assertSame('ManagerMiddleware', $manager[1] ?? '');
    }

    /**
     * @dataProvider readOnlyRoutesProvider
     */
    public function testReadingOrdersDoesNotNeedAVerifiedAddress(string $line): void
    {
        $this->assertFalse($this->inVerifiedGroup($line), 'Lire une commande ne demande pas d\'adresse vérifiée : ' . $line);
        $this->assertStringContainsString($line, $this->routes());
    }
}
