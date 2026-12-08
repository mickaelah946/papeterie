<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\OrderController;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Format;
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
            ->onlyMethods(['fetchAll', 'fetchField', 'insert', 'update', 'delete', 'transaction'])
            ->getMock();

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
    }

    private function controller(): OrderController
    {
        return new OrderController($this->app, $this->db, $this->auth, new Flash($this->session), $this->csrf);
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow()], $lines);

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', [
                'order' => [
                    'id' => 2, 'status' => 'livree', 'editable' => false, 'created_at' => '2026-12-03T14:00:00Z', 'customer_id' => 2,
                    'customer_name' => 'Cabinet Rakoto', 'customer_deleted' => false, 'user_name' => 'Employe Test', 'total' => 44000,
                ],
                'lines' => $lines,
                'transitions' => [],
                'error' => null,
                'csrf_token' => null,
            ]);

        $this->controller()->show('2');
    }

    public function testShowOffersTheEditionOnlyWhileTheOrderIsADraft(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);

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
        $this->db->method('fetchAll')->willReturn([$this->orderRow(2)]); // saisie par le compte n°2

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->show('2');
    }

    public function testAManagerCanOpenAnyOrder(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3)], []);

        $this->app->expects($this->once())->method('render')->with('orders/show', $this->anything());
        $this->app->expects($this->never())->method('notFound');

        $this->controller()->show('2');
    }

    public function testUnknownOrderIsNotFound(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->db->method('fetchAll')->willReturn([]);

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
        $inserts = [];
        $this->db->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$inserts): string {
            $inserts[] = [$table, $data];

            return $table === 'orders' ? '7' : '2';
        });

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/orders/7');

        $this->controller()->store();

        $this->assertSame(['orders', ['customer_id' => 2, 'user_id' => 3, 'status' => 'brouillon']], $inserts[0]);
        $this->assertSame(
            [
                'order_lines',
                [
                    ['order_id' => 7, 'product_id' => 6, 'quantity' => 2, 'unit_price' => 18000],
                    ['order_id' => 7, 'product_id' => 3, 'quantity' => 20, 'unit_price' => 500],
                ],
            ],
            $inserts[1]
        );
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
        $this->db->method('fetchAll')->willReturnCallback(static function (string $sql) use ($order): array {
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

            return [$order];
        });
    }

    public function testEditShowsTheOrderLinesWithTheirOriginalPrices(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'brouillon'));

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

    public function testEditIsRefusedWhenTheOrderIsNotADraft(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubEdit($this->orderRow(3, 'livree'));

        $this->app->expects($this->once())->method('render')->with('orders/locked', ['order' => ['id' => 2, 'status' => 'livree']]);

        $this->controller()->edit('2');

        $this->assertSame(403, $this->response->status());
    }

    public function testAManagerCanEditAnyDraftOrder(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->stubEdit($this->orderRow(3, 'brouillon')); // saisie par le compte n°3

        $this->app->expects($this->once())->method('render')->with('orders/form', $this->anything());
        $this->app->expects($this->never())->method('notFound');

        $this->controller()->edit('2');
    }

    public function testAUserCannotEditTheOrderOfSomeoneElse(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(2, 'brouillon')); // saisie par le compte n°2

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('2');
    }

    public function testEditOfAnUnknownOrderIsNotFound(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->db->method('fetchAll')->willReturn([]);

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
    private function recordWrites(int $updated = 1): \ArrayObject
    {
        /** @var \ArrayObject<int, array{string, array<int, mixed>}> $writes */
        $writes = new \ArrayObject();
        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });
        $this->db->method('update')->willReturnCallback(static function (string $table, array $data, string $where, array $params) use ($writes, $updated): int {
            $writes[] = ['update', [$table, $data, $where, $params]];

            return $updated;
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
        $this->stubEdit($this->orderRow(3, 'brouillon'));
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
                ['update', ['orders', ['status' => 'brouillon'], 'id = ? AND status = ?', [2, 'brouillon']]],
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
        $this->stubEdit($this->orderRow(3, 'brouillon'));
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
        $this->stubEdit($this->orderRow(3, 'brouillon'));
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
        $this->stubEdit($this->orderRow(3, 'brouillon'));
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
        $this->stubEdit($this->orderRow(3, 'brouillon'));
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

    public function testUpdateTouchesNothingIfTheOrderLeavesTheDraftStatusMeanwhile(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->stubEdit($this->orderRow(3, 'brouillon')); // vu « brouillon » à l'ouverture...
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);
        $writes = $this->recordWrites(0); // ...mais plus au moment d'écrire : l'instruction de verrou ne touche aucune ligne
        $this->db->method('fetchField')->willReturn('annulee');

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
        $this->stubEdit($this->orderRow(2, 'brouillon'));
        $this->request([], ['csrf_token' => $this->csrf->token(), 'lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->db->expects($this->never())->method('transaction');
        $this->app->expects($this->once())->method('notFound');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->update('2');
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);
        $token = $this->csrf->token();

        $this->app->expects($this->once())
            ->method('render')
            ->with('orders/show', $this->callback(static function (array $data) use ($token): bool {
                return $data['transitions'] === [
                        ['status' => 'validee', 'label' => 'Valider la commande'],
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);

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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'livree')], []);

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
            'valider un brouillon' => ['brouillon', 'validee', 'validée'],
            'livrer une commande validée' => ['validee', 'livree', 'livrée'],
            'annuler un brouillon' => ['brouillon', 'annulee', 'annulée'],
            'annuler une commande validée' => ['validee', 'annulee', 'annulée'],
        ];
    }

    /**
     * @dataProvider allowedChangeProvider
     */
    public function testAManagerChangesTheStatusAlongAnAllowedPath(string $from, string $to, string $word): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->db->method('fetchAll')->willReturn([$this->orderRow(3, $from)]);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => $to]);

        $this->db->expects($this->once())
            ->method('update')
            ->with('orders', ['status' => $to], 'id = ? AND status = ?', [2, $from])
            ->willReturn(1);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->changeStatus('2');

        $this->assertSame('La commande n°2 est maintenant « ' . $word . ' ».', $this->session->get('flash_success'));
    }

    public function testAnAdministratorCanCancelAnOrder(): void
    {
        $this->auth->login(1, 'Admin Papeterie', 'administrateur');
        $this->db->method('fetchAll')->willReturn([$this->orderRow(3, 'validee')]);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'annulee']);

        $this->db->expects($this->once())
            ->method('update')
            ->with('orders', ['status' => 'annulee'], 'id = ? AND status = ?', [2, 'validee'])
            ->willReturn(1);
        $this->app->expects($this->once())->method('redirect')->with('/orders/2');

        $this->controller()->changeStatus('2');
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public function forbiddenChangeProvider(): array
    {
        return [
            'brouillon vers livrée' => ['brouillon', 'livree', 'brouillon', 'livrée'],
            'validée vers brouillon' => ['validee', 'brouillon', 'validée', 'brouillon'],
            'livrée vers annulée' => ['livree', 'annulee', 'livrée', 'annulée'],
            'livrée vers validée' => ['livree', 'validee', 'livrée', 'validée'],
            'annulée vers brouillon' => ['annulee', 'brouillon', 'annulée', 'brouillon'],
            'même statut' => ['brouillon', 'brouillon', 'brouillon', 'brouillon'],
        ];
    }

    /**
     * @dataProvider forbiddenChangeProvider
     */
    public function testAForbiddenChangeIsRefusedAndNothingIsWritten(string $from, string $to, string $fromWord, string $toWord): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, $from)], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => $to]);
        $expected = 'Une commande « ' . $fromWord . ' » ne peut pas passer à « ' . $toWord . ' ».';

        $this->db->expects($this->never())->method('update');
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
            'ancien nom' => [['status' => 'en_cours']],
            'vide' => [['status' => '']],
            'absent' => [[]],
            'tableau' => [['status' => ['validee']]],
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);
        $this->request([], array_merge(['csrf_token' => $this->csrf->token()], $fields));

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);
        $this->request([], ['csrf_token' => 'faux-jeton', 'status' => 'validee']);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], [$this->orderRow(3, 'annulee')], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'validee']);

        $this->db->expects($this->once())
            ->method('update')
            ->with('orders', ['status' => 'validee'], 'id = ? AND status = ?', [2, 'brouillon'])
            ->willReturn(0);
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
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->orderRow(3, 'brouillon')], []);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'validee']);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([]);
        $this->request([], ['csrf_token' => $this->csrf->token(), 'status' => 'validee']);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->changeStatus('999');
    }

    public function testChangeStatusSendsAVisitorToTheLoginPage(): void
    {
        $this->request([], ['status' => 'validee']);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->changeStatus('2');
    }
}
