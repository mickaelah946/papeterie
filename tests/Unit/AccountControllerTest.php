<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AccountController;
use App\Utils\AuditLog;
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

class AccountControllerTest extends TestCase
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

    /** @var AuditLog&MockObject */
    private $audit;

    /** @var bool vrai pendant qu'une transaction est ouverte (voir setUp) */
    private $inTransaction = false;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect', 'notFound'])
            ->getMock();
        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'update', 'transaction'])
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

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);

        // L'administrateur connecté est le compte n°1.
        $this->auth->login(1, 'Admin Papeterie', 'administrateur');
    }

    private function controller(): AccountController
    {
        return new AccountController($this->app, $this->db, $this->auth, new Flash($this->session), $this->csrf, $this->audit);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data): void
    {
        $request = new Request(['url' => '/', 'base' => '/', 'method' => 'POST', 'type' => '', 'query' => new Collection(), 'data' => new Collection($data)]);
        $this->app->method('request')->willReturn($request);
    }

    public function testIndexListsTheAccountsWithTheRoles(): void
    {
        $users = [['id' => 1, 'name' => 'Admin Papeterie', 'email' => 'admin@papeterie.test', 'role' => 'administrateur', 'created_at' => '2026-12-01T08:00:00Z']];
        $this->db->method('fetchAll')->willReturn($users);

        $this->app->expects($this->once())
            ->method('render')
            ->with('accounts/index', [
                'users' => $users,
                'roles' => ['utilisateur', 'gestionnaire', 'administrateur'],
                'error' => null,
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->index();
    }

    public function testRoleIsChangedThenTheListIsShownAgain(): void
    {
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'name' => 'Employe Test', 'role' => 'utilisateur']]);
        $this->post(['csrf_token' => $this->csrf->token(), 'role' => 'gestionnaire']);

        // Le changement de rôle et sa ligne de journal s'écrivent tous les deux dans la transaction.
        $this->db->expects($this->once())
            ->method('update')
            ->with('users', ['role' => 'gestionnaire'], 'id = ?', [3])
            ->willReturnCallback(function (): int {
                $this->assertTrue($this->inTransaction, 'le changement de rôle doit être dans la transaction');

                return 1;
            });
        $this->audit->expects($this->once())
            ->method('record')
            ->with('role_changed', 1, 'user', 3, 'Compte « Employe Test » : de « utilisateur » à « gestionnaire »')
            ->willReturnCallback(function (): void {
                $this->assertTrue($this->inTransaction, 'la ligne de journal doit être dans la transaction');
            });
        $this->app->expects($this->once())->method('redirect')->with('/accounts');

        $this->controller()->updateRole('3');

        $this->assertStringContainsString('Employe Test', (string) $this->session->get('flash_success'));
        $this->assertStringContainsString('gestionnaire', (string) $this->session->get('flash_success'));
    }

    public function testAskingForTheRoleThatTheAccountAlreadyHasChangesAndWritesNothing(): void
    {
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'name' => 'Employe Test', 'role' => 'gestionnaire']]);
        $this->post(['csrf_token' => $this->csrf->token(), 'role' => 'gestionnaire']);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->once())->method('redirect')->with('/accounts');

        $this->controller()->updateRole('3');
    }

    public function testNobodyCanChangeHisOwnRole(): void
    {
        $this->db->method('fetchAll')->willReturn([['id' => 1, 'name' => 'Admin Papeterie', 'role' => 'administrateur']]);
        $this->post(['csrf_token' => $this->csrf->token(), 'role' => 'utilisateur']);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('accounts/index', $this->callback(static function (array $data): bool {
                return is_string($data['error']);
            }));

        $this->controller()->updateRole('1');

        $this->assertSame(403, $this->response->status());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function unknownRoleProvider(): array
    {
        return [
            'inconnu' => ['superadmin'],
            'visiteur' => ['visiteur'],
            'vide' => [''],
            'absent' => [null],
            'tableau' => [['administrateur']],
        ];
    }

    /**
     * Seuls les trois rôles de la base sont acceptés (« visiteur » n'est pas un rôle enregistré).
     *
     * @dataProvider unknownRoleProvider
     *
     * @param mixed $role
     */
    public function testUnknownRoleIsRefused($role): void
    {
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'name' => 'Employe Test', 'role' => 'utilisateur']]);
        $this->post(['csrf_token' => $this->csrf->token(), 'role' => $role]);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->updateRole('3');

        $this->assertSame(422, $this->response->status());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function badCsrfProvider(): array
    {
        return [
            'jeton absent' => [['role' => 'administrateur']],
            'jeton faux' => [['role' => 'administrateur', 'csrf_token' => 'deadbeef']],
            'jeton en tableau' => [['role' => 'administrateur', 'csrf_token' => ['x']]],
        ];
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $data
     */
    public function testBadCsrfTokenChangesNothing(array $data): void
    {
        $this->csrf->token();
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'name' => 'Employe Test', 'role' => 'utilisateur']]);
        $this->post($data);

        $this->db->expects($this->never())->method('update');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->updateRole('3');

        $this->assertSame(403, $this->response->status());
    }

    public function testUnknownAccountIsNotFound(): void
    {
        $this->db->method('fetchAll')->willReturn([]);
        $this->post(['csrf_token' => $this->csrf->token(), 'role' => 'gestionnaire']);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->once())->method('notFound');

        $this->controller()->updateRole('999');
    }
}
