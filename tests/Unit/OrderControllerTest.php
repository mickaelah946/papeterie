<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\OrderController;
use App\Model\Order;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Format;
use App\Utils\OrderFilter;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class OrderControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    /** @var Order&MockObject le faux modèle des commandes : la vraie base est testée dans OrderModelTest */
    private $orders;

    /** @var ArraySession */
    private $session;

    /** @var Auth */
    private $auth;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Response */
    private $response;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect', 'notFound'])
            ->getMock();
        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField', 'insert', 'delete', 'transaction'])
            ->getMock();
        $this->orders = $this->getMockBuilder(Order::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findWithDetails', 'statusOf', 'add', 'changeStatus', 'lockStatus'])
            ->getMock();

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
    }

    private function controller(): OrderController
    {
        $controller = new class ($this->app, $this->db, $this->auth, new Flash($this->session), $this->csrf) extends OrderController {
            /** @var Order le faux modèle donné par le test */
            public $model;

            protected function orders(SimplePdo $db): Order
            {
                return $this->model;
            }
        };
        $controller->model = $this->orders;

        return $controller;
    }

    /**
     * Le modèle trouve cette commande (avec son client et la personne qui l'a saisie).
     *
     * @param array<string, mixed> $row
     */
    private function stubOrder(array $row): void
    {
        $this->orders->method('findWithDetails')->willReturn($row);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $data
     */
    private function request(array $query = [], array $data = []): void
    {
        $request = new Request(['url' => '/orders', 'base' => '/', 'method' => $data === [] ? 'GET' : 'POST', 'type' => '', 'query' => new Collection(), 'data' => new Collection($data)]);
        // Request::init() remplit « query » avec $_GET : on pose nos paramètres après, sans toucher à $_GET.
        $request->query = new Collection($query);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * Les deux requêtes qui alimentent le formulaire : clients, puis produits (reconnues à leur texte).
     */
    private function stubCatalog(): void
    {
        $this->db->method('fetchAll')->willReturnCallback(static function (string $sql): array {
            if (strpos($sql, 'FROM customers') !== false) {
                return [['id' => 2, 'name' => 'Cabinet Rakoto'], ['id' => 4, 'name' => 'Association Fihavanana']];
            }

            return [
                ['id' => 1, 'name' => 'Cahier 96 pages', 'price' => 1500, 'category' => 'Cahiers'],
                ['id' => 3, 'name' => 'Stylo bleu', 'price' => 500, 'category' => 'Stylos et crayons'],
                ['id' => 6, 'name' => 'Ramette papier A4', 'price' => 18000, 'category' => 'Papier'],
            ];
        });
    }

    // ------------------------------------------------------------------
    // Liste
    // ------------------------------------------------------------------

    public function testIndexOfAUserOnlyCountsAndListsHisOwnOrders(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->request();

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->stringContains('WHERE o.user_id = ?'), [3])
            ->willReturn('2');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalAnd($this->stringContains('WHERE o.user_id = ?'), $this->stringContains('LIMIT ? OFFSET ?')), [3, 10, 0])
            ->willReturn([['id' => 6]]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['orders'] === [['id' => 6]]
                    && $data['page'] === 1
                    && $data['totalPages'] === 1
                    && $data['total'] === 2
                    && $data['first'] === 1
                    && $data['last'] === 1
                    // tri par défaut : les plus récentes d'abord, rien à garder dans les adresses
                    && $data['sort'] === 'id'
                    && $data['dir'] === 'desc'
                    && $data['params'] === []
                    && array_keys($data['headers']) === ['id', 'date', 'customer', 'status', 'total']
                    && $data['headers']['id']['aria'] === 'descending'
                    && $data['headers']['id']['query'] === 'sort=id&dir=asc'
                    && $data['headers']['total']['query'] === 'sort=total&dir=asc';
            }));

        $this->controller()->index();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function orderSortProvider(): array
    {
        return [
            'par defaut' => [[], 'ORDER BY o.id DESC'],
            'total decroissant' => [['sort' => 'total', 'dir' => 'desc'], 'ORDER BY total DESC, o.id DESC'],
            'total croissant' => [['sort' => 'total'], 'ORDER BY total ASC, o.id DESC'],
            'client' => [['sort' => 'customer'], 'ORDER BY c.name COLLATE NOCASE ASC, o.id DESC'],
            'date' => [['sort' => 'date', 'dir' => 'asc'], 'ORDER BY o.created_at ASC, o.id DESC'],
            'statut' => [['sort' => 'status'], 'ORDER BY o.status ASC, o.id DESC'],
            'numero croissant' => [['sort' => 'id', 'dir' => 'asc'], 'ORDER BY o.id ASC'],
            'sens invalide' => [['sort' => 'total', 'dir' => 'x'], 'ORDER BY total ASC, o.id DESC'],
            'colonne inconnue' => [['sort' => 'user_id; DROP TABLE orders'], 'ORDER BY o.id DESC'],
            'colonne cachee' => [['sort' => 'user_id'], 'ORDER BY o.id DESC'],
            'tableau' => [['sort' => ['total']], 'ORDER BY o.id DESC'],
        ];
    }

    /**
     * Seules les clés de la liste autorisée choisissent l'ordre, et le tri ne retire pas le filtre « mes commandes ».
     *
     * @dataProvider orderSortProvider
     *
     * @param array<string, mixed> $query
     */
    public function testIndexSortComesFromAnAllowedListAndKeepsTheUserFilter(array $query, string $expectedOrderBy): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->request($query);
        $this->db->method('fetchField')->willReturn('4');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with(
                $this->logicalAnd(
                    $this->stringContains($expectedOrderBy),
                    $this->stringContains('WHERE o.user_id = ?'),
                    $this->logicalNot($this->stringContains('DROP'))
                ),
                [3, 10, 0]
            )
            ->willReturn([]);

        $this->controller()->index();
    }

    public function testIndexPaginationKeepsTheSort(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['sort' => 'total', 'dir' => 'desc', 'page' => '2']);
        $this->db->method('fetchField')->willReturn('25');
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['page'] === 2
                    && $data['params'] === ['sort' => 'total', 'dir' => 'desc']
                    && $data['headers']['total']['query'] === 'sort=total&dir=asc'
                    && $data['headers']['total']['aria'] === 'descending'
                    && $data['headers']['id']['aria'] === 'none';
            }));

        $this->controller()->index();
    }

    public function testIndexFiltersAreBoundParametersAndKeepTheUserRestriction(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->request(['q' => 'Lys', 'status' => 'en_cours', 'from' => '2026-12-01', 'to' => '2026-12-31']);
        $bound = [3, '%Lys%', 'en_cours', '2026-12-01T00:00:00Z', '2026-12-31T23:59:59Z'];

        // Le même WHERE sert à compter et à lister : le filtre « mes commandes » reste en premier.
        $conditions = $this->logicalAnd(
            $this->stringContains('WHERE o.user_id = ? AND c.name LIKE ? ESCAPE'),
            $this->stringContains('AND o.status = ? AND o.created_at >= ? AND o.created_at <= ?'),
            $this->logicalNot($this->stringContains('Lys')),
            $this->logicalNot($this->stringContains('en_cours')),
            $this->logicalNot($this->stringContains('2026'))
        );
        $this->db->expects($this->once())->method('fetchField')->with($conditions, $bound)->willReturn('1');
        $this->db->expects($this->once())->method('fetchAll')->with($conditions, array_merge($bound, [10, 0]))->willReturn([]);

        $this->controller()->index();
    }

    public function testIndexFiltersOfAManagerHaveNoUserCondition(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['status' => 'livree']);

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->logicalAnd($this->stringContains('WHERE o.status = ?'), $this->logicalNot($this->stringContains('user_id'))), ['livree'])
            ->willReturn('3');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('WHERE o.status = ?'), ['livree', 10, 0])
            ->willReturn([]);

        $this->controller()->index();
    }

    public function testIndexGivesTheFilterAndTheAddressParametersToTheView(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['q' => 'Rakoto', 'status' => 'livree', 'from' => '2026-12-01', 'sort' => 'total', 'dir' => 'desc']);
        $this->db->method('fetchField')->willReturn('2');
        $this->db->method('fetchAll')->willReturn([['id' => 2]]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['total'] === 2
                    && $data['filter']['active'] === true
                    && $data['filter']['error'] === null
                    && $data['filter']['q'] === 'Rakoto'
                    && $data['filter']['status'] === 'livree'
                    && $data['filter']['from'] === '2026-12-01'
                    && $data['params'] === ['q' => 'Rakoto', 'status' => 'livree', 'from' => '2026-12-01', 'sort' => 'total', 'dir' => 'desc']
                    // le tri garde les filtres ; la page n'est pas gardée
                    && $data['headers']['id']['query'] === 'q=Rakoto&status=livree&from=2026-12-01&sort=id&dir=asc'
                    && $data['sortParams'] === ['sort' => 'total', 'dir' => 'desc']
                    && array_column($data['statuses'], 'value') === ['en_cours', 'livree', 'annulee']
                    && $data['statuses'][0]['label'] === 'En cours'
                    && $data['statuses'][1]['label'] === 'Livrée';
            }));

        $this->controller()->index();
    }

    public function testIndexWithoutFilterSaysSo(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['status' => 'inconnu']);
        $this->db->method('fetchField')->willReturn('6');
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['filter']['active'] === false && $data['filter']['error'] === null && $data['params'] === [];
            }));

        $this->controller()->index();
    }

    public function testIndexRefusesInvalidDatesWithAMessageAndListsWithoutDateFilter(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['from' => '2026-02-31', 'to' => '2026-12-07']);

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->logicalNot($this->stringContains('created_at')), [])
            ->willReturn('6');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalNot($this->stringContains('WHERE')), [10, 0])
            ->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['filter']['error'] === OrderFilter::ERROR_DATE
                    && $data['filter']['active'] === false
                    // ce qui a été saisi reste dans les champs
                    && $data['filter']['from'] === '2026-02-31'
                    && $data['filter']['to'] === '2026-12-07'
                    && $data['params'] === [];
            }));

        $this->controller()->index();
    }

    public function testIndexPaginationKeepsTheFilters(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['q' => 'Rakoto', 'status' => 'annulee', 'page' => '2']);
        $this->db->method('fetchField')->willReturn('25');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->anything(), ['%Rakoto%', 'annulee', 10, 10])
            ->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['page'] === 2
                    && $data['total'] === 25
                    && $data['first'] === 11
                    && $data['params'] === ['q' => 'Rakoto', 'status' => 'annulee'];
            }));

        $this->controller()->index();
    }

    public function testIndexCountsWithoutJoiningTheCustomerUnlessSearching(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['status' => 'livree', 'from' => '2026-12-01']);

        // Sans recherche par nom, le client n'est pas utile pour compter ; la liste, elle, l'affiche toujours.
        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->logicalNot($this->stringContains('JOIN customers')), ['livree', '2026-12-01T00:00:00Z'])
            ->willReturn('3');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('JOIN customers c ON c.id = o.customer_id'), ['livree', '2026-12-01T00:00:00Z', 10, 0])
            ->willReturn([]);

        $this->controller()->index();
    }

    public function testIndexJoinsTheCustomerToCountWhenSearchingByName(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['q' => 'Rakoto']);

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->stringContains('FROM orders o JOIN customers c ON c.id = o.customer_id WHERE c.name LIKE ?'), ['%Rakoto%'])
            ->willReturn('2');
        $this->db->method('fetchAll')->willReturn([]);

        $this->controller()->index();
    }

    public function testIndexOfAManagerListsEveryOrder(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['page' => '9']); // page trop grande : on affiche la dernière

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->logicalNot($this->stringContains('user_id')), [])
            ->willReturn('25');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalNot($this->stringContains('WHERE')), [10, 20])
            ->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/index', $this->callback(static function (array $data): bool {
                return $data['totalPages'] === 3 && $data['page'] === 3 && $data['first'] === 21;
            }));

        $this->controller()->index();
    }

    public function testIndexSendsAVisitorToTheLoginPage(): void
    {
        $this->request();

        $this->app->expects($this->once())->method('redirect')->with('/login');
        $this->app->expects($this->never())->method('render');

        $this->controller()->index();
    }

    // ------------------------------------------------------------------
    // Fiche
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function orderRow(int $userId = 3, string $status = 'livree'): array
    {
        return [
            'id' => 2, 'status' => $status, 'created_at' => '2026-12-03T14:00:00Z', 'customer_id' => 2, 'user_id' => $userId,
            'customer_name' => 'Cabinet Rakoto', 'customer_deleted' => '0', 'user_name' => 'Employe Test',
        ];
    }

    public function testShowComputesTheTotalFromTheLines(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $lines = [
            ['product_name' => 'Ramette papier A4', 'quantity' => 2, 'unit_price' => 18000, 'line_total' => 36000],
            ['product_name' => 'Agrafeuse', 'quantity' => 1, 'unit_price' => 8000, 'line_total' => 8000],
        ];
        $this->stubOrder($this->orderRow());
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls($lines, []); // lignes, historique

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', [
                'order' => [
                    'id' => 2, 'status' => 'livree', 'editable' => false, 'created_at' => '2026-12-03T14:00:00Z', 'customer_id' => 2,
                    'customer_name' => 'Cabinet Rakoto', 'customer_deleted' => false, 'user_name' => 'Employe Test', 'total' => 44000,
                ],
                'lines' => $lines,
                'history' => [],
                'transitions' => [],
                'error' => null,
                'csrf_token' => null,
            ]);

        $this->controller()->show('2');
    }

    public function testShowGivesTheStatusHistoryOldestFirstWithTheNameOfWhoChangedIt(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $steps = [
            ['from_status' => null, 'to_status' => 'en_cours', 'changed_at' => '2026-12-03T14:00:00Z', 'user_name' => 'Employe Test'],
            ['from_status' => 'en_cours', 'to_status' => 'livree', 'changed_at' => '2026-12-04T09:30:00Z', 'user_name' => 'Gestionnaire Test'],
        ];
        $queries = [];
        $this->db->method('fetchAll')->willReturnCallback(function (string $sql, array $params = []) use (&$queries, $steps): array {
            $queries[] = [$sql, $params];
            if (strpos($sql, 'FROM order_status_history') !== false) {
                return $steps;
            }

            return [];
        });
        $this->stubOrder($this->orderRow());

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['history'] === [
                    ['from' => null, 'to' => 'en_cours', 'at' => '2026-12-03T14:00:00Z', 'user_name' => 'Employe Test'],
                    ['from' => 'en_cours', 'to' => 'livree', 'at' => '2026-12-04T09:30:00Z', 'user_name' => 'Gestionnaire Test'],
                ];
            }));

        $this->controller()->show('2');

        // La requête de l'historique est celle de la commande affichée, du plus ancien au plus récent, avec la valeur en paramètre.
        $historyQueries = array_values(array_filter($queries, static function (array $query): bool {
            return strpos($query[0], 'FROM order_status_history') !== false;
        }));
        $this->assertCount(1, $historyQueries);
        $this->assertStringContainsString('WHERE h.order_id = ?', $historyQueries[0][0]);
        $this->assertStringContainsString('ORDER BY h.changed_at, h.id', $historyQueries[0][0]);
        $this->assertSame([2], $historyQueries[0][1]);
    }

    public function testShowOffersTheEditionOnlyWhileTheOrderIsInProgress(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['order']['editable'] === true;
            }));

        $this->controller()->show('2');
    }

    public function testAUserCannotOpenTheOrderOfSomeoneElse(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubOrder($this->orderRow(2)); // saisie par le compte n°2

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->show('2');
    }

    public function testAManagerCanOpenAnyOrder(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);

        $this->app->expects($this->once())->method('render')->with('orders/show', $this->anything());
        $this->app->expects($this->never())->method('notFound');

        $this->controller()->show('2');
    }

    public function testUnknownOrderIsNotFound(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->orders->method('findWithDetails')->willReturn(null); // aucune commande avec ce numéro

        $this->app->expects($this->once())->method('notFound');

        $this->controller()->show('999');
    }

    // ------------------------------------------------------------------
    // Création
    // ------------------------------------------------------------------

    public function testCreateShowsBlankLinesAndAnEmptySummary(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request();
        $this->stubCatalog();

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'orders/form',
                $this->callback(static function (array $data): bool {
                    return count($data['values']['lines']) === 3
                        && $data['values']['customer_id'] === null
                        && $data['summary'] === ['customer_name' => null, 'lines' => 0, 'items' => 0, 'total' => 0]
                        && count($data['groups']) === 3
                        && $data['groups'][0]['name'] === 'Cahiers';
                })
            );

        $this->controller()->create();
    }

    public function testCreatePreselectsTheCustomerFromTheLink(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['customer' => '2']);
        $this->stubCatalog();

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/form', $this->callback(static function (array $data): bool {
                return $data['values']['customer_id'] === 2 && $data['summary']['customer_name'] === 'Cabinet Rakoto';
            }));

        $this->controller()->create();
    }

    public function testCreateIgnoresAnUnknownPresetCustomer(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->request(['customer' => '999']);
        $this->stubCatalog();

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/form', $this->callback(static function (array $data): bool {
                return $data['values']['customer_id'] === null;
            }));

        $this->controller()->create();
    }

    public function testStoreSavesTheOrderAndItsLinesWithTheCataloguePrices(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubCatalog();
        $this->request([], [
            'csrf_token' => $this->csrf->token(),
            'customer_id' => '2',
            'lines' => [
                ['product_id' => '6', 'quantity' => '2', 'unit_price' => '1'], // le prix envoyé par le navigateur est ignoré
                ['product_id' => '3', 'quantity' => '20'],
                ['product_id' => '', 'quantity' => '1'],
            ],
        ]);

        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        // La commande elle-même est ajoutée par le modèle (dans la transaction) ; le contrôleur écrit ensuite les lignes et l'historique.
        $this->orders->expects($this->once())
            ->method('add')
            ->with(['customer_id' => 2, 'user_id' => 3, 'status' => 'en_cours'])
            ->willReturn(7);
        $inserts = [];
        $this->db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$inserts): string {
            $inserts[] = [$table, $data];

            return '2';
        });

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/orders/7');

        $this->controller()->store();

        $this->assertSame(
            [
                'order_lines',
                [
                    ['order_id' => 7, 'product_id' => 6, 'quantity' => 2, 'unit_price' => 18000],
                    ['order_id' => 7, 'product_id' => 3, 'quantity' => 20, 'unit_price' => 500],
                ],
            ],
            $inserts[0]
        );
        // Première ligne de l'historique : « créée » (pas d'ancien statut), par la personne connectée.
        $this->assertSame(['order_status_history', ['order_id' => 7, 'from_status' => null, 'to_status' => 'en_cours', 'user_id' => 3]], $inserts[1]);
        $this->assertCount(2, $inserts);
        $this->assertStringContainsString('7', (string) $this->session->get('flash_success'));
    }

    public function testStoreWithInvalidDataShowsTheFormAgainAndSavesNothing(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubCatalog();
        $this->request([], [
            'csrf_token' => $this->csrf->token(),
            'customer_id' => '',
            'lines' => [['product_id' => '3', 'quantity' => '0'], ['product_id' => '6', 'quantity' => '2']],
        ]);

        $this->db->expects($this->never())->method('transaction');
        $this->db->expects($this->never())->method('insert');
        $this->orders->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/form', $this->callback(static function (array $data): bool {
                return array_keys($data['errors']) === ['customer_id', 'line_1_quantity']
                    && count($data['values']['lines']) === 2
                    && $data['values']['lines'][1]['total'] === 36000
                    && $data['summary']['total'] === 36000;
            }));

        $this->controller()->store();

        $this->assertSame(422, $this->response->status());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function badCsrfProvider(): array
    {
        return [
            'jeton absent' => [[]],
            'jeton faux' => [['csrf_token' => 'deadbeef']],
            'jeton en tableau' => [['csrf_token' => ['x']]],
        ];
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $csrf
     */
    public function testStoreWithBadCsrfTokenSavesNothing(array $csrf): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->csrf->token();
        $this->stubCatalog();
        $this->request([], ['customer_id' => '2', 'lines' => [['product_id' => '3', 'quantity' => '1']]] + $csrf);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->store();

        $this->assertSame(403, $this->response->status());
    }

    public function testStoreSendsAVisitorToTheLoginPage(): void
    {
        $this->request([], ['customer_id' => '2']);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->store();
    }

    // ------------------------------------------------------------------
    // Modification des lignes
    // ------------------------------------------------------------------

    /**
     * Commande n°2 (client 2) : une ramette A4 commandée à 17 000 Ar (le catalogue la vend 18 000 aujourd'hui)
     * et une agrafeuse, produit retiré du catalogue depuis.
     *
     * @param array<string, mixed> $order
     */
    private function stubEdit(array $order): void
    {
        $this->stubOrder($order);
        $this->db->method('fetchAll')->willReturnCallback(static function (string $sql): array {
            if (strpos($sql, 'FROM order_lines') !== false) {
                return [
                    ['product_id' => 6, 'name' => 'Ramette papier A4', 'quantity' => 2, 'unit_price' => 17000],
                    ['product_id' => 7, 'name' => 'Agrafeuse', 'quantity' => 1, 'unit_price' => 8000],
                ];
            }
            if (strpos($sql, 'FROM products') !== false) {
                return [
                    ['id' => 1, 'name' => 'Cahier 96 pages', 'price' => 1500, 'category' => 'Cahiers'],
                    ['id' => 3, 'name' => 'Stylo bleu', 'price' => 500, 'category' => 'Stylos et crayons'],
                    ['id' => 6, 'name' => 'Ramette papier A4', 'price' => 18000, 'category' => 'Papier'],
                ];
            }
            if (strpos($sql, 'FROM customers') !== false) {
                throw new \LogicException('La modification ne charge pas la liste des clients.');
            }

            return [];
        });
    }

    public function testEditShowsTheOrderLinesWithTheirOriginalPrices(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours'));

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'orders/form',
                $this->callback(static function (array $data): bool {
                    $groups = [];
                    foreach ($data['groups'] as $group) {
                        $groups[$group['name']] = $group['products'];
                    }

                    return $data['order'] === ['id' => 2, 'customer_name' => 'Cabinet Rakoto', 'total' => 42000]
                        && $data['values']['customer_id'] === 2
                        && $data['customers'] === []
                        && $data['errors'] === []
                        && count($data['values']['lines']) === 2
                        && $data['values']['lines'][0] === ['product_id' => 6, 'quantity' => '2', 'price' => 17000, 'total' => 34000]
                        && $data['values']['lines'][1] === ['product_id' => 7, 'quantity' => '1', 'price' => 8000, 'total' => 8000]
                        && $data['summary'] === ['customer_name' => 'Cabinet Rakoto', 'lines' => 2, 'items' => 3, 'total' => 42000]
                        // la ramette garde le prix de la commande, pas celui du catalogue
                        && $groups['Papier'][0]['price'] === 17000
                        // le produit retiré du catalogue reste proposé, avec le prix de la commande
                        && $groups['Retirés du catalogue'] === [['id' => 7, 'name' => 'Agrafeuse (retiré du catalogue)', 'price' => 8000]]
                        // les autres produits gardent le prix du jour
                        && $groups['Stylos et crayons'][0]['price'] === 500;
                })
            );

        $this->controller()->edit('2');

        $this->assertSame(200, $this->response->status());
    }

    public function testEditIsRefusedWhenTheOrderIsNotInProgress(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubEdit($this->orderRow(3, 'livree'));

        $this->app->expects($this->once())->method('render')->with('orders/locked', ['order' => ['id' => 2, 'status' => 'livree']]);

        $this->controller()->edit('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testAManagerCanEditAnyOrderInProgress(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubEdit($this->orderRow(3, 'en_cours')); // saisie par le compte n°3

        $this->app->expects($this->once())->method('render')->with('orders/form', $this->anything());
        $this->app->expects($this->never())->method('notFound');

        $this->controller()->edit('2');
    }

    public function testAUserCannotEditTheOrderOfSomeoneElse(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(2, 'en_cours')); // saisie par le compte n°2

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('2');
    }

    public function testEditOfAnUnknownOrderIsNotFound(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->orders->method('findWithDetails')->willReturn(null); // aucune commande avec ce numéro

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('999');
    }

    public function testEditSendsAVisitorToTheLoginPage(): void
    {
        $this->db->expects($this->never())->method('fetchAll');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->edit('2');
    }

    /**
     * Fait passer la transaction et note, dans l'ordre, ce qui est écrit en base.
     *
     * @return \ArrayObject<int, array{string, array<int, mixed>}>
     */
    private function recordWrites(bool $locked = true): \ArrayObject
    {
        /** @var \ArrayObject<int, array{string, array<int, mixed>}> $writes */
        $writes = new \ArrayObject();
        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        // Le verrou sur le statut est pris par le modèle : il est noté dans le même ordre que les écritures du contrôleur.
        $this->orders->method('lockStatus')->willReturnCallback(static function (int $id, string $status) use ($writes, $locked): bool {
            $writes[] = ['lockStatus', [$id, $status]];

            return $locked;
        });
        $this->db->method('delete')->willReturnCallback(static function (string $table, string $where, array $params) use ($writes): int {
            $writes[] = ['delete', [$table, $where, $params]];

            return 3;
        });
        $this->db->method('insert')->willReturnCallback(static function (string $table, array $data) use ($writes): string {
            $writes[] = ['insert', [$table, $data]];

            return '0';
        });

        return $writes;
    }

    public function testUpdateReplacesTheLinesKeepingOriginalPricesAndIgnoringTheFormPrice(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours'));
        $this->request([], [
            'csrf_token' => $this->csrf->token(),
            'customer_id' => '4', // le client ne change pas : cette valeur est ignorée
            'lines' => [
                ['product_id' => '6', 'quantity' => '5', 'unit_price' => '1'], // produit déjà commandé : prix de la commande (17 000)
                ['product_id' => '3', 'quantity' => '10'],                       // produit ajouté : prix du jour (500)
                ['product_id' => '', 'quantity' => '1'],
            ],
        ]);
        $writes = $this->recordWrites();

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->update('2');

        $this->assertSame(
            [
                ['lockStatus', [2, 'en_cours']],
                ['delete', ['order_lines', 'order_id = ?', [2]]],
                [
                    'insert',
                    [
                        'order_lines',
                        [
                            ['order_id' => 2, 'product_id' => 6, 'quantity' => 5, 'unit_price' => 17000],
                            ['order_id' => 2, 'product_id' => 3, 'quantity' => 10, 'unit_price' => 500],
                        ],
                    ],
                ],
            ],
            $writes->getArrayCopy()
        );
        // 5 x 17 000 + 10 x 500 = 90 000
        $this->assertSame('La commande n°2 a été modifiée. Nouveau total : ' . Format::money(90000) . ' Ar.', $this->session->get('flash_success'));
    }

    public function testUpdateKeepsAProductRemovedFromTheCatalogueWithItsOrderPrice(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours'));
        $this->request([], [
            'csrf_token' => $this->csrf->token(),
            'lines' => [['product_id' => '7', 'quantity' => '4']],
        ]);
        $writes = $this->recordWrites();

        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->update('2');

        $this->assertSame(
            ['insert', ['order_lines', [['order_id' => 2, 'product_id' => 7, 'quantity' => 4, 'unit_price' => 8000]]]],
            $writes[2]
        );
    }

    public function testUpdateWithInvalidDataShowsTheFormAgainAndSavesNothing(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours'));
        $this->request([], [
            'csrf_token' => $this->csrf->token(),
            'lines' => [['product_id' => '6', 'quantity' => '0'], ['product_id' => '3', 'quantity' => '2']],
        ]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/form', $this->callback(static function (array $data): bool {
                // pas d'erreur de client (il est fixe) ; la quantité 0 est signalée sur la ligne 1 ; la saisie est conservée
                return array_keys($data['errors']) === ['line_1_quantity']
                    && $data['order']['id'] === 2
                    && $data['values']['customer_id'] === 2
                    && count($data['values']['lines']) === 2
                    && $data['values']['lines'][0]['product_id'] === 6
                    && $data['values']['lines'][1]['total'] === 1000;
            }));

        $this->controller()->update('2');

        $this->assertSame(422, $this->response->status());
    }

    public function testUpdateWithNoLineLeftIsRefused(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours'));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/form', $this->callback(static function (array $data): bool {
                return isset($data['errors']['lines']);
            }));

        $this->controller()->update('2');

        $this->assertSame(422, $this->response->status());
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $csrf
     */
    public function testUpdateWithBadCsrfTokenSavesNothing(array $csrf): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->csrf->token();
        $this->stubEdit($this->orderRow(3, 'en_cours'));
        $this->request([], ['lines' => [['product_id' => '3', 'quantity' => '1']]] + $csrf);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render')->with('orders/form', $this->anything());

        $this->controller()->update('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testUpdateIsRefusedWhenTheOrderIsAlreadyDelivered(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'livree'));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())->method('render')->with('orders/locked', ['order' => ['id' => 2, 'status' => 'livree']]);
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->update('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testUpdateTouchesNothingIfTheOrderLeavesTheInProgressStatusMeanwhile(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'en_cours')); // vu « en cours » à l'ouverture...
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);
        $writes = $this->recordWrites(false); // ...mais plus au moment d'écrire : le verrou ne trouve plus le statut « en cours »
        $this->orders->method('statusOf')->willReturn('annulee');

        $this->app->expects($this->once())->method('render')->with('orders/locked', ['order' => ['id' => 2, 'status' => 'annulee']]);
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->update('2');

        $this->assertSame(403, $this->response->status());
        $this->assertCount(1, $writes); // seulement l'instruction de verrou : pas de suppression ni d'insertion
        $this->assertNull($this->session->get('flash_success'));
    }

    public function testAUserCannotUpdateTheOrderOfSomeoneElse(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(2, 'en_cours'));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())->method('notFound');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->update('2');
    }

    public function testUpdateOfAnUnknownOrderIsNotFoundAndWritesNothing(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->orders->method('findWithDetails')->willReturn(null); // aucune commande avec ce numéro
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->orders->expects($this->never())->method('lockStatus');
        $this->app->expects($this->once())->method('notFound');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->update('999');
    }

    public function testUpdateSendsAVisitorToTheLoginPage(): void
    {
        $this->request([], ['lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->update('2');
    }

    // ------------------------------------------------------------------
    // Changement de statut
    // ------------------------------------------------------------------

    public function testShowOffersTheNextStatusesToAManager(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $token = $this->csrf->token();

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data) use ($token): bool {
                return $data['transitions'] === [
                        ['status' => 'livree', 'label' => 'Marquer comme livrée'],
                        ['status' => 'annulee', 'label' => 'Annuler la commande'],
                    ]
                    && $data['csrf_token'] === $token
                    && $data['error'] === null;
            }));

        $this->controller()->show('2');
    }

    public function testShowOffersNoStatusButtonToAUser(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['transitions'] === [] && $data['csrf_token'] === null;
            }));

        $this->controller()->show('2');
    }

    public function testShowOffersNoStatusButtonOnceTheOrderIsDelivered(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, 'livree'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['transitions'] === [];
            }));

        $this->controller()->show('2');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function allowedChangeProvider(): array
    {
        return [
            'livrer une commande en cours' => ['en_cours', 'livree', 'livrée'],
            'annuler une commande en cours' => ['en_cours', 'annulee', 'annulée'],
        ];
    }

    /**
     * @dataProvider allowedChangeProvider
     */
    public function testAManagerChangesTheStatusAlongAnAllowedPath(string $from, string $to, string $word): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, $from));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => $to]);

        // Le changement et sa ligne d'historique sont écrits dans la même transaction.
        $this->db->expects($this->once())->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        $this->orders->expects($this->once())
            ->method('changeStatus')
            ->with(2, $from, $to)
            ->willReturn(1);
        $this->db->expects($this->once())
            ->method('insert')
            ->with('order_status_history', ['order_id' => 2, 'from_status' => $from, 'to_status' => $to, 'user_id' => 2]);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->changeStatus('2');

        $this->assertSame('La commande n°2 est maintenant « ' . $word . ' ».', $this->session->get('flash_success'));
    }

    public function testAnAdministratorCanCancelAnOrder(): void
    {
        $this->auth->login(1, 'Admin Papeterie', 'administrateur');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'annulee']);

        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        $this->orders->expects($this->once())
            ->method('changeStatus')
            ->with(2, 'en_cours', 'annulee')
            ->willReturn(1);
        $this->db->expects($this->once())
            ->method('insert')
            ->with('order_status_history', ['order_id' => 2, 'from_status' => 'en_cours', 'to_status' => 'annulee', 'user_id' => 1]);
        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->changeStatus('2');
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function forbiddenChangeProvider(): array
    {
        return [
            'livrée vers annulée' => ['livree', 'annulee', 'livrée', 'annulée'],
            'livrée vers en cours' => ['livree', 'en_cours', 'livrée', 'en cours'],
            'annulée vers en cours' => ['annulee', 'en_cours', 'annulée', 'en cours'],
            'annulée vers livrée' => ['annulee', 'livree', 'annulée', 'livrée'],
            'même statut' => ['en_cours', 'en_cours', 'en cours', 'en cours'],
        ];
    }

    /**
     * @dataProvider forbiddenChangeProvider
     */
    public function testAForbiddenChangeIsRefusedAndNothingIsWritten(string $from, string $to, string $fromWord, string $toWord): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, $from));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => $to]);
        $expected = 'Une commande « ' . $fromWord . ' » ne peut pas passer à « ' . $toWord . ' ».';

        $this->db->expects($this->never())->method('transaction');
        $this->orders->expects($this->never())->method('changeStatus');
        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data) use ($expected): bool {
                return $data['error'] === $expected;
            }));

        $this->controller()->changeStatus('2');

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function unknownStatusProvider(): array
    {
        return [
            'mot inconnu' => [['status' => 'termine']],
            'ancien statut brouillon' => [['status' => 'brouillon']],
            'ancien statut validée' => [['status' => 'validee']],
            'vide' => [['status' => '']],
            'absent' => [[]],
            'tableau' => [['status' => ['livree']]],
        ];
    }

    /**
     * @dataProvider unknownStatusProvider
     *
     * @param array<string, mixed> $fields
     */
    public function testAnUnknownStatusIsRefused(array $fields): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $this->request([], array_merge(['csrf_token' => $this->csrf->token()], $fields));

        $this->orders->expects($this->never())->method('changeStatus');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['error'] === 'Statut inconnu.';
            }));

        $this->controller()->changeStatus('2');

        $this->assertSame(422, $this->response->status());
    }

    public function testChangeStatusIsRefusedWhenTheFormHasExpired(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $this->request([], ['csrf_token' => 'faux-jeton', 'status' => 'livree']);

        $this->orders->expects($this->never())->method('changeStatus');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['error'] === 'Le formulaire a expiré. Veuillez le renvoyer.';
            }));

        $this->controller()->changeStatus('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testAStatusChangedMeanwhileIsNotOverwritten(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        // lecture, relecture après l'échec (quelqu'un a annulé la commande entre-temps), puis lignes de la commande
        $this->orders->method('findWithDetails')->willReturnOnConsecutiveCalls($this->orderRow(3, 'en_cours'), $this->orderRow(3, 'annulee'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'livree']);

        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        $this->orders->expects($this->once())
            ->method('changeStatus')
            ->with(2, 'en_cours', 'livree')
            ->willReturn(0);
        // Rien n'a changé : aucune ligne d'historique ne doit être écrite.
        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['order']['status'] === 'annulee'
                    && $data['transitions'] === []
                    && $data['error'] === 'Cette commande vient d\'être modifiée par quelqu\'un d\'autre. Vérifiez son statut, puis recommencez.';
            }));

        $this->controller()->changeStatus('2');

        $this->assertSame(409, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    public function testAUserCannotChangeTheStatusEvenOfHisOwnOrder(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubOrder($this->orderRow(3, 'en_cours'));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'livree']);

        $this->orders->expects($this->never())->method('changeStatus');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data): bool {
                return $data['transitions'] === []
                    && $data['error'] === 'Seuls le gestionnaire et l\'administrateur changent le statut d\'une commande.';
            }));

        $this->controller()->changeStatus('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testChangeStatusOfAnUnknownOrderIsNotFound(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->orders->method('findWithDetails')->willReturn(null); // aucune commande avec ce numéro
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'livree']);

        $this->orders->expects($this->never())->method('changeStatus');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->changeStatus('999');
    }

    public function testChangeStatusSendsAVisitorToTheLoginPage(): void
    {
        $this->request([], ['status' => 'livree']);

        $this->orders->expects($this->never())->method('changeStatus');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->changeStatus('2');
    }
}
