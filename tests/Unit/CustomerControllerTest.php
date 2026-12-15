<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\CustomerController;
use App\Model\Customer;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class CustomerControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    /** @var ArraySession */
    private $session;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Auth */
    private $auth;

    /** @var Response */
    private $response;

    /** @var AuditLog&MockObject */
    private $audit;

    /** @var Customer&MockObject le faux modèle des clients : la vraie base est testée dans CustomerModelTest */
    private $customers;

    /** @var bool vrai pendant qu'une transaction est ouverte (voir setUp) */
    private $inTransaction = false;

    protected function setUp(): void
    {
        // render / request / response / redirect / notFound sont des méthodes « magiques » d'Engine.
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect', 'notFound'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'fetchField', 'delete', 'transaction'])
            ->getMock();
        // transaction() exécute la fonction reçue, et on note qu'elle tourne « dans une transaction ».
        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            $this->inTransaction = true;
            try {
                return $callback($this->db);
            } finally {
                $this->inTransaction = false;
            }
        });
        $this->audit = $this->createMock(AuditLog::class);
        $this->customers = $this->getMockBuilder(Customer::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findActive', 'add', 'change', 'softDelete'])
            ->getMock();

        $this->session = new ArraySession();
        $this->csrf = new CsrfGuard($this->session);
        $this->auth = new Auth($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
    }

    private function controller(): CustomerController
    {
        $controller = new class ($this->app, $this->db, new Flash($this->session), $this->csrf, $this->auth, $this->audit) extends CustomerController {
            /** @var Customer le faux modèle donné par le test */
            public $model;

            protected function customers(SimplePdo $db): Customer
            {
                return $this->model;
            }
        };
        $controller->model = $this->customers;

        return $controller;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data): void
    {
        $request = new Request([
            'url' => '/customers',
            'base' => '/',
            'method' => 'POST',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection($data),
        ]);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @param array<string, mixed> $query Paramètres de l'adresse (?page=2)
     */
    private function get(array $query = []): void
    {
        $request = new Request([
            'url' => '/customers',
            'base' => '/',
            'method' => 'GET',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection(),
        ]);
        // Request::init() remplit « query » avec $_GET : on pose nos paramètres après, sans toucher à $_GET.
        $request->query = new Collection($query);
        $this->app->method('request')->willReturn($request);
    }

    public function testIndexRendersCustomersWithPagination(): void
    {
        $rows = [['id' => 1, 'name' => 'École Les Lys']];
        $this->get();
        $this->db->method('fetchField')->willReturn('7');
        $this->db->method('fetchAll')->willReturn($rows);

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/index', $this->callback(static function (array $data) use ($rows): bool {
                return $data['customers'] === $rows
                    && $data['page'] === 1
                    && $data['totalPages'] === 3
                    && $data['total'] === 7
                    && $data['first'] === 1
                    && $data['last'] === 1
                    && $data['q'] === ''
                    // tri par défaut : rien à garder dans les adresses
                    && $data['sort'] === 'created'
                    && $data['dir'] === 'asc'
                    && $data['sortParams'] === []
                    && $data['params'] === []
                    && array_keys($data['headers']) === ['name', 'phone', 'email', 'created']
                    && $data['headers']['created']['active'] === true
                    && $data['headers']['created']['aria'] === 'ascending'
                    && $data['headers']['name']['query'] === 'sort=name&dir=asc';
            }));

        $this->controller()->index();
    }

    public function testIndexHeadersAndPaginationKeepSearchAndSort(): void
    {
        $this->get(['q' => 'Lys', 'sort' => 'email', 'dir' => 'desc', 'page' => '2']);
        $this->db->method('fetchField')->willReturn('7');
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/index', $this->callback(static function (array $data): bool {
                return $data['page'] === 2
                    // la pagination garde la recherche et le tri
                    && $data['params'] === ['q' => 'Lys', 'sort' => 'email', 'dir' => 'desc']
                    // le formulaire de recherche garde le tri seulement
                    && $data['sortParams'] === ['sort' => 'email', 'dir' => 'desc']
                    // un en-tête garde la recherche, perd le numéro de page, et inverse le sens de la colonne triée
                    && $data['headers']['email']['query'] === 'q=Lys&sort=email&dir=asc'
                    && $data['headers']['name']['query'] === 'q=Lys&sort=name&dir=asc'
                    && $data['headers']['email']['aria'] === 'descending';
            }));

        $this->controller()->index();
    }

    public function testIndexSearchIsABoundParameterAndKeptInTheLinks(): void
    {
        $this->get(['q' => '  50%_off ', 'sort' => 'name']);

        $this->db->expects($this->once())
            ->method('fetchField')
            ->with(
                $this->logicalAnd($this->stringContains('LIKE ?'), $this->stringContains('deleted_at IS NULL')),
                ['%50\\%\\_off%', '%50\\%\\_off%', '%50\\%\\_off%']
            )
            ->willReturn('0');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with(
                $this->stringContains('ORDER BY name COLLATE NOCASE ASC, id ASC'),
                ['%50\\%\\_off%', '%50\\%\\_off%', '%50\\%\\_off%', 3, 0]
            )
            ->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/index',
                $this->callback(static function (array $data): bool {
                    return $data['q'] === '50%_off'
                        && $data['sort'] === 'name'
                        && $data['params'] === ['q' => '50%_off', 'sort' => 'name', 'dir' => 'asc']
                        && $data['first'] === 0
                        && $data['last'] === 0;
                })
            );

        $this->controller()->index();
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function sortProvider(): array
    {
        return [
            'par defaut' => [[], 'ORDER BY created_at ASC, id ASC'],
            'date de creation' => [['sort' => 'created'], 'ORDER BY created_at ASC, id ASC'],
            'plus recents' => [['sort' => 'created', 'dir' => 'desc'], 'ORDER BY created_at DESC, id ASC'],
            'nom' => [['sort' => 'name'], 'ORDER BY name COLLATE NOCASE ASC, id ASC'],
            'nom decroissant' => [['sort' => 'name', 'dir' => 'desc'], 'ORDER BY name COLLATE NOCASE DESC, id ASC'],
            'telephone, vides en dernier' => [['sort' => 'phone', 'dir' => 'desc'], "ORDER BY (phone IS NULL OR phone = '') ASC, phone DESC, id ASC"],
            'email, vides en dernier' => [['sort' => 'email'], "ORDER BY (email IS NULL OR email = '') ASC, email COLLATE NOCASE ASC, id ASC"],
            'sens invalide' => [['sort' => 'name', 'dir' => 'sideways'], 'ORDER BY name COLLATE NOCASE ASC, id ASC'],
            'ancien tri supprime' => [['sort' => 'recent'], 'ORDER BY created_at ASC, id ASC'],
            'inconnu' => [['sort' => 'id; DROP TABLE customers'], 'ORDER BY created_at ASC, id ASC'],
            'colonne cachee' => [['sort' => 'deleted_at'], 'ORDER BY created_at ASC, id ASC'],
            'tableau' => [['sort' => ['name']], 'ORDER BY created_at ASC, id ASC'],
        ];
    }

    /**
     * Seules les clés de la liste autorisée peuvent choisir l'ordre : le texte reçu n'entre jamais dans le SQL.
     *
     * @dataProvider sortProvider
     *
     * @param array<string, mixed> $query
     */
    public function testIndexSortComesFromAnAllowedList(array $query, string $expectedOrderBy): void
    {
        $this->get($query);
        $this->db->method('fetchField')->willReturn('4');
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalAnd($this->stringContains($expectedOrderBy), $this->logicalNot($this->stringContains('DROP'))), [3, 0])
            ->willReturn([]);

        $this->controller()->index();
    }

    /**
     * @return array<string, array{array<string, mixed>, int, int}>
     */
    public function pageProvider(): array
    {
        return [
            'page 2' => [['page' => '2'], 2, 3],
            'absente' => [[], 1, 0],
            'invalide' => [['page' => 'abc'], 1, 0],
            'negative' => [['page' => '-4'], 1, 0],
            'trop grande' => [['page' => '99'], 3, 6],
        ];
    }

    /**
     * @dataProvider pageProvider
     *
     * @param array<string, mixed> $query
     */
    public function testIndexPageAndOffset(array $query, int $expectedPage, int $expectedOffset): void
    {
        $this->get($query);
        $this->db->method('fetchField')->willReturn('7'); // 7 clients, 3 par page : 3 pages
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('LIMIT ? OFFSET ?'), [3, $expectedOffset])
            ->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/index',
                $this->callback(static function (array $data) use ($expectedPage): bool {
                    return $data['page'] === $expectedPage && $data['totalPages'] === 3;
                })
            );

        $this->controller()->index();
    }

    public function testIndexWithNoCustomerStillHasOnePage(): void
    {
        $this->get();
        $this->db->method('fetchField')->willReturn('0');
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/index',
                $this->callback(static function (array $data): bool {
                    return $data['page'] === 1 && $data['totalPages'] === 1 && $data['total'] === 0;
                })
            );

        $this->controller()->index();
    }

    public function testIndexLeavesTheFlashMessageToTheLayout(): void
    {
        $this->get();
        $this->db->method('fetchField')->willReturn('0');
        $this->db->method('fetchAll')->willReturn([]);
        $this->session->set('flash_success', 'Bravo');

        $this->controller()->index();

        // La page de mise en forme (layout.twig) lit et efface le message : la liste ne doit pas le consommer.
        $this->assertSame('Bravo', $this->session->get('flash_success'));
    }

    public function testShowRendersCustomerWithHisOrders(): void
    {
        $customer = ['id' => 6, 'name' => 'Librairie Test'];
        $orders = [['id' => 2, 'status' => 'livree', 'created_at' => '2026-12-03T14:00:00Z', 'total' => '44000']];
        $this->customers->expects($this->once())->method('findActive')->with(6)->willReturn($customer);
        $this->db->method('fetchAll')->willReturn($orders);

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/show', ['customer' => $customer, 'orders' => $orders]);

        $this->controller()->show('6');
    }

    public function testShowAsManagerListsOrdersOfAllUsers(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->customers->method('findActive')->willReturn(['id' => 6, 'name' => 'Librairie Test']);
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->logicalNot($this->stringContains('o.user_id')), [6])
            ->willReturn([]);

        $this->controller()->show('6');
    }

    public function testShowAsUserListsOnlyHisOwnOrders(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->customers->method('findActive')->willReturn(['id' => 6, 'name' => 'Librairie Test']);
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('o.user_id = ?'), [6, 3])
            ->willReturn([]);

        $this->controller()->show('6');
    }

    public function testShowUnknownCustomerIsNotFound(): void
    {
        $this->customers->expects($this->once())->method('findActive')->with(9999)->willReturn(null);
        $this->db->expects($this->never())->method('fetchAll');

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->show('9999');
    }

    public function testCreateRendersEmptyFormWithToken(): void
    {
        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/form', [
                'values' => ['name' => '', 'phone' => null, 'email' => null, 'address' => null],
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
                'customer_id' => null,
            ]);

        $this->controller()->create();

        $this->assertSame(200, $this->response->status());
    }

    public function testStoreInsertsValidCustomerThenRedirects(): void
    {
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => '  Librairie Test ',
            'phone' => '034 11 222 33',
            'email' => '',
            'address' => 'Antsirabe',
        ]);

        $this->customers->expects($this->once())
            ->method('add')
            ->with([
                'name' => 'Librairie Test',
                'phone' => '034 11 222 33',
                'email' => null,
                'address' => 'Antsirabe',
            ])
            ->willReturn(6);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers/6');

        $this->controller()->store();

        $this->assertSame('Le client « Librairie Test » a été ajouté.', $this->session->get('flash_success'));
    }

    public function testStoreWithInvalidDataShowsFormAgainAndInsertsNothing(): void
    {
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => '',
            'email' => 'pas-un-email',
            'address' => 'Ma rue',
        ]);

        $this->customers->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/form',
                $this->callback(static function (array $data): bool {
                    return array_keys($data['errors']) === ['name', 'email']
                        && $data['values']['address'] === 'Ma rue';
                })
            );

        $this->controller()->store();

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function badCsrfProvider(): array
    {
        return [
            'jeton absent' => [['name' => 'Pirate']],
            'jeton faux' => [['name' => 'Pirate', 'csrf_token' => 'deadbeef']],
            'jeton en tableau' => [['name' => 'Pirate', 'csrf_token' => ['x']]],
        ];
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testStoreWithBadCsrfTokenIsRefused(array $data): void
    {
        $this->csrf->token();
        $this->post($data);

        $this->customers->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/form',
                $this->callback(static function (array $form): bool {
                    return isset($form['errors']['form']);
                })
            );

        $this->controller()->store();

        $this->assertSame(403, $this->response->status());
    }

    // ------------------------------------------------------------------
    // Modification
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function existingCustomer(): array
    {
        return [
            'id' => 4,
            'name' => 'Association Fihavanana',
            'phone' => '034 00 000 04',
            'email' => null,
            'address' => 'Isotry',
            'created_at' => '2026-12-02T11:00:00Z',
        ];
    }

    public function testEditRendersFormFilledWithCurrentValues(): void
    {
        $this->customers->expects($this->once())->method('findActive')->with(4)->willReturn($this->existingCustomer());

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/form', [
                'values' => [
                    'name' => 'Association Fihavanana',
                    'phone' => '034 00 000 04',
                    'email' => null,
                    'address' => 'Isotry',
                ],
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
                'customer_id' => 4,
            ]);

        $this->controller()->edit('4');

        $this->assertSame(200, $this->response->status());
    }

    public function testEditUnknownCustomerIsNotFound(): void
    {
        $this->customers->method('findActive')->willReturn(null);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('9999');
    }

    public function testUpdateSavesValidDataThenRedirectsToTheCustomer(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => ' Association Fihavanana 2 ',
            'phone' => '',
            'email' => 'fihavanana@asso.test',
            'address' => 'Isotry',
        ]);

        $this->customers->expects($this->once())
            ->method('change')
            ->with(
                4,
                [
                    'name' => 'Association Fihavanana 2',
                    'phone' => null,
                    'email' => 'fihavanana@asso.test',
                    'address' => 'Isotry',
                ]
            )
            ->willReturn(1);
        $this->customers->expects($this->never())->method('add');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers/4');

        $this->controller()->update('4');

        $this->assertSame(
            'Le client « Association Fihavanana 2 » a été modifié.',
            $this->session->get('flash_success')
        );
    }

    public function testUpdateWithInvalidDataShowsFormAgainAndChangesNothing(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => '',
            'email' => 'pas-un-email',
        ]);

        $this->customers->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/form',
                $this->callback(static function (array $data): bool {
                    return array_keys($data['errors']) === ['name', 'email'] && $data['customer_id'] === 4;
                })
            );

        $this->controller()->update('4');

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testUpdateWithBadCsrfTokenIsRefused(array $data): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->csrf->token();
        $this->post($data);

        $this->customers->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/form',
                $this->callback(static function (array $form): bool {
                    return isset($form['errors']['form']) && $form['customer_id'] === 4;
                })
            );

        $this->controller()->update('4');

        $this->assertSame(403, $this->response->status());
    }

    public function testUpdateUnknownCustomerIsNotFoundAndChangesNothing(): void
    {
        $this->customers->method('findActive')->willReturn(null);
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'X']);

        $this->customers->expects($this->never())->method('change');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->update('9999');
    }

    // ------------------------------------------------------------------
    // Suppression
    // ------------------------------------------------------------------

    public function testConfirmDeleteAsksConfirmationAndDeletesNothing(): void
    {
        $customer = $this->existingCustomer();
        $this->customers->method('findActive')->willReturn($customer);

        $this->customers->expects($this->never())->method('softDelete');
        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/delete', [
                'customer' => $customer,
                'csrf_token' => $this->csrf->token(),
                'error' => null,
            ]);

        $this->controller()->confirmDelete('4');
    }

    public function testConfirmDeleteUnknownCustomerIsNotFound(): void
    {
        $this->customers->method('findActive')->willReturn(null);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->confirmDelete('9999');
    }

    public function testDeleteIsLogicalAndRedirectsToTheList(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->post(['csrf_token' => $this->csrf->token()]);

        // Suppression logique par le modèle (voir CustomerModelTest : deleted_at est rempli, la ligne reste).
        $this->customers->expects($this->once())
            ->method('softDelete')
            ->with(4)
            ->willReturnCallback(function (): int {
                $this->assertTrue($this->inTransaction, 'la suppression doit être dans la transaction');

                return 1;
            });
        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_soft', null, 'customer', 4, 'Client « Association Fihavanana »')
            ->willReturnCallback(function (): void {
                $this->assertTrue($this->inTransaction, 'la ligne de journal doit être dans la transaction');
            });
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->delete('4');

        $this->assertSame(
            'Le client « Association Fihavanana » a été supprimé.',
            $this->session->get('flash_success')
        );
    }

    public function testDeleteWritesTheNameOfThePersonWhoDeletedInTheJournal(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->customers->method('softDelete')->willReturn(1);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_soft', 2, 'customer', 4, 'Client « Association Fihavanana »');

        $this->controller()->delete('4');
    }

    public function testDeleteOfACustomerAlreadyDeletedByAnotherPersonWritesNothingInTheJournal(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->post(['csrf_token' => $this->csrf->token()]);

        // Aucune ligne changée : quelqu'un a supprimé ce client juste avant.
        $this->customers->expects($this->once())->method('softDelete')->willReturn(0);
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->delete('4');
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testDeleteWithBadCsrfTokenIsRefused(array $data): void
    {
        $customer = $this->existingCustomer();
        $this->customers->method('findActive')->willReturn($customer);
        $this->csrf->token();
        $this->post($data);

        $this->customers->expects($this->never())->method('softDelete');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/delete',
                $this->callback(static function (array $page): bool {
                    return is_string($page['error']);
                })
            );

        $this->controller()->delete('4');

        $this->assertSame(403, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    public function testDeleteUnknownOrAlreadyDeletedCustomerIsNotFound(): void
    {
        $this->customers->method('findActive')->willReturn(null);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->customers->expects($this->never())->method('softDelete');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->delete('9999');
    }

    // ------------------------------------------------------------------
    // Suppression définitive (administrateur seulement, route protégée par AdminMiddleware)
    // ------------------------------------------------------------------

    public function testPurgeDeletesTheRowForGoodWhenNoOrderUsesTheCustomer(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->db->expects($this->once())
            ->method('fetchField')
            ->with($this->stringContains('FROM orders WHERE customer_id = ?'), [4])
            ->willReturn('0');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->once())
            ->method('delete')
            ->with('customers', 'id = ?', [4])
            ->willReturnCallback(function (): int {
                $this->assertTrue($this->inTransaction, 'la suppression doit être dans la transaction');

                return 1;
            });
        $this->audit->expects($this->once())
            ->method('record')
            ->with('delete_hard', null, 'customer', 4, 'Client « Association Fihavanana »')
            ->willReturnCallback(function (): void {
                $this->assertTrue($this->inTransaction, 'la ligne de journal doit être dans la transaction');
            });
        $this->customers->expects($this->never())->method('softDelete');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->purge('4');

        $this->assertSame(
            'Le client « Association Fihavanana » a été supprimé définitivement.',
            $this->session->get('flash_success')
        );
    }

    public function testPurgeIsBlockedWhileOrdersStillUseTheCustomer(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->db->method('fetchField')->willReturn('3');
        $this->audit->expects($this->never())->method('record');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('delete');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'customers/delete',
                $this->callback(static function (array $page): bool {
                    return is_string($page['error']) && strpos($page['error'], '3 commandes utilisent') !== false;
                })
            );

        $this->controller()->purge('4');

        $this->assertSame(409, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    public function testPurgeIsBlockedWhenTheDatabaseRefusesTheDelete(): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->db->method('fetchField')->willReturn('0');
        $this->db->method('delete')->willThrowException(new PDOException('FOREIGN KEY constraint failed'));
        $this->audit->expects($this->never())->method('record');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render')->with('customers/delete', $this->anything());

        $this->controller()->purge('4');

        $this->assertSame(409, $this->response->status());
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testPurgeWithBadCsrfTokenIsRefused(array $data): void
    {
        $this->customers->method('findActive')->willReturn($this->existingCustomer());
        $this->csrf->token();
        $this->post($data);

        $this->db->expects($this->never())->method('delete');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('render')->with('customers/delete', $this->anything());

        $this->controller()->purge('4');

        $this->assertSame(403, $this->response->status());
    }

    public function testPurgeUnknownCustomerIsNotFound(): void
    {
        $this->customers->method('findActive')->willReturn(null);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('delete');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->purge('9999');
    }
}
