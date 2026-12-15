<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Le journal ne doit être lu que par un administrateur : la route /admin/journal doit rester dans le groupe de routes
 * protégé par AdminMiddleware (le test lit app/config/routes.php). Ce que laisse passer AdminMiddleware est testé dans RoleGuardTest.
 */
class JournalAccessTest extends TestCase
{
    private function routes(): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/app/config/routes.php');
        $this->assertIsString($content, 'routes.php est introuvable');

        return $content;
    }

    /**
     * Le texte du groupe de routes qui contient la route donnée, jusqu'à la liste de gardes qui le ferme.
     */
    private function groupOf(string $path): string
    {
        $chunks = preg_split('/\$router->group\(/', $this->routes());
        $this->assertIsArray($chunks);

        $found = array_values(array_filter($chunks, static function (string $chunk) use ($path): bool {
            return strpos($chunk, "'" . $path . "'") !== false;
        }));
        $this->assertCount(1, $found, 'La route ' . $path . ' doit être déclarée une seule fois');

        return $found[0];
    }

    public function testTheJournalRouteIsInTheGroupProtectedByTheAdministratorGuard(): void
    {
        $group = $this->groupOf('/admin/journal');

        $this->assertSame(1, preg_match('/\}, \[(\w+)::class\]\);/', $group, $guard), 'Le groupe doit se terminer par un garde');
        $this->assertSame('AdminMiddleware', $guard[1] ?? null);
    }

    public function testTheJournalCanOnlyBeReadNeverChangedFromTheWeb(): void
    {
        $routes = $this->routes();

        $this->assertStringContainsString("\$router->get('/admin/journal', [JournalController::class, 'index']);", $routes);
        $this->assertStringNotContainsString("\$router->post('/admin/journal'", $routes);
    }
}
