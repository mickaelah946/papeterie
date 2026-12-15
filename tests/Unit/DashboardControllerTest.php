<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\DashboardController;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Tableau de bord : la date du jour est fixée au 7 décembre 2026 (comme dans les données de démonstration).
 */
class DashboardControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request'])
            ->getMock();
        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField'])
            ->getMock();
    }

    private function controller(): DashboardController
    {
        return new class ($this->app, $this->db) extends DashboardController {
            protected function today(): string
            {
                return '2026-12-07';
            }
        };
    }

    /**
     * @param array<string, mixed> $query
     */
    private function get(array $query = []): void
    {
        $request = new Request(['url' => '/dashboard', 'base' => '/', 'method' => 'GET', 'type' => '', 'query' => new Collection(), 'data' => new Collection()]);
        // Request::init() remplit « query » avec $_GET : on pose nos paramètres après, sans toucher à $_GET.
        $request->query = new Collection($query);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * Les requêtes du tableau de bord, reconnues à leur texte (chiffres de démonstration).
     */
    private function stubSeedData(): void
    {
        $this->db->method('fetchAll')->willReturnCallback(static function (string $sql): array {
            if (strpos($sql, 'GROUP BY status') !== false) {
                return [['status' => 'annulee', 'n' => 1], ['status' => 'en_cours', 'n' => 3], ['status' => 'livree', 'n' => 2]];
            }
            if (strpos($sql, 'GROUP BY day') !== false) {
                return [
                    ['day' => '2026-12-02', 'revenue' => 40000, 'orders' => 1],
                    ['day' => '2026-12-03', 'revenue' => 44000, 'orders' => 1],
                    ['day' => '2026-12-05', 'revenue' => 39500, 'orders' => 2],
                    ['day' => '2026-12-07', 'revenue' => 7500, 'orders' => 1],
                ];
            }

            return [
                ['name' => 'Stylo bleu', 'quantity' => 26],
                ['name' => 'Cahier 96 pages', 'quantity' => 25],
            ];
        });
        $this->db->method('fetchField')->willReturnCallback(static function (string $sql): string {
            if (strpos($sql, 'FROM orders') !== false) {
                return '2';
            }

            return strpos($sql, 'order_lines') !== false ? '131000' : '4';
        });
    }

    public function testDefaultPeriodIsTheCurrentMonthUpToToday(): void
    {
        $this->get();
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return $data['from'] === '2026-12-01'
                        && $data['to'] === '2026-12-07'
                        && $data['inputFrom'] === '2026-12-01'
                        && $data['inputTo'] === '2026-12-07'
                        && $data['today'] === '2026-12-07'
                        && $data['error'] === null;
                })
            );

        $this->controller()->index();
    }

    public function testOrdersTodayCountsOnlyTheCurrentDayWhateverThePeriod(): void
    {
        $this->get(['from' => '2026-11-01', 'to' => '2026-11-30']);
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return $data['orders_today'] === 2 && $data['from'] === '2026-11-01';
                })
            );

        $this->controller()->index();
    }

    public function testOrdersTodayIsCountedBetweenMidnightAndTheEndOfToday(): void
    {
        $this->get();

        $seen = [];
        $db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField'])
            ->getMock();
        $db->method('fetchAll')->willReturn([]);
        $db->method('fetchField')->willReturnCallback(static function (string $sql, array $params = []) use (&$seen): string {
            if (strpos($sql, 'FROM orders') !== false) {
                $seen = $params;
            }

            return '0';
        });
        $controller = new class ($this->app, $db) extends DashboardController {
            protected function today(): string
            {
                return '2026-12-07';
            }
        };
        $controller->index();

        $this->assertSame(['2026-12-07T00:00:00Z', '2026-12-07T23:59:59Z'], $seen);
    }

    public function testFiguresComeFromTheDatabase(): void
    {
        $this->get();
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return $data['revenue'] === 131000
                        && $data['orders_total'] === 6
                        && $data['statuses'] === ['en_cours' => 3, 'livree' => 2, 'annulee' => 1]
                        && $data['customers_total'] === 4;
                })
            );

        $this->controller()->index();
    }

    public function testDailyRevenueFillsDaysWithoutSalesWithZero(): void
    {
        $this->get();
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    $values = array_column($data['days'], 'value');
                    $labels = array_column($data['days'], 'label');

                    return $values === [0, 40000, 44000, 0, 39500, 0, 7500]
                        && array_sum($values) === $data['revenue']
                        && $labels === ['01/12', '02/12', '03/12', '04/12', '05/12', '06/12', '07/12']
                        && $data['days'][4]['detail'] === '2 commandes'
                        && $data['days'][3]['detail'] === 'Aucune commande'
                        && $data['days'][1]['title'] === '02/12/2026';
                })
            );

        $this->controller()->index();
    }

    public function testChartsAreBuiltFromTheFigures(): void
    {
        $this->get();
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return count($data['bars']['rows']) === 2
                        && $data['bars']['rows'][0]['label'] === 'Stylo bleu'
                        && $data['line']['peak']['value'] === 44000
                        && $data['line']['peak']['title'] === '03/12/2026';
                })
            );

        $this->controller()->index();
    }

    public function testNoSaleMeansNoCharts(): void
    {
        $this->get();
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return $data['bars'] === null && $data['line'] === null && $data['revenue'] === 0 && $data['orders_total'] === 0;
                })
            );

        $this->controller()->index();
    }

    public function testPeriodBoundsAreBoundParametersCoveringWholeDays(): void
    {
        $this->get(['from' => '2026-11-15', 'to' => '2026-12-02']);

        $this->db->expects($this->atLeastOnce())
            ->method('fetchAll')
            ->with($this->anything(), ['2026-11-15T00:00:00Z', '2026-12-02T23:59:59Z'])
            ->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->controller()->index();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function badPeriodProvider(): array
    {
        return [
            'date impossible' => [['from' => '2026-02-31', 'to' => '2026-12-07']],
            'texte' => [['from' => 'hier', 'to' => 'aujourd\'hui']],
            'format francais' => [['from' => '01/12/2026', 'to' => '07/12/2026']],
            'fin absente' => [['from' => '2026-12-01']],
            'debut apres la fin' => [['from' => '2026-12-07', 'to' => '2026-12-01']],
            'plus d\'un an' => [['from' => '2024-01-01', 'to' => '2026-12-07']],
            'tableaux' => [['from' => ['2026-12-01'], 'to' => ['2026-12-07']]],
            'injection' => [['from' => "2026-12-01' OR '1'='1", 'to' => '2026-12-07']],
        ];
    }

    /**
     * @dataProvider badPeriodProvider
     *
     * @param array<string, mixed> $query
     */
    public function testInvalidPeriodShowsAMessageAndTheDefaultPeriod(array $query): void
    {
        $this->get($query);
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'dashboard/index',
                $this->callback(static function (array $data): bool {
                    return is_string($data['error']) && $data['from'] === '2026-12-01' && $data['to'] === '2026-12-07';
                })
            );

        $this->controller()->index();
    }

    /**
     * La saisie invalide reste dans les champs du formulaire (texte seulement, 30 caractères au plus),
     * alors que les chiffres affichent la période par défaut.
     */
    public function testInvalidPeriodKeepsWhatWasTypedInTheFormFields(): void
    {
        $this->get(['from' => '  2026-12-07 ', 'to' => '2026-12-01']);
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->app->expects($this->once())
            ->method('render')
            ->with('dashboard/index', $this->callback(static function (array $data): bool {
                return $data['error'] === 'La date de début doit être avant la date de fin.'
                    && $data['inputFrom'] === '2026-12-07'
                    && $data['inputTo'] === '2026-12-01'
                    && $data['from'] === '2026-12-01'
                    && $data['to'] === '2026-12-07';
            }));

        $this->controller()->index();
    }

    public function testInvalidPeriodDoesNotEchoArraysOrVeryLongText(): void
    {
        $this->get(['from' => ['2026-12-01'], 'to' => str_repeat('x', 500)]);
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->app->expects($this->once())
            ->method('render')
            ->with('dashboard/index', $this->callback(static function (array $data): bool {
                return $data['inputFrom'] === '' && $data['inputTo'] === str_repeat('x', 30);
            }));

        $this->controller()->index();
    }

    public function testOneDayPeriodIsAccepted(): void
    {
        $this->get(['from' => '2026-12-03', 'to' => '2026-12-03']);
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturn('0');

        $this->app->expects($this->once())
            ->method('render')
            ->with('dashboard/index', $this->callback(static function (array $data): bool {
                return $data['error'] === null && $data['from'] === '2026-12-03' && count($data['days']) === 1;
            }));

        $this->controller()->index();
    }
}
