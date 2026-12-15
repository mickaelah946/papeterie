<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Format;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * La page du tableau de bord (app/views/dashboard/index.twig) est affichée avec le vrai Twig et les mêmes filtres
 * d'affichage que l'application (voir app/config/services.php) : on lit le HTML obtenu, en particulier les deux tuiles
 * « Commandes du jour » et « Commandes en attente ».
 */
class DashboardViewTest extends TestCase
{
    /** @var Environment */
    private $twig;

    /** @var ArraySession */
    private $session;

    protected function setUp(): void
    {
        $this->session = new ArraySession();
        $this->twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/app/views'), ['cache' => false]);
        $this->twig->addFilter(new TwigFilter('ar', [Format::class, 'money']));
        $this->twig->addFilter(new TwigFilter('date_fr', [Format::class, 'dateFr']));
        $this->twig->addFilter(new TwigFilter('datetime_fr', [Format::class, 'dateTimeFr']));
        $this->twig->addFilter(new TwigFilter('status_label', [Format::class, 'statusLabel']));
        $this->twig->addGlobal('csp_nonce', 'nonce');
        $this->twig->addGlobal('app_env', 'test');
        $this->twig->addGlobal('base_url', '/');
        $this->twig->addGlobal('current_path', '/dashboard');
        $this->twig->addGlobal('auth', new Auth($this->session));
        $this->twig->addGlobal('flash', new Flash($this->session));
        $this->twig->addGlobal('csrf', new CsrfGuard($this->session));
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return array_merge([
            'from' => '2026-12-01',
            'to' => '2026-12-07',
            'inputFrom' => '2026-12-01',
            'inputTo' => '2026-12-07',
            'today' => '2026-12-07',
            'error' => null,
            'revenue' => 0,
            'orders_total' => 6,
            'statuses' => ['en_cours' => 3, 'livree' => 2, 'annulee' => 1],
            'customers_total' => 4,
            'orders_today' => 2,
            'orders_pending' => 5,
            'bars' => null,
            'line' => null,
            'days' => [],
        ], $override);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data): string
    {
        $this->session->set('user', ['id' => 2, 'name' => 'Gestion Test', 'role' => 'gestionnaire']);

        return $this->twig->render('dashboard/index.twig', $data);
    }

    /**
     * Le texte d'une tuile : de son titre jusqu'à la fin de sa section.
     */
    private function tile(string $html, string $label): string
    {
        $this->assertSame(1, preg_match('/<section class="card tile">\s*<p class="tile__label">' . preg_quote($label, '/') . '<\/p>(.*?)<\/section>/s', $html, $found), 'Tuile « ' . $label . ' » introuvable.');

        return $found[1] ?? '';
    }

    public function testTheTodayTileShowsTheNumberAndTheDate(): void
    {
        $tile = $this->tile($this->render($this->data()), 'Commandes du jour');

        $this->assertMatchesRegularExpression('/<p class="tile__value" id="orders-today">2<\/p>/', $tile);
        $this->assertStringContainsString('Créées le 07/12/2026', $tile);
    }

    public function testThePendingTileShowsTheNumberAndALinkToTheOrdersInProgress(): void
    {
        $tile = $this->tile($this->render($this->data()), 'Commandes en attente');

        $this->assertMatchesRegularExpression('/<p class="tile__value" id="orders-pending">5<\/p>/', $tile);
        $this->assertStringContainsString('toutes dates', $tile);
        $this->assertStringContainsString('<a href="/orders?status=en_cours">Voir la liste</a>', $tile);
    }

    public function testBothTilesAreShownEvenWithoutOrders(): void
    {
        $html = $this->render($this->data(['orders_today' => 0, 'orders_pending' => 0, 'orders_total' => 0, 'statuses' => ['en_cours' => 0, 'livree' => 0, 'annulee' => 0]]));

        $this->assertStringContainsString('id="orders-today">0<', $html);
        $this->assertStringContainsString('id="orders-pending">0<', $html);
    }

    public function testTheTilesStayWhenThePeriodIsInvalid(): void
    {
        $html = $this->render($this->data(['error' => 'Les deux dates doivent être des dates valides.', 'inputFrom' => 'hier']));

        $this->assertStringContainsString('role="alert" id="period-error"', $html);
        $this->assertStringContainsString('id="orders-today">2<', $html);
        $this->assertStringContainsString('id="orders-pending">5<', $html);
    }

    public function testThePeriodTilesAreStillThere(): void
    {
        $html = $this->render($this->data());

        $this->assertStringContainsString('Chiffre d\'affaires', $html);
        $this->assertStringContainsString('3 en cours · 2 livrées · 1 annulée', $html);
        $this->assertStringContainsString('Clients non supprimés', $html);
    }
}
