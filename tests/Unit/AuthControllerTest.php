<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AuthController;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\ArraySession;

class AuthControllerTest extends TestCase
{
    /** @var Engine&MockObject */
    private $app;

    /** @var SimplePdo&MockObject */
    private $db;

    /** @var ArraySession */
    private $session;

    /** @var Auth */
    private $auth;

    /** @var Flash */
    private $flash;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Response */
    private $response;

    /** @var AuditLog&MockObject */
    private $audit;

    /** @var EmailVerifier&MockObject */
    private $verifier;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['insert', 'update', 'fetchAll'])
            ->getMock();

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->flash = new Flash($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
        $this->audit = $this->createMock(AuditLog::class);
        $this->verifier = $this->createMock(EmailVerifier::class);
    }

    private function controller(): AuthController
    {
        return new AuthController($this->app, $this->db, $this->auth, $this->flash, $this->csrf, $this->audit, $this->verifier);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data): void
    {
        $request = new Request([
            'url' => '/',
            'base' => '/',
            'method' => 'POST',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection($data),
        ]);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function registration(array $override = []): array
    {
        return array_merge([
            'csrf_token' => $this->csrf->token(),
            'name' => 'Marie Rakoto',
            'email' => 'Marie@Exemple.com',
            'password' => 'motdepasse1',
            'password_confirmation' => 'motdepasse1',
        ], $override);
    }

    /**
     * Ligne de la table users, avec un vrai hash.
     *
     * @return array<string, mixed>
     */
    private function userRow(string $password = 'Admin2026!', string $role = 'administrateur'): array
    {
        return [
            'id' => 1,
            'name' => 'Admin Papeterie',
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
        ];
    }

    // ------------------------------------------------------------------
    // Inscription
    // ------------------------------------------------------------------

    public function testShowRegisterRendersEmptyForm(): void
    {
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/register', [
                'values' => ['name' => '', 'email' => ''],
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->showRegister();

        $this->assertSame(200, $this->response->status());
    }

    public function testRegisterCreatesAHashedUserWithRoleUserThenLogsIn(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([]); // e-mail pas encore utilisé

        $stored = [];
        $this->db->expects($this->once())
            ->method('insert')
            ->willReturnCallback(static function (string $table, array $data) use (&$stored): string {
                $stored = ['table' => $table] + $data;

                return '12';
            });
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->register();

        $this->assertSame('users', $stored['table']);
        $this->assertSame('Marie Rakoto', $stored['name']);
        $this->assertSame('marie@exemple.com', $stored['email']);
        $this->assertSame('utilisateur', $stored['role']);
        $this->assertNotSame('motdepasse1', $stored['password_hash'], 'le mot de passe ne doit jamais être stocké en clair');
        $this->assertTrue(password_verify('motdepasse1', $stored['password_hash']));
        $this->assertSame(['id' => 12, 'name' => 'Marie Rakoto', 'role' => 'utilisateur'], $this->auth->user());
        $this->assertSame(1, $this->session->regenerations);
        $this->assertNotNull($this->flash->take());
    }

    public function testRegisterSendsTheVerificationLinkToTheNewAddressAndSaysSo(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('insert')->willReturn('12');

        $this->verifier->expects($this->once())
            ->method('sendLink')
            ->with(12, 'Marie Rakoto', 'marie@exemple.com')
            ->willReturn(true);

        $this->controller()->register();

        $flash = (string) $this->flash->take();
        $this->assertStringContainsString('Votre compte a été créé.', $flash);
        $this->assertStringContainsString('pour vérifier votre adresse (lien valable 24 heures)', $flash);
    }

    public function testRegisterKeepsTheAccountWhenTheVerificationEmailCannotBeWritten(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->expects($this->once())->method('insert')->willReturn('12');
        $this->verifier->method('sendLink')->willThrowException(new RuntimeException('Impossible d\'écrire'));
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->register();

        $this->assertSame(['id' => 12, 'name' => 'Marie Rakoto', 'role' => 'utilisateur'], $this->auth->user(), 'le compte est créé et connecté quand même');
        $flash = (string) $this->flash->take();
        $this->assertStringContainsString('Votre compte a été créé.', $flash);
        $this->assertStringContainsString('n\'a pas pu être envoyé', $flash);
    }

    public function testRegisterWithInvalidDataSendsNoVerificationEmail(): void
    {
        $this->post($this->registration(['password' => 'court', 'password_confirmation' => 'court']));
        $this->db->method('fetchAll')->willReturn([]);

        $this->verifier->expects($this->never())->method('sendLink');

        $this->controller()->register();
    }

    public function testRegisterWithAnAddressAlreadyUsedSendsNoVerificationEmail(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([['id' => 1]]);

        $this->verifier->expects($this->never())->method('sendLink');
        $this->db->expects($this->never())->method('insert');

        $this->controller()->register();
    }

    public function testRegisterIgnoresARoleSentByTheForm(): void
    {
        $this->post($this->registration(['role' => 'administrateur']));
        $this->db->method('fetchAll')->willReturn([]);

        $this->db->expects($this->once())
            ->method('insert')
            ->with('users', $this->callback(static function (array $data): bool {
                return $data['role'] === 'utilisateur';
            }))
            ->willReturn('12');

        $this->controller()->register();

        $this->assertSame('utilisateur', $this->auth->role());
    }

    public function testRegisterWithInvalidDataShowsFormAgainWithoutPassword(): void
    {
        $this->post($this->registration(['name' => '', 'password' => 'court', 'password_confirmation' => 'court']));
        $this->db->method('fetchAll')->willReturn([]);

        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'auth/register',
                $this->callback(static function (array $page): bool {
                    return array_keys($page['errors']) === ['name', 'password']
                        && $page['values'] === ['name' => '', 'email' => 'marie@exemple.com']
                        && !in_array('court', $page, true);
                })
            );

        $this->controller()->register();

        $this->assertSame(422, $this->response->status());
        $this->assertFalse($this->auth->check());
    }

    public function testRegisterWithAnEmailAlreadyUsedIsRefused(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([['id' => 1]]);

        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/register', $this->callback(static function (array $page): bool {
                return isset($page['errors']['email']);
            }));

        $this->controller()->register();

        $this->assertSame(422, $this->response->status());
        $this->assertFalse($this->auth->check());
    }

    public function testRegisterWhenTheDatabaseRefusesADuplicateEmailIsRefused(): void
    {
        $this->post($this->registration());
        $this->db->method('fetchAll')->willReturn([]);
        $this->db->method('insert')->willThrowException(new PDOException('UNIQUE constraint failed: users.email'));

        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/register', $this->callback(static function (array $page): bool {
                return isset($page['errors']['email']);
            }));

        $this->controller()->register();

        $this->assertSame(422, $this->response->status());
        $this->assertFalse($this->auth->check());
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
    public function testRegisterWithBadCsrfTokenIsRefused(array $csrf): void
    {
        $this->csrf->token();
        $this->post(array_diff_key($this->registration(), ['csrf_token' => 1]) + $csrf);

        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/register', $this->callback(static function (array $page): bool {
                return isset($page['errors']['form']);
            }));

        $this->controller()->register();

        $this->assertSame(403, $this->response->status());
        $this->assertFalse($this->auth->check());
    }

    // ------------------------------------------------------------------
    // Connexion
    // ------------------------------------------------------------------

    public function testShowLoginRendersForm(): void
    {
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/login', ['email' => '', 'error' => null, 'csrf_token' => $this->csrf->token()]);

        $this->controller()->showLogin();
    }

    /**
     * @return array<string, array{string}>
     */
    public function roleProvider(): array
    {
        return [
            'utilisateur' => ['utilisateur'],
            'gestionnaire' => ['gestionnaire'],
            'administrateur' => ['administrateur'],
        ];
    }

    /**
     * @dataProvider roleProvider
     */
    public function testLoginWithRightPasswordOpensTheSessionWithTheRoleOfTheAccount(string $role): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => ' Admin@Papeterie.test ', 'password' => 'Admin2026!']);
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('lower(email)'), ['admin@papeterie.test'])
            ->willReturn([$this->userRow('Admin2026!', $role)]);

        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->login();

        $this->assertSame(['id' => 1, 'name' => 'Admin Papeterie', 'role' => $role], $this->auth->user());
        $this->assertSame($role, $this->auth->role());
        $this->assertSame(1, $this->session->regenerations, 'le numéro de session change à la connexion');
        $this->assertNotNull($this->flash->take());
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function wrongCredentialsProvider(): array
    {
        return [
            'mauvais mot de passe' => [['email' => 'admin@papeterie.test', 'password' => 'Mauvais2026!']],
            'mot de passe en majuscules' => [['email' => 'admin@papeterie.test', 'password' => 'ADMIN2026!']],
            'mot de passe en tableau' => [['email' => 'admin@papeterie.test', 'password' => ['Admin2026!']]],
        ];
    }

    /**
     * @dataProvider wrongCredentialsProvider
     *
     * @param array<string, mixed> $credentials
     */
    public function testLoginWithWrongPasswordIsRefusedWithAGenericMessage(array $credentials): void
    {
        $this->post(['csrf_token' => $this->csrf->token()] + $credentials);
        $this->db->method('fetchAll')->willReturn([$this->userRow()]);

        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/login', $this->callback(static function (array $page): bool {
                return $page['error'] === 'Adresse e-mail ou mot de passe incorrect.'
                    || $page['error'] === 'Saisissez votre adresse e-mail et votre mot de passe.';
            }));

        $this->controller()->login();

        $this->assertContains($this->response->status(), [401, 422]);
        $this->assertFalse($this->auth->check());
    }

    public function testLoginWithUnknownEmailGivesTheSameMessageAsAWrongPassword(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'inconnu@exemple.com', 'password' => 'Admin2026!']);
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/login', [
                'email' => 'inconnu@exemple.com',
                'error' => 'Adresse e-mail ou mot de passe incorrect.',
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->login();

        $this->assertSame(401, $this->response->status());
        $this->assertFalse($this->auth->check());
    }

    public function testLoginWithAnUnknownEmailIsWrittenInTheJournalWithoutAnyAccount(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'Inconnu@Exemple.com', 'password' => 'Admin2026!']);
        $this->db->method('fetchAll')->willReturn([]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with('login_failed', null, null, null, 'E-mail saisi : inconnu@exemple.com');

        $this->controller()->login();
    }

    public function testLoginWithAWrongPasswordIsWrittenInTheJournalWithTheAccountAimedAtButNotThePassword(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'admin@papeterie.test', 'password' => 'Mauvais2026!']);
        $this->db->method('fetchAll')->willReturn([$this->userRow()]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with(
                'login_failed',
                null,
                'user',
                1,
                $this->callback(static function (string $detail): bool {
                    return $detail === 'E-mail saisi : admin@papeterie.test' && strpos($detail, 'Mauvais2026!') === false;
                })
            );

        $this->controller()->login();
    }

    public function testTheJournalDoesNotKeepWhatIsTypedInTheEmailFieldWhenItIsNotAnEmail(): void
    {
        // Une personne a tapé son mot de passe dans le champ de l'adresse e-mail.
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'MonSecret2026!', 'password' => 'MonSecret2026!']);
        $this->db->method('fetchAll')->willReturn([]);

        $this->audit->expects($this->once())
            ->method('record')
            ->with('login_failed', null, null, null, 'E-mail saisi : adresse non valide');

        $this->controller()->login();
    }

    public function testLoginWithEmptyFieldsAsksToFillThem(): void
    {
        $this->audit->expects($this->never())->method('record');
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => '', 'password' => '']);

        $this->db->expects($this->never())->method('fetchAll');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/login', $this->callback(static function (array $page): bool {
                return is_string($page['error']);
            }));

        $this->controller()->login();

        $this->assertSame(422, $this->response->status());
    }

    public function testLoginNeverShowsThePasswordBackInThePage(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'admin@papeterie.test', 'password' => 'Mauvais2026!']);
        $this->db->method('fetchAll')->willReturn([$this->userRow()]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/login', $this->callback(static function (array $page): bool {
                return !in_array('Mauvais2026!', $page, true);
            }));

        $this->controller()->login();
    }

    public function testLoginRefusesAnAccountWhoseRoleIsNotAKnownRole(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'admin@papeterie.test', 'password' => 'Admin2026!']);
        $this->db->method('fetchAll')->willReturn([$this->userRow('Admin2026!', 'superadmin')]);

        $this->audit->expects($this->once())->method('record')->with('login_failed', null, 'user', 1, 'E-mail saisi : admin@papeterie.test');

        $this->app->expects($this->never())->method('redirect');

        $this->controller()->login();

        $this->assertFalse($this->auth->check());
    }

    public function testLoginUpdatesAnOutdatedHash(): void
    {
        $row = $this->userRow();
        $row['password_hash'] = password_hash('Admin2026!', PASSWORD_BCRYPT, ['cost' => 4]); // coût plus faible que celui par défaut
        $this->post(['csrf_token' => $this->csrf->token(), 'email' => 'admin@papeterie.test', 'password' => 'Admin2026!']);
        $this->db->method('fetchAll')->willReturn([$row]);

        $this->db->expects($this->once())
            ->method('update')
            ->with('users', $this->callback(static function (array $data): bool {
                return password_verify('Admin2026!', (string) $data['password_hash']);
            }), 'id = ?', [1]);

        $this->controller()->login();

        $this->assertTrue($this->auth->check());
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $csrf
     */
    public function testLoginWithBadCsrfTokenIsRefused(array $csrf): void
    {
        $this->csrf->token();
        $this->post(['email' => 'admin@papeterie.test', 'password' => 'Admin2026!'] + $csrf);

        $this->db->expects($this->never())->method('fetchAll');
        $this->audit->expects($this->never())->method('record');
        $this->app->expects($this->never())->method('redirect');

        $this->controller()->login();

        $this->assertSame(403, $this->response->status());
        $this->assertFalse($this->auth->check());
    }

    public function testAlreadyLoggedInUserIsSentAwayFromLoginAndRegister(): void
    {
        $this->auth->login(1, 'Marie', 'utilisateur');
        $this->post($this->registration());

        $this->app->expects($this->never())->method('render');
        $this->db->expects($this->never())->method('insert');
        $this->app->expects($this->exactly(4))->method('redirect')->with('/customers');

        $this->controller()->showLogin();
        $this->controller()->login();
        $this->controller()->showRegister();
        $this->controller()->register();
    }

    // ------------------------------------------------------------------
    // Déconnexion
    // ------------------------------------------------------------------

    public function testLogoutClosesTheSessionAndGoesToLogin(): void
    {
        $this->auth->login(1, 'Marie', 'gestionnaire');
        $this->post(['csrf_token' => $this->csrf->token()]);

        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->logout();

        $this->assertFalse($this->auth->check());
        $this->assertSame('visiteur', $this->auth->role());
        $this->assertSame('Vous êtes déconnecté.', $this->flash->take());
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $csrf
     */
    public function testLogoutWithBadCsrfTokenDoesNothing(array $csrf): void
    {
        $this->auth->login(1, 'Marie', 'gestionnaire');
        $this->csrf->token();
        $this->post($csrf);

        $this->app->expects($this->once())->method('redirect')->with('/');

        $this->controller()->logout();

        $this->assertTrue($this->auth->check());
    }
}
