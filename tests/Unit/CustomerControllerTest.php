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
        // render / request / response / redirect sont des méthodes « magiques » d'Engine.
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'fetchAll'])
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

    public function testIndexRendersCustomersAndNoMessageByDefault(): void
    {
        $rows = [['id' => 1, 'name' => 'École Les Lys']];
        $this->db->method('fetchAll')->willReturn($rows);

        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/index', ['customers' => $rows, 'success' => null]);

        $this->controller()->index();
    }

    public function testIndexShowsFlashMessageOnlyOnce(): void
    {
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

    public function testCreateRendersEmptyFormWithToken(): void
    {
        $this->app->expects($this->once())
            ->method('render')
            ->with('customers/form', [
                'values' => ['name' => '', 'phone' => null, 'email' => null, 'address' => null],
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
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
        $this->app->expects($this->once())->method('redirect')->with('/customers');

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
}
