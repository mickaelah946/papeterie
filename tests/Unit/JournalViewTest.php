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
 * La page du journal (app/views/admin/journal.twig) est affichée avec le vrai Twig et les mêmes filtres d'affichage
 * que l'application (voir app/config/services.php) : on lit le HTML obtenu.
 */
class JournalViewTest extends TestCase
{
    /** @var string */
    private $timezone;

    /** @var Environment */
    private $twig;

    /** @var ArraySession */
    private $session;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('Indian/Antananarivo');

        $this->session = new ArraySession();
        $this->twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2) . '/app/views'), ['cache' => false]);
        $this->twig->addFilter(new TwigFilter('ar', [Format::class, 'money']));
        $this->twig->addFilter(new TwigFilter('date_fr', [Format::class, 'dateFr']));
        $this->twig->addFilter(new TwigFilter('datetime_fr', [Format::class, 'dateTimeFr']));
        $this->twig->addFilter(new TwigFilter('status_label', [Format::class, 'statusLabel']));
        $this->twig->addGlobal('csp_nonce', 'nonce');
        $this->twig->addGlobal('app_env', 'test');
        $this->twig->addGlobal('base_url', '/');
        $this->twig->addGlobal('current_path', '/admin/journal');
        $this->twig->addGlobal('auth', new Auth($this->session));
        $this->twig->addGlobal('flash', new Flash($this->session));
        $this->twig->addGlobal('csrf', new CsrfGuard($this->session));
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function data(array $override = []): array
    {
        return array_merge([
            'entries' => [
                ['at' => '2026-12-15T07:30:00Z', 'action' => 'Suppression (logique)', 'user_name' => 'Admin Papeterie', 'target' => 'Client n°6', 'detail' => 'Client « Client essai »'],
                ['at' => '2026-12-15T07:10:00Z', 'action' => 'Connexion échouée', 'user_name' => null, 'target' => 'Compte n°3', 'detail' => 'E-mail saisi : employe@papeterie.test'],
            ],
            'page' => 1,
            'totalPages' => 1,
            'total' => 2,
            'first' => 1,
            'last' => 2,
            'filter' => ['action' => '', 'user' => '', 'from' => '', 'to' => '', 'error' => null, 'active' => false, 'where' => [], 'bindings' => [], 'params' => []],
            'actions' => [['value' => 'login_failed', 'label' => 'Connexion échouée'], ['value' => 'delete_soft', 'label' => 'Suppression (logique)']],
            'users' => [['id' => 1, 'name' => 'Admin Papeterie'], ['id' => 3, 'name' => 'Employe Test']],
            'params' => [],
        ], $override);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data, string $role = 'administrateur'): string
    {
        $this->session->set('user', ['id' => 1, 'name' => 'Admin Papeterie', 'role' => $role]);

        return $this->twig->render('admin/journal.twig', $data);
    }

    public function testEachLineShowsItsDateInTheTimezoneOfTheApplicationAndItsTexts(): void
    {
        $html = $this->render($this->data());

        // 07:30 UTC = 10:30 à Antananarivo.
        $this->assertStringContainsString('15/12/2026 10:30', $html);
        $this->assertStringContainsString('Suppression (logique)', $html);
        $this->assertStringContainsString('Client n°6', $html);
        $this->assertStringContainsString('Client « Client essai »', $html);
        $this->assertStringContainsString('2 lignes', $html);
        $this->assertStringContainsString('Lignes 1 à 2 sur 2', $html);
    }

    public function testALineWithoutPersonSaysThatNobodyWasLoggedIn(): void
    {
        $html = $this->render($this->data());

        $this->assertStringContainsString('Personne (non connecté)', $html);
        $this->assertSame(1, substr_count($html, 'Personne (non connecté)'));
    }

    public function testWhatComesFromTheDatabaseIsEscaped(): void
    {
        $html = $this->render($this->data([
            'entries' => [['at' => '2026-12-15T07:30:00Z', 'action' => 'Connexion échouée', 'user_name' => '<b>Pirate</b>', 'target' => '', 'detail' => '<script>alert(1)</script>']],
            'total' => 1,
            'last' => 1,
        ]));

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<b>Pirate</b>', $html);
    }

    public function testTheFiltersFormIsAGetFormAndKeepsTheChosenValues(): void
    {
        $filter = ['action' => 'login_failed', 'user' => '3', 'from' => '2026-12-01', 'to' => '2026-12-31', 'error' => null, 'active' => true, 'where' => ['x'], 'bindings' => [], 'params' => []];
        $html = $this->render($this->data(['filter' => $filter]));

        $this->assertMatchesRegularExpression('/<form method="get" action="\/admin\/journal"/', $html);
        $this->assertMatchesRegularExpression('/<option value="login_failed" selected>/', $html);
        $this->assertMatchesRegularExpression('/<option value="3" selected>Employe Test<\/option>/', $html);
        $this->assertStringContainsString('value="2026-12-01"', $html);
        $this->assertStringContainsString('value="2026-12-31"', $html);
        $this->assertStringContainsString('Effacer les filtres', $html);
        $this->assertStringContainsString('trouvée', $html);
    }

    public function testADateErrorIsShownWithAnAlert(): void
    {
        $filter = ['action' => '', 'user' => '', 'from' => 'hier', 'to' => '', 'error' => 'Une date n\'est pas valide', 'active' => false, 'where' => [], 'bindings' => [], 'params' => []];
        $html = $this->render($this->data(['filter' => $filter]));

        $this->assertStringContainsString('role="alert" id="filter-error"', $html);
        $this->assertStringContainsString('aria-invalid="true"', $html);
    }

    public function testNoLineForTheFiltersGivesAMessageAndALinkToClearThem(): void
    {
        $filter = ['action' => 'login_failed', 'user' => '', 'from' => '', 'to' => '', 'error' => null, 'active' => true, 'where' => ['x'], 'bindings' => [], 'params' => ['action' => 'login_failed']];
        $html = $this->render($this->data(['entries' => [], 'total' => 0, 'first' => 0, 'last' => 0, 'filter' => $filter]));

        $this->assertStringContainsString('Aucune ligne du journal ne correspond aux filtres choisis.', $html);
        $this->assertStringContainsString('Effacer les filtres', $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testAnEmptyJournalExplainsWhenALineAppears(): void
    {
        $html = $this->render($this->data(['entries' => [], 'total' => 0, 'first' => 0, 'last' => 0]));

        $this->assertStringContainsString('Le journal est vide', $html);
        $this->assertStringNotContainsString('<form method="get"', $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testThePaginationLinksKeepTheFilters(): void
    {
        $html = $this->render($this->data([
            'page' => 2,
            'totalPages' => 3,
            'total' => 40,
            'first' => 16,
            'last' => 30,
            'params' => ['action' => 'login_failed', 'user' => '3'],
        ]));

        $this->assertStringContainsString('href="/admin/journal?action=login_failed&amp;user=3&amp;page=1"', $html);
        $this->assertStringContainsString('href="/admin/journal?action=login_failed&amp;user=3&amp;page=3"', $html);
        $this->assertStringContainsString('Page 2 / 3', $html);
    }

    public function testTheMenuShowsTheJournalLinkToAdministratorsOnly(): void
    {
        $this->assertStringContainsString('href="/admin/journal"', $this->render($this->data(), 'administrateur'));
        $this->assertStringNotContainsString('href="/admin/journal" class', $this->render($this->data(), 'gestionnaire'));
        $this->assertStringNotContainsString('Journal</a>', $this->render($this->data(), 'gestionnaire'));
        $this->assertStringNotContainsString('Journal</a>', $this->render($this->data(), 'utilisateur'));
    }

    public function testTheJournalLinkOfTheMenuIsMarkedAsTheCurrentPage(): void
    {
        $html = $this->render($this->data(), 'administrateur');

        $this->assertMatchesRegularExpression('/<a href="\/admin\/journal" class="is-active" aria-current="page">Journal<\/a>/', $html);
    }
}
