<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\DashboardController;
use App\Controller\OrderController;
use App\Utils\Auth;
use App\Utils\Config;
use App\Utils\CsrfGuard;
use App\Utils\DatabaseFactory;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\util\Collection;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

/**
 * Les totaux du tableau de bord sont les mêmes que ceux de la liste des commandes.
 *
 * Ce test n'utilise pas de faux : il crée une vraie base SQLite temporaire avec schema.sql et seed.sql,
 * puis lit les mêmes chiffres par le tableau de bord et par la liste filtrée (mêmes dates, mêmes statuts).
 */
class DashboardTotalsMatchListsTest extends TestCase
{
    public const TODAY = '2026-12-07';

    /** @var string */
    private $dbPath;

    /** @var SimplePdo */
    private $db;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/papeterie_totals_' . uniqid('', true) . '.sqlite';
        $config = new Config(['database' => ['driver' => 'sqlite', 'file_path' => $this->dbPath]]);
        $this->db = DatabaseFactory::create($config);

        $root = dirname(__DIR__, 2) . '/database/';
        $this->db->exec((string) file_get_contents($root . 'schema.sql'));
        $this->db->exec((string) file_get_contents($root . 'seed.sql'));
    }

    protected function tearDown(): void
    {
        // Fermer la connexion avant de supprimer le fichier : Windows verrouille un fichier SQLite ouvert.
        unset($this->db);
        gc_collect_cycles();

        if (is_file($this->dbPath)) {
            @unlink($this->dbPath);
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param callable(Engine): object $makeController
     *
     * @return array<string, mixed> Les données données à la vue
     */
    private function rendered(callable $makeController, array $query): array
    {
        $captured = [];
        $app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'redirect', 'notFound'])
            ->getMock();
        $request = new Request(['url' => '/x', 'base' => '/', 'method' => 'GET', 'type' => '', 'query' => new Collection(), 'data' => new Collection()]);
        $request->query = new Collection($query);
        $app->method('request')->willReturn($request);
        $app->method('render')->willReturnCallback(static function (string $view, array $data = []) use (&$captured): void {
            $captured = $data;
        });

        $controller = $makeController($app);
        $controller->index(); // @phpstan-ignore-line

        return $captured;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function dashboard(array $query): array
    {
        return $this->rendered(function (Engine $app): object {
            return new class ($app, $this->db) extends DashboardController {
                protected function today(): string
                {
                    return DashboardTotalsMatchListsTest::TODAY;
                }
            };
        }, $query);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function orderList(array $query): array
    {
        return $this->rendered(function (Engine $app): object {
            $session = new ArraySession();
            $auth = new Auth($session);
            $auth->login(1, 'Admin', Auth::ROLE_ADMIN);

            return new OrderController($app, $this->db, $auth, new Flash($session), new CsrfGuard($session));
        }, $query);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{count: int, revenue: int}
     */
    private function listFigures(array $query): array
    {
        $first = $this->orderList($query);
        $count = (int) $first['total'];
        $revenue = 0;
        for ($page = 1; $page <= (int) $first['totalPages']; $page++) {
            $data = $this->orderList($query + ['page' => (string) $page]);
            foreach ($data['orders'] as $order) {
                if ($order['status'] !== 'annulee') {
                    $revenue += (int) $order['total'];
                }
            }
        }

        return ['count' => $count, 'revenue' => $revenue];
    }

    public function testOrderCountAndRevenueMatchTheOrderList(): void
    {
        $period = ['from' => '2026-12-01', 'to' => self::TODAY];
        $dashboard = $this->dashboard($period);
        $list = $this->listFigures($period);

        $this->assertGreaterThan(0, $list['count']);
        $this->assertSame($list['count'], $dashboard['orders_total']);
        $this->assertSame($list['revenue'], $dashboard['revenue']);
    }

    public function testEachStatusCountMatchesTheListFilteredByThatStatus(): void
    {
        $period = ['from' => '2026-12-01', 'to' => self::TODAY];
        $dashboard = $this->dashboard($period);

        foreach (['en_cours', 'livree', 'annulee'] as $status) {
            $list = $this->orderList($period + ['status' => $status]);
            $this->assertSame((int) $list['total'], $dashboard['statuses'][$status], 'statut ' . $status);
        }
    }

    public function testOrdersTodayMatchesTheListFilteredOnToday(): void
    {
        $dashboard = $this->dashboard(['from' => '2026-12-01', 'to' => self::TODAY]);
        $list = $this->orderList(['from' => self::TODAY, 'to' => self::TODAY]);

        $this->assertSame((int) $list['total'], $dashboard['orders_today']);
        $this->assertSame(1, $dashboard['orders_today']);
    }

    public function testCustomersTotalMatchesTheNumberOfActiveCustomers(): void
    {
        $dashboard = $this->dashboard([]);

        $this->assertSame(
            (int) $this->db->fetchField('SELECT COUNT(*) FROM customers WHERE deleted_at IS NULL'),
            $dashboard['customers_total']
        );
    }
}
