<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\EmailVerificationController;
use App\Controller\ProfileController;
use App\Utils\Auth;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\ArraySession;

class ProfileControllerTest extends TestCase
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
            ->onlyMethods(['fetchAll', 'update'])
            ->getMock();

        $this->verifier = $this->createMock(EmailVerifier::class);

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);

        // La personne connectée : Rakoto, id 5, profil « utilisateur ».
        $this->auth->login(5, 'Rakoto', Auth::ROLE_USER);
    }

    private function controller(): ProfileController
    {
        return new ProfileController($this->app, $this->db, $this->auth, new Flash($this->session), $this->csrf, $this->verifier);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data): void
    {
        $request = new Request([
            'url' => '/profile',
            'base' => '/',
            'method' => 'POST',
            'type' => '',
            'query' => new Collection(),
            'data' => new Collection($data),
        ]);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function account(): array
    {
        return [
            'id' => 5,
            'name' => 'Rakoto',
            'email' => 'rakoto@example.com',
            'password_hash' => password_hash('Ancien2026!', PASSWORD_BCRYPT, ['cost' => 4]),
        ];
    }

    // ------------------------------------------------------------------
    // Affichage
    // ------------------------------------------------------------------

    public function testShowSendsAVisitorToTheLoginPage(): void
    {
        $this->auth->logout();

        $this->db->expects($this->never())->method('fetchAll');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->show();
    }

    public function testShowRendersTheCurrentValues(): void
    {
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('FROM users WHERE id = ?'), [5])
            ->willReturn([$this->account()]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', [
                'values' => ['name' => 'Rakoto', 'email' => 'rakoto@example.com'],
                'pending_email' => null,
                'errors' => [],
                'password_errors' => [],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->show();

        $this->assertSame(200, $this->response->status());
    }

    public function testShowClosesTheSessionWhenTheAccountNoLongerExists(): void
    {
        $this->db->method('fetchAll')->willReturn([]);

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->show();

        $this->assertNull($this->auth->user());
    }

    // ------------------------------------------------------------------
    // Nom et e-mail
    // ------------------------------------------------------------------

    public function testUpdateSavesTheNameAndSendsALinkToTheNewEmailWithoutChangingTheEmailYet(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => '  Rakoto Jean ', 'email' => 'JEAN@Example.COM']);

        $this->db->expects($this->exactly(2))
            ->method('fetchAll')
            ->withConsecutive(
                [$this->stringContains('FROM users WHERE id = ?'), [5]],
                [$this->stringContains('id <> ?'), ['jean@example.com', 5]]
            )
            ->willReturnOnConsecutiveCalls([$this->account()], []);
        // Le lien part vers la NOUVELLE adresse, avec l'adresse actuelle pour que l'e-mail la cite.
        $this->verifier->expects($this->once())
            ->method('sendLink')
            ->with(5, 'Rakoto Jean', 'jean@example.com', 'rakoto@example.com')
            ->willReturn(true);
        // Seul le nom est écrit : l'adresse ne change qu'à la confirmation du lien.
        $this->db->expects($this->once())
            ->method('update')
            ->with('users', ['name' => 'Rakoto Jean'], 'id = ?', [5]);
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/profile');

        $this->controller()->update();

        $flash = (string) $this->session->get('flash_success');
        $this->assertStringContainsString('jean@example.com', $flash);
        $this->assertStringContainsString('votre adresse actuelle (rakoto@example.com) reste utilisée jusqu\'à la confirmation', $flash);
        // Le nom de la session est à jour, le rôle n'a pas bougé.
        $this->assertSame(['id' => 5, 'name' => 'Rakoto Jean', 'role' => Auth::ROLE_USER], $this->auth->user());
    }

    public function testUpdateOnlyTheNameSendsNoLink(): void
    {
        // Même adresse, écrite autrement (majuscules) : ce n'est pas un changement d'adresse.
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Rakoto Jean', 'email' => 'RAKOTO@example.com']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);

        $this->verifier->expects($this->never())->method('sendLink');
        $this->db->expects($this->once())->method('update')->with('users', ['name' => 'Rakoto Jean'], 'id = ?', [5]);

        $this->controller()->update();

        $this->assertSame('Votre profil a été mis à jour.', $this->session->get('flash_success'));
    }

    public function testUpdateKeepingAStoredAddressWrittenWithCapitalsIsNotAChange(): void
    {
        // Une adresse enregistrée avec des majuscules (ancien compte) : le formulaire la renvoie en minuscules, ce n'est pas un changement.
        $account = $this->account();
        $account['email'] = 'Rakoto@Example.com';
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Rakoto', 'email' => 'rakoto@example.com']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$account], []);

        $this->verifier->expects($this->never())->method('sendLink');
        $this->db->expects($this->once())->method('update')->with('users', ['name' => 'Rakoto'], 'id = ?', [5]);

        $this->controller()->update();

        $this->assertSame('Votre profil a été mis à jour.', $this->session->get('flash_success'));
    }

    public function testUpdateWhenTheLimitOfLinksIsReachedSavesNothing(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Rakoto Jean', 'email' => 'jean@example.com']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);
        $this->verifier->method('sendLink')->willReturn(false);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                return $page['errors'] === ['email' => EmailVerificationController::TOO_MANY_MESSAGE]
                    && $page['values'] === ['name' => 'Rakoto Jean', 'email' => 'jean@example.com'];
            }));

        $this->controller()->update();

        $this->assertSame(429, $this->response->status());
        $this->assertSame('Rakoto', $this->auth->user()['name'] ?? null, 'le nom de la session ne change pas');
    }

    public function testUpdateWhenTheEmailCannotBeWrittenSavesNothingAndSaysSo(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Rakoto Jean', 'email' => 'jean@example.com']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);
        $this->verifier->method('sendLink')->willThrowException(new RuntimeException('disque plein'));

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                return $page['errors'] === ['email' => ProfileController::MAIL_FAILED];
            }));

        $this->controller()->update();

        $this->assertSame(503, $this->response->status());
    }

    public function testThePageShowsTheNewEmailWaitingForConfirmation(): void
    {
        $this->db->method('fetchAll')->willReturn([$this->account()]);
        $this->verifier->expects($this->once())
            ->method('pendingAddress')
            ->with(5, 'rakoto@example.com')
            ->willReturn('jean@example.com');

        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                // L'adresse du compte reste l'ancienne ; la nouvelle est seulement « en attente ».
                return $page['values']['email'] === 'rakoto@example.com' && $page['pending_email'] === 'jean@example.com';
            }));

        $this->controller()->show();
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function roleInTheRequestProvider(): array
    {
        return [
            'administrateur' => ['administrateur'],
            'gestionnaire' => ['gestionnaire'],
            'tableau' => [['administrateur']],
            'texte quelconque' => ['root'],
        ];
    }

    /**
     * Test des droits : même si la requête contient un champ « role », il n'est ni lu ni enregistré.
     *
     * @dataProvider roleInTheRequestProvider
     *
     * @param mixed $role
     */
    public function testUpdateIgnoresAnyRoleSentInTheRequest($role): void
    {
        $this->post([
            'csrf_token' => $this->csrf->token(),
            'name' => 'Rakoto',
            'email' => 'rakoto@example.com',
            'role' => $role,
        ]);

        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);
        // Une seule colonne mise à jour : name. Jamais role, jamais email (il change par le lien de confirmation).
        $this->db->expects($this->once())
            ->method('update')
            ->with('users', ['name' => 'Rakoto'], 'id = ?', [5]);

        $this->controller()->update();

        $this->assertSame(Auth::ROLE_USER, $this->auth->role());
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public function invalidInfoProvider(): array
    {
        return [
            'nom vide' => [['name' => '', 'email' => 'rakoto@example.com'], ['name']],
            'e-mail invalide' => [['name' => 'Rakoto', 'email' => 'pas-un-email'], ['email']],
            'tout est faux' => [['name' => '', 'email' => ''], ['name', 'email']],
        ];
    }

    /**
     * @dataProvider invalidInfoProvider
     *
     * @param array<string, mixed> $changes
     * @param list<string>         $expectedFields
     */
    public function testUpdateWithInvalidDataShowsThePageAgainAndSavesNothing(array $changes, array $expectedFields): void
    {
        $this->post(array_merge(['csrf_token' => $this->csrf->token()], $changes));
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'profile/index',
                $this->callback(static function (array $page) use ($expectedFields): bool {
                    return array_keys($page['errors']) === $expectedFields && $page['password_errors'] === [];
                })
            );

        $this->controller()->update();

        $this->assertSame(422, $this->response->status());
        $this->assertSame('Rakoto', $this->auth->user()['name'] ?? null);
    }

    public function testUpdateRefusesAnEmailUsedByAnotherAccount(): void
    {
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Rakoto', 'email' => 'admin@papeterie.test']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], [['id' => 1]]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->once())
            ->method('render')
            ->with(
                'profile/index',
                $this->callback(static function (array $page): bool {
                    return $page['errors'] === ['email' => 'Cette adresse e-mail est déjà utilisée.'];
                })
            );

        $this->controller()->update();

        $this->assertSame(422, $this->response->status());
    }

    public function testUpdateKeepsTheSameEmailWithoutErrorWhenItIsMine(): void
    {
        // La requête exclut le compte lui-même (id <> ?) : garder son propre e-mail n'est pas un doublon.
        $this->post(['csrf_token' => $this->csrf->token(), 'name' => 'Nouveau nom', 'email' => 'rakoto@example.com']);
        $this->db->method('fetchAll')->willReturnOnConsecutiveCalls([$this->account()], []);

        $this->db->expects($this->once())->method('update');
        $this->app->expects($this->once())->method('redirect')->with('/profile');

        $this->controller()->update();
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
     * @param array<string, mixed> $token
     */
    public function testUpdateWithABadCsrfTokenIsRefused(array $token): void
    {
        $this->post(array_merge(['name' => 'Pirate', 'email' => 'pirate@example.com'], $token));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                return isset($page['errors']['form']);
            }));

        $this->controller()->update();

        $this->assertSame(403, $this->response->status());
    }

    // ------------------------------------------------------------------
    // Mot de passe
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function passwordForm(array $changes = []): array
    {
        return array_merge([
            'csrf_token' => $this->csrf->token(),
            'current_password' => 'Ancien2026!',
            'new_password' => 'Nouveau2026!',
            'new_password_confirmation' => 'Nouveau2026!',
        ], $changes);
    }

    public function testChangePasswordSavesTheNewHashThenRedirects(): void
    {
        $this->post($this->passwordForm());
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->once())
            ->method('update')
            ->with(
                'users',
                $this->callback(static function (array $data): bool {
                    // Une seule colonne, et c'est un hash du nouveau mot de passe (jamais le mot de passe en clair).
                    return array_keys($data) === ['password_hash']
                        && $data['password_hash'] !== 'Nouveau2026!'
                        && password_verify('Nouveau2026!', $data['password_hash']);
                }),
                'id = ?',
                [5]
            );
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/profile');

        $regenerationsBefore = $this->session->regenerations;
        $this->controller()->changePassword();

        $this->assertSame('Votre mot de passe a été modifié.', $this->session->get('flash_success'));
        $this->assertGreaterThan($regenerationsBefore, $this->session->regenerations);
        $this->assertSame(['id' => 5, 'name' => 'Rakoto', 'role' => Auth::ROLE_USER], $this->auth->user());
    }

    public function testChangePasswordIgnoresAnyRoleSentInTheRequest(): void
    {
        $this->post($this->passwordForm(['role' => 'administrateur']));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->once())
            ->method('update')
            ->with('users', $this->callback(static function (array $data): bool {
                return array_keys($data) === ['password_hash'];
            }), 'id = ?', [5]);

        $this->controller()->changePassword();

        $this->assertSame(Auth::ROLE_USER, $this->auth->role());
    }

    public function testChangePasswordWithAWrongCurrentPasswordIsRefused(): void
    {
        $this->post($this->passwordForm(['current_password' => 'FauxMotDePasse1']));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                return $page['errors'] === []
                    && $page['password_errors'] === ['current_password' => 'Le mot de passe actuel est incorrect.'];
            }));

        $this->controller()->changePassword();

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->session->get('flash_success'));
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function invalidPasswordProvider(): array
    {
        return [
            'ancien vide' => [['current_password' => ''], 'current_password'],
            'nouveau trop court' => [['new_password' => 'abc', 'new_password_confirmation' => 'abc'], 'new_password'],
            'identique à l\'ancien' => [['new_password' => 'Ancien2026!', 'new_password_confirmation' => 'Ancien2026!'], 'new_password'],
            'confirmation différente' => [['new_password_confirmation' => 'Autre2026!'], 'new_password_confirmation'],
        ];
    }

    /**
     * @dataProvider invalidPasswordProvider
     *
     * @param array<string, mixed> $changes
     */
    public function testChangePasswordWithInvalidDataSavesNothing(array $changes, string $field): void
    {
        $this->post($this->passwordForm($changes));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page) use ($field): bool {
                return array_keys($page['password_errors']) === [$field];
            }));

        $this->controller()->changePassword();

        $this->assertSame(422, $this->response->status());
    }

    public function testPasswordsAreNeverSentBackToThePage(): void
    {
        $this->post($this->passwordForm(['current_password' => 'FauxMotDePasse1', 'new_password' => 'Nouveau2026!']));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                $json = (string) json_encode($page);

                return strpos($json, 'FauxMotDePasse1') === false
                    && strpos($json, 'Nouveau2026!') === false
                    && strpos($json, 'Ancien2026!') === false
                    && strpos($json, 'password_hash') === false;
            }));

        $this->controller()->changePassword();
    }

    /**
     * @dataProvider badCsrfProvider
     *
     * @param array<string, mixed> $token
     */
    public function testChangePasswordWithABadCsrfTokenIsRefused(array $token): void
    {
        $this->post(array_merge($this->passwordForm(), ['csrf_token' => null], $token));
        $this->db->method('fetchAll')->willReturn([$this->account()]);

        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('profile/index', $this->callback(static function (array $page): bool {
                return isset($page['password_errors']['form']);
            }));

        $this->controller()->changePassword();

        $this->assertSame(403, $this->response->status());
    }
}
