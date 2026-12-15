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

    /** @var string le fuseau de PHP avant le test, remis en place après */
    private $timezone;

    /** @var list<array{string, array<int, mixed>}> les requêtes de comptage envoyées à la base : texte SQL et valeurs */
    private $counts = [];

    protected function setUp(): void
    {
        // Les bornes du jour dépendent du fuseau : on le fixe pour que le test donne le même résultat sur toutes les machines.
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
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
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
        // Chiffres de démonstration : 131 000 Ar, 4 clients, 2 commandes aujourd'hui, 5 commandes en attente
        // (5 en attente, alors que la période n'en compte que 3 « En cours » : la tuile ne suit pas la période).
        $this->db->method('fetchField')->willReturnCallback(static function (string $sql): string {
            if (strpos($sql, 'order_lines') !== false) {
                return '131000';
            }
            if (strpos($sql, 'FROM customers') !== false) {
                return '4';
            }

            return strpos($sql, 'status = ?') !== false ? '5' : '2';
        });
    }

    /**
     * Note les requêtes de comptage envoyées à la base (texte SQL et valeurs, dans $this->counts) ; la réponse à chacune est « 0 ».
     */
    private function recordCounts(): void
    {
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('fetchField')->willReturnCallback(function (string $sql, array $params = []): string {
            $this->counts[] = [$sql, $params];

            return '0';
        });
    }

    /**
     * Les valeurs envoyées avec la requête qui compte les commandes d'aujourd'hui.
     *
     * @return array<int, mixed>
     */
    private function todayParams(): array
    {
        foreach ($this->counts as [$sql, $params]) {
            if (strpos($sql, 'created_at >= ? AND created_at < ?') !== false) {
                return $params;
            }
        }
        $this->fail('La requête des commandes du jour n\'a pas été envoyée.');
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
                    return $data['bars'] === null && $data['line'] === null && $data['revenue'] === 0 && $data['orders_total'] === 0
                        && $data['orders_today'] === 0 && $data['orders_pending'] === 0;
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

    public function testTodayAndPendingOrdersComeFromTheDatabase(): void
    {
        $this->get();
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with('dashboard/index', $this->callback(static function (array $data): bool {
                return $data['orders_today'] === 2 && $data['orders_pending'] === 5;
            }));

        $this->controller()->index();
    }

    public function testTodayAndPendingOrdersDoNotFollowThePeriod(): void
    {
        $this->get(['from' => '2026-11-15', 'to' => '2026-12-02']);
        $this->recordCounts();

        $this->controller()->index();

        // Le jour est celui d'aujourd'hui (le 7 décembre), pas la fin de la période demandée.
        $this->assertSame(['2026-12-07T00:00:00Z', '2026-12-08T00:00:00Z'], $this->todayParams());
    }

    public function testTodayAndPendingOrdersAreStillGivenWhenThePeriodIsInvalid(): void
    {
        $this->get(['from' => 'hier', 'to' => '2026-12-07']);
        $this->stubSeedData();

        $this->app->expects($this->once())
            ->method('render')
            ->with('dashboard/index', $this->callback(static function (array $data): bool {
                return is_string($data['error']) && $data['orders_today'] === 2 && $data['orders_pending'] === 5;
            }));

        $this->controller()->index();
    }

    public function testPendingOrdersAreTheOnesInProgressWhateverTheirDate(): void
    {
        $this->get();
        $this->recordCounts();

        $this->controller()->index();

        $found = [];
        foreach ($this->counts as [$sql, $params]) {
            if (strpos($sql, 'status = ?') !== false) {
                $found[] = [$sql, $params];
            }
        }
        $this->assertCount(1, $found);
        $this->assertSame(['en_cours'], $found[0][1]);
        // Aucune condition de date : une commande en cours depuis des semaines compte aussi.
        $this->assertStringNotContainsString('created_at', $found[0][0]);
    }

    public function testTheDayIsTheLocalDayOfTheApplicationConvertedToUtc(): void
    {
        // À Madagascar (UTC+3), le 7 décembre commence le 6 à 21 h 00 UTC : une commande passée à 01 h 00 est du 7.
        date_default_timezone_set('Indian/Antananarivo');
        $this->get();
        $this->recordCounts();

        $this->controller()->index();

        $this->assertSame(['2026-12-06T21:00:00Z', '2026-12-07T21:00:00Z'], $this->todayParams());
    }

    public function testTheDayOfAClockChangeIsTwentyThreeHoursLong(): void
    {
        // En France, le 29 mars 2026 est le jour du passage à l'heure d'été : ce jour-là dure 23 heures.
        date_default_timezone_set('Europe/Paris');
        $this->app->method('request')->willReturn(new Request(['url' => '/dashboard', 'base' => '/', 'method' => 'GET', 'type' => '', 'query' => new Collection(), 'data' => new Collection()]));
        $this->recordCounts();
        $controller = new class ($this->app, $this->db) extends DashboardController {
            protected function today(): string
            {
                return '2026-03-29';
            }
        };

        $controller->index();

        $this->assertSame(['2026-03-28T23:00:00Z', '2026-03-29T22:00:00Z'], $this->todayParams());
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
