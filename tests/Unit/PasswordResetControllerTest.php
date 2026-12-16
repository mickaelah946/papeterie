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
 * « Mot de passe oublié », première partie : la demande du lien.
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
            ->onlyMethods(['fetchAll', 'transaction'])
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
}
