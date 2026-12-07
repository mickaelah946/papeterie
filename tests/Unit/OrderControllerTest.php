<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\OrderController;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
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
            ->onlyMethods(['fetchAll', 'fetchField', 'insert', 'transaction'])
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
            ->with('orders/index', [
                'orders' => [['id' => 6]],
                'page' => 1,
                'totalPages' => 1,
                'total' => 2,
                'first' => 1,
                'last' => 1,
            ]);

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
    private function orderRow(int $userId = 3): array
    {
        return [
            'id' => 2, 'status' => 'livree', 'created_at' => '2026-12-03T14:00:00Z', 'customer_id' => 2, 'user_id' => $userId,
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
                    'id' => 2, 'status' => 'livree', 'created_at' => '2026-12-03T14:00:00Z', 'customer_id' => 2,
                    'customer_name' => 'Cabinet Rakoto', 'customer_deleted' => false, 'user_name' => 'Employe Test', 'total' => 44000,
                ],
                'lines' => $lines,
            ]);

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

        $this->assertSame(['orders', ['customer_id' => 2, 'user_id' => 3, 'status' => 'en_cours']], $inserts[0]);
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
                return array_keys($data['errors']) === ['customer_id', 'line_1']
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
}
