<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\PasswordResetController;
use App\Model\PasswordReset;
use App\Utils\Auth;
use App\Utils\Config;
use App\Utils\CsrfGuard;
use App\Utils\Flash;
use App\Utils\Mailer;
use App\Utils\SecureToken;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\net\Response;
use flight\util\Collection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\ArraySession;

/**
 * « Mot de passe oublié » : la demande du lien, puis le choix du nouveau mot de passe.
 * L'heure est fixée (14 h 00 UTC) et le modèle des demandes est remplacé par un faux, pour vérifier ce que le contrôleur lui demande.
 */
class PasswordResetControllerTest extends TestCase
{
    public const NOW = 1797429600; // 2026-12-16T14:00:00Z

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

    /** @var Mailer&MockObject */
    private $mailer;

    /** @var PasswordReset&MockObject */
    private $resets;

    protected function setUp(): void
    {
        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect'])
            ->getMock();

        $this->db = $this->getMockBuilder(SimplePdo::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['fetchAll', 'update', 'transaction'])
            ->getMock();
        // Comme la vraie méthode : on exécute le contenu de la transaction, avec la même connexion.
        $this->db->method('transaction')->willReturnCallback(function (callable $callback) {
            return $callback($this->db);
        });

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->flash = new Flash($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->app->method('response')->willReturn($this->response);
        $this->mailer = $this->createMock(Mailer::class);
        $this->resets = $this->createMock(PasswordReset::class);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function controller(array $config = []): PasswordResetController
    {
        $resets = $this->resets;

        return new class ($this->app, $this->db, $this->auth, $this->flash, $this->csrf, new Config($config), $this->mailer, $resets) extends PasswordResetController {
            /** @var PasswordReset */
            private $fake;

            public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, Config $config, Mailer $mailer, PasswordReset $fake)
            {
                parent::__construct($app, $db, $auth, $flash, $csrf, $config, $mailer);
                $this->fake = $fake;
            }

            protected function now(): int
            {
                return PasswordResetControllerTest::NOW;
            }

            protected function resets(SimplePdo $db): PasswordReset
            {
                return $this->fake;
            }
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function post(array $data, string $scheme = 'http', string $host = 'localhost:8001'): void
    {
        $request = new Request([
            'url' => '/forgot-password',
            'base' => '/',
            'method' => 'POST',
            'type' => '',
            'scheme' => $scheme,
            'host' => $host,
            'query' => new Collection(),
            'data' => new Collection($data),
        ]);
        $this->app->method('request')->willReturn($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function form(string $email = 'Employe@Papeterie.test'): array
    {
        return ['csrf_token' => $this->csrf->token(), 'email' => $email];
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(): array
    {
        return ['id' => 3, 'name' => 'Employe Test', 'email' => 'employe@papeterie.test'];
    }

    // ------------------------------------------------------------------
    // Afficher la page
    // ------------------------------------------------------------------

    public function testShowRequestRendersTheEmptyForm(): void
    {
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/forgot-password', [
                'email' => '',
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->showRequest();

        $this->assertSame(200, $this->response->status());
    }

    public function testALoggedInPersonIsSentBackToTheApplicationInsteadOfTheForm(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->showRequest();
    }

    public function testALoggedInPersonCannotSendARequestEither(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->post($this->form());

        $this->db->expects($this->never())->method('fetchAll');
        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->sendLink();
    }

    // ------------------------------------------------------------------
    // Demande pour un compte qui existe
    // ------------------------------------------------------------------

    public function testAKnownAccountGetsAHashedTokenStoredAndTheClearLinkByEmail(): void
    {
        $this->post($this->form('  Employe@Papeterie.test '));
        $this->db->expects($this->once())
            ->method('fetchAll')
            ->with($this->stringContains('lower(email) = ?'), ['employe@papeterie.test'])
            ->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(0);

        $stored = [];
        $this->resets->expects($this->once())
            ->method('add')
            ->willReturnCallback(static function (array $data) use (&$stored): int {
                $stored = $data;

                return 1;
            });
        $sent = [];
        $this->mailer->expects($this->once())
            ->method('send')
            ->willReturnCallback(static function (string $to, string $subject, string $body) use (&$sent): void {
                $sent = ['to' => $to, 'subject' => $subject, 'body' => $body];
            });
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->sendLink();

        $this->assertSame(3, $stored['user_id']);
        $this->assertSame('2026-12-16T15:00:00Z', $stored['expires_at'], 'le lien est valable 1 heure');
        $this->assertSame(1, preg_match('#http://localhost:8001/reset-password/([0-9a-f]{64})#', $sent['body'], $found));
        $token = (string) ($found[1] ?? '');
        $this->assertSame(SecureToken::hash($token), $stored['token_hash'], 'la base garde l\'empreinte du jeton envoyé par e-mail');
        $this->assertNotSame($token, $stored['token_hash']);
        $this->assertStringNotContainsString($token, implode('|', array_map('strval', $stored)), 'le jeton en clair n\'est jamais écrit dans la base');
        $this->assertSame('employe@papeterie.test', $sent['to']);
        $this->assertSame('Réinitialisation de votre mot de passe', $sent['subject']);
        $this->assertStringContainsString('Bonjour Employe Test', $sent['body']);
        $this->assertSame(PasswordResetController::SENT_MESSAGE, $this->flash->take());
    }

    public function testTwoRequestsGiveTwoDifferentTokens(): void
    {
        $this->post($this->form());
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(0);

        $hashes = [];
        $this->resets->method('add')->willReturnCallback(static function (array $data) use (&$hashes): int {
            $hashes[] = $data['token_hash'];

            return 1;
        });

        $controller = $this->controller();
        $controller->sendLink();
        $controller->sendLink();

        $this->assertCount(2, $hashes);
        $this->assertNotSame($hashes[0], $hashes[1]);
    }

    public function testTheLimitIsCountedOverTheLastHourOnly(): void
    {
        $this->post($this->form());
        $this->db->method('fetchAll')->willReturn([$this->employee()]);

        $this->resets->expects($this->once())
            ->method('countSince')
            ->with(3, '2026-12-16T13:00:00Z')
            ->willReturn(0);

        $this->controller()->sendLink();
    }

    public function testTheLinkUsesTheConfiguredSiteAddressWhenThereIsOne(): void
    {
        $this->post($this->form(), 'http', 'adresse-envoyee-par-le-visiteur.test');
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(0);

        $body = '';
        $this->mailer->method('send')->willReturnCallback(static function (string $to, string $subject, string $text) use (&$body): void {
            $body = $text;
        });

        $this->controller(['app' => ['url' => 'https://papeterie.exemple/', 'base_url' => '/']])->sendLink();

        $this->assertSame(1, preg_match('#https://papeterie\.exemple/reset-password/[0-9a-f]{64}#', $body));
        $this->assertStringNotContainsString('adresse-envoyee-par-le-visiteur', $body, 'l\'adresse du site ne vient pas de la requête quand APP_URL est réglé');
    }

    public function testTheLinkKeepsTheFolderOfTheApplicationWhenItIsNotAtTheRoot(): void
    {
        $this->post($this->form(), 'https', 'serveur.exemple');
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(0);

        $body = '';
        $this->mailer->method('send')->willReturnCallback(static function (string $to, string $subject, string $text) use (&$body): void {
            $body = $text;
        });

        $this->controller(['app' => ['base_url' => '/papeterie/']])->sendLink();

        $this->assertSame(1, preg_match('#https://serveur\.exemple/papeterie/reset-password/[0-9a-f]{64}#', $body));
    }

    // ------------------------------------------------------------------
    // Même réponse dans tous les autres cas
    // ------------------------------------------------------------------

    public function testAnUnknownAddressGetsTheSameAnswerAndNothingIsStoredOrSent(): void
    {
        $this->post($this->form('inconnu@exemple.test'));
        $this->db->method('fetchAll')->willReturn([]);

        $this->resets->expects($this->never())->method('countSince');
        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->sendLink();

        $this->assertSame(PasswordResetController::SENT_MESSAGE, $this->flash->take());
        $this->assertSame(200, $this->response->status());
    }

    public function testTheFourthRequestInTheHourGetsTheSameAnswerButNothingIsStoredOrSent(): void
    {
        $this->post($this->form());
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(PasswordReset::MAX_REQUESTS);

        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->once())->method('redirect')->with('/login');

        $this->controller()->sendLink();

        $this->assertSame(PasswordResetController::SENT_MESSAGE, $this->flash->take());
    }

    public function testTheThirdRequestInTheHourIsStillAccepted(): void
    {
        $this->post($this->form());
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(PasswordReset::MAX_REQUESTS - 1);

        $this->resets->expects($this->once())->method('add');
        $this->mailer->expects($this->once())->method('send');

        $this->controller()->sendLink();
    }

    public function testTheAnswerIsExactlyTheSameWhetherTheAccountExistsOrNot(): void
    {
        $messages = [];
        foreach ([[], [$this->employee()]] as $rows) {
            $this->setUp();
            $this->post($this->form());
            $this->db->method('fetchAll')->willReturn($rows);
            $this->resets->method('countSince')->willReturn(0);
            $this->app->expects($this->once())->method('redirect')->with('/login');

            $this->controller()->sendLink();

            $messages[] = [$this->flash->take(), $this->response->status()];
        }

        $this->assertSame($messages[0], $messages[1]);
    }

    // ------------------------------------------------------------------
    // Erreurs de formulaire
    // ------------------------------------------------------------------

    public function testAnInvalidAddressShowsTheFormAgainWithAMessageAndStatus422(): void
    {
        $this->post($this->form('pas-un-email'));

        $this->db->expects($this->never())->method('fetchAll');
        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/forgot-password', [
                'email' => 'pas-un-email',
                'errors' => ['email' => 'L\'adresse e-mail n\'est pas valide.'],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->sendLink();

        $this->assertSame(422, $this->response->status());
        $this->assertNull($this->flash->take());
    }

    public function testAnEmptyAddressIsRefusedWithStatus422(): void
    {
        $this->post($this->form(''));

        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/forgot-password', $this->callback(static function (array $page): bool {
                return $page['errors'] === ['email' => 'L\'adresse e-mail est obligatoire.'];
            }));

        $this->controller()->sendLink();

        $this->assertSame(422, $this->response->status());
    }

    public function testWithoutAValidCsrfTokenNothingHappensAndStatusIs403(): void
    {
        $this->post(['csrf_token' => 'faux', 'email' => 'employe@papeterie.test']);

        $this->db->expects($this->never())->method('fetchAll');
        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/forgot-password', $this->callback(static function (array $page): bool {
                return $page['errors'] === ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'];
            }));

        $this->controller()->sendLink();

        $this->assertSame(403, $this->response->status());
    }

    public function testAMissingCsrfTokenIsRefusedToo(): void
    {
        $this->post(['email' => 'employe@papeterie.test']);

        $this->resets->expects($this->never())->method('add');
        $this->mailer->expects($this->never())->method('send');

        $this->controller()->sendLink();

        $this->assertSame(403, $this->response->status());
    }

    // ------------------------------------------------------------------
    // Si l'e-mail ne peut pas être écrit
    // ------------------------------------------------------------------

    public function testWhenTheEmailCannotBeWrittenTheErrorIsNotHiddenAndTheRequestIsNotKept(): void
    {
        $this->post($this->form());
        $this->db->method('fetchAll')->willReturn([$this->employee()]);
        $this->resets->method('countSince')->willReturn(0);
        $this->mailer->method('send')->willThrowException(new RuntimeException('Impossible d\'écrire'));

        $this->app->expects($this->never())->method('redirect');

        $this->expectException(RuntimeException::class);

        // La demande et l'e-mail sont dans la même transaction : l'exception remonte, donc la vraie base annule la demande.
        $this->controller()->sendLink();
    }

    // ------------------------------------------------------------------
    // Page du nouveau mot de passe (lien reçu par e-mail)
    // ------------------------------------------------------------------

    private const TOKEN = 'abcdef0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

    /**
     * La ligne que rendrait findByToken() pour un lien de ce compte.
     *
     * @return array<string, mixed>
     */
    private function linkRow(string $expiresAt = '2026-12-16T14:30:00Z', ?string $usedAt = null): array
    {
        return ['id' => 7, 'user_id' => 3, 'token_hash' => 'x', 'expires_at' => $expiresAt, 'used_at' => $usedAt, 'created_at' => '2026-12-16T13:30:00Z'];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function postReset(array $data): void
    {
        $request = new Request([
            'url' => '/reset-password/' . self::TOKEN,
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
    private function newPasswordForm(string $password = 'NouveauMdp2026', ?string $confirmation = null): array
    {
        return [
            'csrf_token' => $this->csrf->token(),
            'password' => $password,
            'password_confirmation' => $confirmation ?? $password,
        ];
    }

    private function assertTokenPageIsProtected(): void
    {
        $headers = $this->response->headers();
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null, 'la page ne doit pas être gardée par le navigateur');
        $this->assertSame('no-referrer', $headers['Referrer-Policy'] ?? null, 'l\'adresse (qui contient le jeton) ne doit pas partir vers un autre site');
    }

    public function testShowResetRendersTheFormWhenTheLinkIsUsable(): void
    {
        $this->resets->expects($this->once())->method('findByToken')->with(self::TOKEN)->willReturn($this->linkRow());
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-password', [
                'token' => self::TOKEN,
                'errors' => [],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->showReset(self::TOKEN);

        $this->assertSame(200, $this->response->status());
        $this->assertTokenPageIsProtected();
    }

    /**
     * @return array<string, array{array<string, mixed>|null, string}>
     */
    public function unusableLinkProvider(): array
    {
        return [
            'inconnu' => [null, 'Ce lien n\'est pas valide. Vérifiez que l\'adresse est copiée en entier, ou demandez un nouveau lien.'],
            'expiré' => [['id' => 7, 'user_id' => 3, 'expires_at' => '2026-12-16T13:59:59Z', 'used_at' => null], 'Ce lien a expiré. Un lien n\'est valable que 1 heure.'],
            'expiré à la seconde exacte' => [['id' => 7, 'user_id' => 3, 'expires_at' => '2026-12-16T14:00:00Z', 'used_at' => null], 'Ce lien a expiré. Un lien n\'est valable que 1 heure.'],
            'déjà utilisé' => [['id' => 7, 'user_id' => 3, 'expires_at' => '2026-12-16T14:30:00Z', 'used_at' => '2026-12-16T13:45:00Z'], 'Ce lien n\'est plus valable : il a déjà servi, ou votre mot de passe a été changé depuis. Un lien ne sert qu\'une seule fois.'],
        ];
    }

    /**
     * @dataProvider unusableLinkProvider
     *
     * @param array<string, mixed>|null $row
     */
    public function testShowResetRefusesALinkThatCannotBeUsedWithStatus410(?array $row, string $message): void
    {
        $this->resets->method('findByToken')->willReturn($row);
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-link-invalid', ['message' => $message]);

        $this->controller()->showReset(self::TOKEN);

        $this->assertSame(410, $this->response->status());
        $this->assertTokenPageIsProtected();
    }

    public function testShowResetSendsALoggedInPersonBackToTheApplication(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');

        $this->resets->expects($this->never())->method('findByToken');
        $this->app->expects($this->never())->method('render');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->showReset(self::TOKEN);
    }

    // ------------------------------------------------------------------
    // Enregistrement du nouveau mot de passe
    // ------------------------------------------------------------------

    public function testSaveNewPasswordHashesThePasswordConsumesTheLinkAndCancelsTheOthers(): void
    {
        $this->postReset($this->newPasswordForm('NouveauMdp2026'));
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'email' => 'employe@papeterie.test']]);

        $calls = [];
        $this->resets->expects($this->once())
            ->method('consume')
            ->with(7, '2026-12-16T14:00:00Z')
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'consume';

                return 1;
            });
        $table = $where = '';
        $data = $params = [];
        $this->db->expects($this->once())
            ->method('update')
            ->willReturnCallback(static function (string $t, array $d, string $w, array $p) use (&$calls, &$table, &$data, &$where, &$params): int {
                $calls[] = 'update';
                $table = $t;
                $data = $d;
                $where = $w;
                $params = $p;

                return 1;
            });
        $this->resets->expects($this->once())
            ->method('invalidateUnusedOf')
            ->with(3, '2026-12-16T14:00:00Z')
            ->willReturnCallback(static function () use (&$calls): int {
                $calls[] = 'invalidate';

                return 2;
            });
        $this->app->expects($this->once())->method('redirect')->with('/login');
        $this->app->expects($this->never())->method('render');

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(['consume', 'update', 'invalidate'], $calls, 'le lien est consommé en premier : sans lui, rien n\'est écrit');
        $this->assertSame('users', $table);
        $this->assertSame('id = ?', $where);
        $this->assertSame([3], $params);
        $this->assertSame(['password_hash'], array_keys($data));
        $this->assertNotSame('NouveauMdp2026', $data['password_hash'], 'le mot de passe n\'est jamais écrit en clair');
        $this->assertTrue(password_verify('NouveauMdp2026', (string) $data['password_hash']));
        $this->assertSame(PasswordResetController::CHANGED_MESSAGE, $this->flash->take());
        $this->assertNull($this->auth->user(), 'la personne n\'est pas connectée automatiquement');
    }

    public function testSaveNewPasswordWithALinkThatWasConsumedInTheMeantimeWritesNothing(): void
    {
        $this->postReset($this->newPasswordForm());
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'email' => 'employe@papeterie.test']]);
        // Un autre envoi du formulaire a été plus rapide : la base répond 0.
        $this->resets->method('consume')->willReturn(0);

        $this->db->expects($this->never())->method('update');
        $this->resets->expects($this->never())->method('invalidateUnusedOf');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-link-invalid', $this->callback(static function (array $page): bool {
                return strpos($page['message'], 'il a déjà servi') !== false;
            }));

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(410, $this->response->status());
        $this->assertNull($this->flash->take());
    }

    /**
     * @dataProvider unusableLinkProvider
     *
     * @param array<string, mixed>|null $row
     */
    public function testSaveNewPasswordRefusesALinkThatCannotBeUsedAndWritesNothing(?array $row, string $message): void
    {
        $this->postReset($this->newPasswordForm());
        $this->resets->method('findByToken')->willReturn($row);

        $this->db->expects($this->never())->method('update');
        $this->resets->expects($this->never())->method('consume');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-link-invalid', ['message' => $message]);

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(410, $this->response->status());
    }

    public function testSaveNewPasswordWhenTheAccountNoLongerExistsShowsTheUnknownLinkPage(): void
    {
        $this->postReset($this->newPasswordForm());
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([]);

        $this->db->expects($this->never())->method('update');
        $this->resets->expects($this->never())->method('consume');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-link-invalid', $this->callback(static function (array $page): bool {
                return strpos($page['message'], 'n\'est pas valide') !== false;
            }));

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(410, $this->response->status());
    }

    public function testSaveNewPasswordWithoutAValidCsrfTokenShowsTheFormWithStatus403AndKeepsTheLink(): void
    {
        $this->postReset(['csrf_token' => 'faux', 'password' => 'NouveauMdp2026', 'password_confirmation' => 'NouveauMdp2026']);
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'email' => 'employe@papeterie.test']]);

        $this->resets->expects($this->never())->method('consume');
        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-password', [
                'token' => self::TOKEN,
                'errors' => ['form' => 'Le formulaire a expiré. Veuillez le renvoyer.'],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(403, $this->response->status());
        $this->assertTokenPageIsProtected();
    }

    public function testSaveNewPasswordWithABadPasswordShowsTheMessagesWithStatus422AndKeepsTheLink(): void
    {
        $this->postReset($this->newPasswordForm('court'));
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'email' => 'employe@papeterie.test']]);

        $this->resets->expects($this->never())->method('consume');
        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->never())->method('redirect');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-password', [
                'token' => self::TOKEN,
                'errors' => ['password' => 'Le mot de passe doit contenir au moins 8 caractères.'],
                'csrf_token' => $this->csrf->token(),
            ]);

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(422, $this->response->status());
    }

    public function testSaveNewPasswordRefusesAPasswordIdenticalToTheEmailOfTheAccount(): void
    {
        $this->postReset($this->newPasswordForm('employe@papeterie.test'));
        $this->resets->method('findByToken')->willReturn($this->linkRow());
        $this->db->method('fetchAll')->willReturn([['id' => 3, 'email' => 'employe@papeterie.test']]);

        $this->resets->expects($this->never())->method('consume');
        $this->app->expects($this->once())
            ->method('render')
            ->with('auth/reset-password', $this->callback(static function (array $page): bool {
                return array_keys($page['errors']) === ['password'];
            }));

        $this->controller()->saveNewPassword(self::TOKEN);

        $this->assertSame(422, $this->response->status());
    }

    public function testSaveNewPasswordSendsALoggedInPersonBackWithoutTouchingAnything(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->postReset($this->newPasswordForm());

        $this->resets->expects($this->never())->method('findByToken');
        $this->resets->expects($this->never())->method('consume');
        $this->db->expects($this->never())->method('update');
        $this->app->expects($this->once())->method('redirect')->with('/customers');

        $this->controller()->saveNewPassword(self::TOKEN);
    }
}
