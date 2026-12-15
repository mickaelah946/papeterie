<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\JournalController;
use App\Utils\AuditFilter;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class JournalControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    /** @var list<array{string, array<int, mixed>}> les requêtes de lecture du journal : texte SQL et valeurs */
    private $listQueries = [];

    /** @var list<array{string, array<int, mixed>}> les requêtes de comptage */
    private $countQueries = [];

    /** @var array<string, mixed>|null les données envoyées à la page */
    private $page;

    /** @var string le fuseau de PHP avant le test, remis en place après */
    private $timezone;

    protected function setUp(): void
    {
        // Les bornes des dates dépendent du fuseau : on le fixe pour que le test
        // donne le même résultat sur toutes les machines.
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();
        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField'])
            ->getMock();
        $this->app->method('render')->willReturnCallback(function (string $template, array $data): void {
            $this->assertSame('admin/journal', $template);
            $this->page = $data;
        });
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    /**
     * @param array<string, mixed>              $query
     * @param list<array<string, mixed>>        $rows
     * @param list<array<string, mixed>>|null   $users
     */
    private function visit(array $query, int $total, array $rows, ?array $users = null): void
    {
        $request = new Request([
            'url' => '/admin/journal',
            'base' => '/',
            'method' => 'GET',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection(),
        ]);
        // Request::init() remplit « query » avec $_GET : on pose nos paramètres après, sans toucher à $_GET.
        $request->query = new Collection($query);
        $this->app->method('request')->willReturn($request);

        $this->db->method('fetchField')->willReturnCallback(function (string $sql, array $params = []) use ($total) {
            $this->countQueries[] = [$sql, $params];

            return $total;
        });
        $accounts = $users ?? [['id' => 1, 'name' => 'Admin Papeterie'], ['id' => 3, 'name' => 'Employe Test']];
        $this->db->method('fetchAll')->willReturnCallback(function (string $sql, array $params = []) use ($rows, $accounts) {
            if (strpos($sql, 'FROM audit_log') !== false) {
                $this->listQueries[] = [$sql, $params];

                return $rows;
            }

            return $accounts;
        });

        (new JournalController($this->app, $this->db))->index();
    }

    /**
     * @return array<string, mixed>
     */
    private function page(): array
    {
        if ($this->page === null) {
            $this->fail('La page n\'a pas été affichée');
        }

        return $this->page;
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function row(array $override = []): array
    {
        return array_merge([
            'id' => 4,
            'action' => 'delete_soft',
            'target_type' => 'customer',
            'target_id' => 6,
            'detail' => 'Client « Client essai »',
            'created_at' => '2026-12-15T07:30:00Z',
            'user_name' => 'Admin Papeterie',
        ], $override);
    }

    public function testTheNewestLineComesFirstAndAPageHasFifteenLines(): void
    {
        $this->visit([], 40, [$this->row()]);

        $this->assertCount(1, $this->listQueries);
        [$sql, $params] = $this->listQueries[0];
        $this->assertStringContainsString('ORDER BY a.created_at DESC, a.id DESC', $sql);
        $this->assertStringContainsString('LIMIT ? OFFSET ?', $sql);
        $this->assertSame([15, 0], $params);

        $page = $this->page();
        $this->assertSame(40, $page['total']);
        $this->assertSame(3, $page['totalPages']);
        $this->assertSame(1, $page['page']);
        $this->assertSame(1, $page['first']);
        $this->assertSame(1, $page['last']);
    }

    public function testASecondPageSkipsTheFirstFifteenLines(): void
    {
        $this->visit(['page' => '2'], 40, [$this->row()]);

        $this->assertSame([15, 15], $this->listQueries[0][1]);
        $this->assertSame(2, $this->page()['page']);
        $this->assertSame(16, $this->page()['first']);
    }

    public function testAPageBeyondTheLastShowsTheLastPage(): void
    {
        $this->visit(['page' => '99'], 40, [$this->row()]);

        $this->assertSame([15, 30], $this->listQueries[0][1]);
        $this->assertSame(3, $this->page()['page']);
    }

    public function testEachLineIsReadyToDisplay(): void
    {
        $this->visit([], 2, [
            $this->row(),
            $this->row(['id' => 3, 'action' => 'login_failed', 'target_type' => 'user', 'target_id' => 3, 'detail' => 'E-mail saisi : employe@papeterie.test', 'user_name' => null]),
        ]);

        $entries = $this->page()['entries'];
        $this->assertSame(
            ['at' => '2026-12-15T07:30:00Z', 'action' => 'Suppression (logique)', 'user_name' => 'Admin Papeterie', 'target' => 'Client n°6', 'detail' => 'Client « Client essai »'],
            $entries[0]
        );
        $this->assertSame(
            ['at' => '2026-12-15T07:30:00Z', 'action' => 'Connexion échouée', 'user_name' => null, 'target' => 'Compte n°3', 'detail' => 'E-mail saisi : employe@papeterie.test'],
            $entries[1]
        );
    }

    public function testALineWithoutTargetOrDetailStaysEmpty(): void
    {
        $this->visit([], 1, [$this->row(['action' => 'login_failed', 'target_type' => null, 'target_id' => null, 'detail' => null, 'user_name' => null])]);

        $entry = $this->page()['entries'][0];
        $this->assertSame('', $entry['target']);
        $this->assertSame('', $entry['detail']);
        $this->assertNull($entry['user_name']);
    }

    public function testATargetWithoutNumberShowsOnlyItsType(): void
    {
        $this->visit([], 1, [$this->row(['target_type' => 'product', 'target_id' => null])]);

        $this->assertSame('Produit', $this->page()['entries'][0]['target']);
    }

    public function testAnActionOrTargetUnknownToTheCodeIsShownAsItIsInTheBase(): void
    {
        $this->visit([], 1, [$this->row(['action' => 'ancienne_action', 'target_type' => 'ancienne_cible', 'target_id' => 2])]);

        $entry = $this->page()['entries'][0];
        $this->assertSame('ancienne_action', $entry['action']);
        $this->assertSame('ancienne_cible n°2', $entry['target']);
    }

    public function testAnEmptyJournalShowsNoLine(): void
    {
        $this->visit([], 0, []);

        $page = $this->page();
        $this->assertSame([], $page['entries']);
        $this->assertSame(0, $page['first']);
        $this->assertSame(0, $page['last']);
        $this->assertSame(1, $page['totalPages']);
        $this->assertFalse($page['filter']['active']);
    }

    public function testFiltersAreAppliedToBothTheCountAndTheList(): void
    {
        $query = ['action' => 'login_failed', 'user' => '3', 'from' => '2026-12-01', 'to' => '2026-12-31', 'page' => '2'];
        $this->visit($query, 20, [$this->row()]);

        $conditions = ['a.action = ?', 'a.user_id = ?', 'a.created_at >= ?', 'a.created_at <= ?'];
        $values = ['login_failed', 3, '2026-12-01T00:00:00Z', '2026-12-31T23:59:59Z'];

        [$countSql, $countParams] = $this->countQueries[0];
        $this->assertStringContainsString('WHERE ' . implode(' AND ', $conditions), $countSql);
        $this->assertSame($values, $countParams);

        [$listSql, $listParams] = $this->listQueries[0];
        $this->assertStringContainsString('WHERE ' . implode(' AND ', $conditions), $listSql);
        $this->assertSame(array_merge($values, [15, 15]), $listParams);

        $page = $this->page();
        $this->assertTrue($page['filter']['active']);
        // La pagination garde les filtres (et seulement eux) dans les adresses.
        $this->assertSame(['action' => 'login_failed', 'user' => '3', 'from' => '2026-12-01', 'to' => '2026-12-31'], $page['params']);
    }

    public function testWithoutFilterThereIsNoWhereAtAll(): void
    {
        $this->visit([], 5, [$this->row()]);

        $this->assertStringNotContainsString('WHERE', $this->countQueries[0][0]);
        $this->assertStringNotContainsString('WHERE', $this->listQueries[0][0]);
        $this->assertSame([], $this->countQueries[0][1]);
    }

    public function testNothingReceivedInTheAddressIsPastedInTheSql(): void
    {
        $this->visit(
            ['action' => "login_failed' OR '1'='1", 'user' => '3; DROP TABLE users', 'from' => "2026-12-01'--", 'page' => '1 OR 1=1', 'sort' => 'id; DROP'],
            5,
            [$this->row()]
        );

        foreach ([$this->countQueries[0][0], $this->listQueries[0][0]] as $sql) {
            $this->assertStringNotContainsString('DROP', $sql);
            $this->assertStringNotContainsString('OR 1', $sql);
            $this->assertStringNotContainsString("'1'", $sql);
        }
        // Action et personne refusées : aucun filtre. La date fausse donne un message.
        $this->assertSame([15, 0], $this->listQueries[0][1]);
        $this->assertSame(AuditFilter::ERROR_DATE, $this->page()['filter']['error']);
    }

    public function testThePageGetsTheListsForTheFilterMenus(): void
    {
        $this->visit([], 1, [$this->row()]);

        $page = $this->page();
        $this->assertSame(
            [
                ['value' => 'login_failed', 'label' => 'Connexion échouée'],
                ['value' => 'role_changed', 'label' => 'Changement de rôle'],
                ['value' => 'delete_soft', 'label' => 'Suppression (logique)'],
                ['value' => 'delete_hard', 'label' => 'Suppression définitive'],
            ],
            $page['actions']
        );
        $this->assertSame([['id' => 1, 'name' => 'Admin Papeterie'], ['id' => 3, 'name' => 'Employe Test']], $page['users']);
    }
}
