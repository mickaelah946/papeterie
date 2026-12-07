<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\CustomerController;
use App\Utils\CsrfGuard;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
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

    /** @var Response */
    private $response;

    protected function setUp(): void
    {
        // render / request / response / redirect / notFound sont des méthodes « magiques » d'Engine.
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect', 'notFound'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'update', 'fetchAll', 'fetchField'])
            ->getMock();

        $this->session = new ArraySession();
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
    }

    private function controller(): CustomerController
    {
        return new CustomerController($this->app, $this->db, $this->session, $this->csrf);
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

    public function testIndexRendersCustomersWithPaginationAndNoMessageByDefault(): void
    {
        $rows = [['id' => 1, 'name' => 'École Les Lys']];
        $this->get();
        $this->db->method('fetchField')->willReturn('7');
        $this->db->method('fetchAll')->willReturn($rows);

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/index', [
                'customers' => $rows,
                'page' => 1,
                'totalPages' => 3,
                'total' => 7,
                'success' => null,
            ]);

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

    public function testIndexShowsFlashMessageOnlyOnce(): void
    {
        $this->get();
        $this->db->method('fetchField')->willReturn('0');
        $this->db->method('fetchAll')->willReturn([]);
        $this->session->set('flash_success', 'Bravo');

        $received = [];
        $this->app->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$received): void {
                $received[] = $data['success'];
            }
        );

        $this->controller()->index();
        $this->controller()->index();

        $this->assertSame(['Bravo', null], $received);
    }

    public function testShowRendersCustomerAndFlashMessageOnce(): void
    {
        $customer = ['id' => 6, 'name' => 'Librairie Test'];
        $this->db->method('fetchAll')->willReturn([$customer]);
        $this->session->set('flash_success', 'Bravo');

        $received = [];
        $this->app->method('render')->willReturnCallback(
            static function (string $template, array $data) use (&$received): void {
                $received[] = [$template, $data['customer'], $data['success']];
            }
        );

        $this->controller()->show('6');
        $this->controller()->show(6);

        $this->assertSame([
            ['customers/show', $customer, 'Bravo'],
            ['customers/show', $customer, null],
        ], $received);
    }

    public function testShowUnknownCustomerIsNotFound(): void
    {
        $this->db->method('fetchAll')->willReturn([]);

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

        $this->db->expects($this->once())
            ->method('insert')
            ->with('customers', [
                'name' => 'Librairie Test',
                'phone' => '034 11 222 33',
                'email' => null,
                'address' => 'Antsirabe',
            ])
            ->willReturn('6');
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

        $this->db->expects($this->never())->method('insert');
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

        $this->db->expects($this->never())->method('insert');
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
        $this->db->method('fetchAll')->willReturn([$this->existingCustomer()]);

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
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->edit('9999');
    }

    public function testUpdateSavesValidDataThenRedirectsToTheCustomer(): void
    {
        $this->db->method('fetchAll')->willReturn([$this->existingCustomer()]);
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => ' Association Fihavanana 2 ',
            'phone' => '',
            'email' => 'fihavanana@asso.test',
            'address' => 'Isotry',
        ]);

        $this->db->expects($this->once())
            ->method('update')
            ->with(
                'customers',
                [
                    'name' => 'Association Fihavanana 2',
                    'phone' => null,
                    'email' => 'fihavanana@asso.test',
                    'address' => 'Isotry',
                ],
                'id = ? AND deleted_at IS NULL',
                [4]
            )
            ->willReturn(1);
        $this->db->expects($this->never())->method('insert');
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
        $this->db->method('fetchAll')->willReturn([$this->existingCustomer()]);
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => '',
            'email' => 'pas-un-email',
        ]);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([$this->existingCustomer()]);
        $this->csrf->token();
        $this->post($data);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([]);
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'X']);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([$customer]);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->confirmDelete('9999');
    }

    public function testDeleteIsLogicalAndRedirectsToTheList(): void
    {
        $this->db->method('fetchAll')->willReturn([$this->existingCustomer()]);
        $this->post(['csrf_token' => $this->csrf->token()]);

        // Suppression logique : un UPDATE de deleted_at (date ISO 8601), jamais un DELETE.
        $this->db->expects($this->once())
            ->method('update')
            ->with(
                'customers',
                $this->callback(static function (array $data): bool {
                    return array_keys($data) === ['deleted_at']
                        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $data['deleted_at']) === 1;
                }),
                'id = ? AND deleted_at IS NULL',
                [4]
            )
            ->willReturn(1);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->delete('4');

        $this->assertSame(
            'Le client « Association Fihavanana » a été supprimé.',
            $this->session->get('flash_success')
        );
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testDeleteWithBadCsrfTokenIsRefused(array $data): void
    {
        $customer = $this->existingCustomer();
        $this->db->method('fetchAll')->willReturn([$customer]);
        $this->csrf->token();
        $this->post($data);

        $this->db->expects($this->never())->method('update');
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
        $this->db->method('fetchAll')->willReturn([]);
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->delete('9999');
    }
}
