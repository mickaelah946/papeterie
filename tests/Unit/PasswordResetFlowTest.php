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
use PDO;
use PDOException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

/**
 * « Mot de passe oublié » du début à la fin : le vrai contrôleur, le vrai modèle et une vraie base SQLite en mémoire
 * (database/schema.sql + seed.sql). Seuls l'envoi de l'e-mail et l'affichage sont remplacés : on lit le lien dans le texte de l'e-mail,
 * comme on le ferait dans app/log/mail.log.
 */
class PasswordResetFlowTest extends TestCase
{
    private const START = 1797429600; // 2026-12-16T14:00:00Z

    /** @var SimplePdo */
    private $db;

    /** @var Engine&MockObject */
    private $app;

    /** @var Response */
    private $response;

    /** @var Flash */
    private $flash;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Auth */
    private $auth;

    /** @var Mailer&MockObject */
    private $mailer;

    /** @var Request */
    private $request;

    /** @var int L'heure de la « machine » : les tests la font avancer. */
    private $now = self::START;

    /** @var array<int, string> Le texte de chaque e-mail « envoyé ». */
    private $emails = [];

    /** @var array<int, array{string, array<string, mixed>}> Les pages affichées : [nom, données]. */
    private $pages = [];

    /** @var callable|null Appelé quand le contrôleur vient de lire le lien (pour simuler un envoi concurrent). */
    private $afterFind;

    /** @var string */
    private $redirected = '';

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec($this->read('database/schema.sql'));
        $this->db->exec($this->read('database/seed.sql'));
        // Un vrai mot de passe pour le compte n° 3 (le seed met un hash de démonstration).
        $this->db->update('users', ['password_hash' => password_hash('Employe2026!', PASSWORD_DEFAULT)], 'id = ?', [3]);

        $session = new ArraySession();
        $this->auth = new Auth($session);
        $this->flash = new Flash($session);
        $this->csrf = new CsrfGuard($session);
        $this->response = new Response();
        $this->request = new Request([
            'url' => '/', 'base' => '/', 'method' => 'GET', 'type' => '', 'scheme' => 'http', 'host' => 'localhost:8001',
            'query' => new Collection(), 'data' => new Collection(),
        ]);

        $this->app = $this->getMockBuilder(Engine::class)
            ->disableOriginalConstructor()
            ->addMethods(['render', 'request', 'response', 'redirect'])
            ->getMock();
        $this->app->method('response')->willReturnCallback(function (): Response {
            return $this->response;
        });
        $this->app->method('request')->willReturnCallback(function (): Request {
            return $this->request;
        });
        $this->app->method('render')->willReturnCallback(function (string $name, array $data): void {
            $this->pages[] = [$name, $data];
        });
        $this->app->method('redirect')->willReturnCallback(function (string $url): void {
            $this->redirected = $url;
        });

        $this->mailer = $this->createMock(Mailer::class);
        $this->mailer->method('send')->willReturnCallback(function (string $to, string $subject, string $body): void {
            $this->emails[] = $body;
        });
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    private function controller(): PasswordResetController
    {
        $test = $this;

        return new class ($this->app, $this->db, $this->auth, $this->flash, $this->csrf, new Config([]), $this->mailer, $test) extends PasswordResetController {
            /** @var PasswordResetFlowTest */
            private $test;

            public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, Config $config, Mailer $mailer, PasswordResetFlowTest $test)
            {
                parent::__construct($app, $db, $auth, $flash, $csrf, $config, $mailer);
                $this->test = $test;
            }

            protected function now(): int
            {
                return $this->test->now();
            }

            protected function resets(SimplePdo $db): PasswordReset
            {
                return new class ($db, $this->test) extends PasswordReset {
                    /** @var PasswordResetFlowTest */
                    private $test;

                    public function __construct(SimplePdo $db, PasswordResetFlowTest $test)
                    {
                        parent::__construct($db);
                        $this->test = $test;
                    }

                    public function findByToken(string $token): ?array
                    {
                        $row = parent::findByToken($token);
                        $this->test->afterFind($row);

                        return $row;
                    }
                };
            }
        };
    }

    /** Appelé par le contrôleur de test : l'heure de la « machine ». */
    public function now(): int
    {
        return $this->now;
    }

    /**
     * Appelé par le modèle de test, juste après la lecture du lien.
     *
     * @param array<string, mixed>|null $row
     */
    public function afterFind(?array $row): void
    {
        if ($this->afterFind !== null) {
            ($this->afterFind)($row);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function submit(array $data): void
    {
        $this->request = new Request([
            'url' => '/', 'base' => '/', 'method' => 'POST', 'type' => '', 'scheme' => 'http', 'host' => 'localhost:8001',
            'query' => new Collection(), 'data' => new Collection($data),
        ]);
    }

    /**
     * Demande un lien pour cette adresse et rend le jeton lu dans l'e-mail.
     */
    private function requestLink(string $email = 'employe@papeterie.test'): string
    {
        $this->submit(['csrf_token' => $this->csrf->token(), 'email' => $email]);
        $before = count($this->emails);
        $this->controller()->sendLink();

        $this->assertCount($before + 1, $this->emails, 'un e-mail doit partir');
        $this->assertSame(1, preg_match('#/reset-password/([0-9a-f]{64})#', $this->emails[$before], $found));

        return (string) ($found[1] ?? '');
    }

    private function choosePassword(string $token, string $password = 'NouveauMdp2026', ?string $confirmation = null): void
    {
        $this->submit(['csrf_token' => $this->csrf->token(), 'password' => $password, 'password_confirmation' => $confirmation ?? $password]);
        $this->pages = [];
        $this->redirected = '';
        $this->controller()->saveNewPassword($token);
    }

    private function passwordHash(int $userId = 3): string
    {
        return (string) $this->db->fetchField('SELECT password_hash FROM users WHERE id = ?', [$userId]);
    }

    private function lastPage(): string
    {
        $this->assertNotEmpty($this->pages, 'aucune page affichée');
        $page = $this->pages[count($this->pages) - 1];

        return $page[0];
    }

    /**
     * Le message de la dernière page « lien invalide » affichée.
     */
    private function lastInvalidMessage(): string
    {
        $this->assertSame('auth/reset-link-invalid', $this->lastPage());
        $page = $this->pages[count($this->pages) - 1];

        return (string) $page[1]['message'];
    }

    // ------------------------------------------------------------------
    // Le parcours normal
    // ------------------------------------------------------------------

    public function testTheLinkReceivedByEmailOpensTheFormAndTheNewPasswordReplacesTheOldOne(): void
    {
        $token = $this->requestLink();

        $this->pages = [];
        $this->controller()->showReset($token);
        $this->assertSame('auth/reset-password', $this->lastPage());

        $this->choosePassword($token, 'NouveauMdp2026');

        $this->assertSame('/login', $this->redirected);
        $this->assertSame(PasswordResetController::CHANGED_MESSAGE, $this->flash->take());
        $this->assertTrue(password_verify('NouveauMdp2026', $this->passwordHash()));
        $this->assertFalse(password_verify('Employe2026!', $this->passwordHash()), 'l\'ancien mot de passe ne marche plus');
        $this->assertSame(
            '2026-12-16T14:00:00Z',
            (string) $this->db->fetchField('SELECT used_at FROM password_resets WHERE user_id = 3')
        );
    }

    public function testTheOtherAccountsAreNotTouched(): void
    {
        $before = [$this->passwordHash(1), $this->passwordHash(2)];
        $token = $this->requestLink();

        $this->choosePassword($token);

        $this->assertSame($before, [$this->passwordHash(1), $this->passwordHash(2)]);
    }

    public function testTheSameLinkCannotBeUsedTwice(): void
    {
        $token = $this->requestLink();
        $this->choosePassword($token, 'PremierMdp2026');
        $afterFirst = $this->passwordHash();

        $this->choosePassword($token, 'DeuxiemeMdp2026');

        $this->assertStringContainsString('il a déjà servi', $this->lastInvalidMessage());
        $this->assertSame(410, $this->response->status());
        $this->assertSame($afterFirst, $this->passwordHash(), 'le second envoi ne change rien');
        $this->assertTrue(password_verify('PremierMdp2026', $this->passwordHash()));
        $this->assertSame('', $this->redirected);
    }

    public function testOpeningAUsedLinkShowsTheUsedMessage(): void
    {
        $token = $this->requestLink();
        $this->choosePassword($token);

        $this->pages = [];
        $this->controller()->showReset($token);

        $this->assertStringContainsString('il a déjà servi', $this->lastInvalidMessage());
    }

    public function testUsingALinkCancelsTheOtherLinksOfTheSameAccountButNotThoseOfAnotherAccount(): void
    {
        $first = $this->requestLink('employe@papeterie.test');
        $second = $this->requestLink('employe@papeterie.test');
        $other = $this->requestLink('gestion@papeterie.test');

        $this->choosePassword($first);

        $this->pages = [];
        $this->controller()->showReset($second);
        $this->assertStringContainsString('il a déjà servi', $this->lastInvalidMessage(), 'l\'ancien lien du même compte est annulé');

        $this->pages = [];
        $this->controller()->showReset($other);
        $this->assertSame('auth/reset-password', $this->lastPage(), 'le lien d\'un autre compte reste utilisable');
    }

    // ------------------------------------------------------------------
    // Durée de vie
    // ------------------------------------------------------------------

    public function testTheLinkWorksUntilTheLastSecondOfTheFirstHour(): void
    {
        $token = $this->requestLink();
        $this->now = self::START + 3599;

        $this->pages = [];
        $this->controller()->showReset($token);

        $this->assertSame('auth/reset-password', $this->lastPage());
    }

    public function testTheLinkStopsWorkingExactlyOneHourAfterTheRequest(): void
    {
        $token = $this->requestLink();
        $this->now = self::START + 3600;

        $this->pages = [];
        $this->controller()->showReset($token);

        $this->assertStringContainsString('Ce lien a expiré', $this->lastInvalidMessage());
        $this->assertSame(410, $this->response->status());
    }

    public function testAnExpiredLinkCannotChangeThePasswordEvenWithAGoodForm(): void
    {
        $token = $this->requestLink();
        $before = $this->passwordHash();
        $this->now = self::START + 7200;

        $this->choosePassword($token);

        $this->assertStringContainsString('Ce lien a expiré', $this->lastInvalidMessage());
        $this->assertSame($before, $this->passwordHash());
        $this->assertNull($this->db->fetchField('SELECT used_at FROM password_resets WHERE user_id = 3'));
    }

    // ------------------------------------------------------------------
    // Liens faux
    // ------------------------------------------------------------------

    public function testAMadeUpLinkChangesNothing(): void
    {
        $this->requestLink();
        $before = $this->passwordHash();

        foreach ([SecureToken::generate(), 'abc', str_repeat('a', 64), ''] as $token) {
            $this->choosePassword($token);

            $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
            $this->assertSame($before, $this->passwordHash());
        }
    }

    public function testTheHashStoredInTheDatabaseIsNotAWorkingLink(): void
    {
        $this->requestLink();
        $hash = (string) $this->db->fetchField('SELECT token_hash FROM password_resets WHERE user_id = 3');
        $before = $this->passwordHash();

        $this->choosePassword($hash);

        $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
        $this->assertSame($before, $this->passwordHash());
    }

    // ------------------------------------------------------------------
    // Erreurs du formulaire : le lien reste utilisable
    // ------------------------------------------------------------------

    public function testAFormMistakeKeepsTheLinkUsableForTheNextTry(): void
    {
        $token = $this->requestLink();
        $before = $this->passwordHash();

        $this->choosePassword($token, 'court');
        $this->assertSame('auth/reset-password', $this->lastPage());
        $this->assertSame(422, $this->response->status());

        $this->choosePassword($token, 'NouveauMdp2026', 'AutreMdp2026');
        $this->assertSame('auth/reset-password', $this->lastPage());
        $this->assertSame($before, $this->passwordHash());
        $this->assertNull($this->db->fetchField('SELECT used_at FROM password_resets WHERE user_id = 3'));

        $this->choosePassword($token, 'NouveauMdp2026');
        $this->assertSame('/login', $this->redirected);
        $this->assertTrue(password_verify('NouveauMdp2026', $this->passwordHash()));
    }

    // ------------------------------------------------------------------
    // Deux envois en même temps, et panne au milieu
    // ------------------------------------------------------------------

    public function testWhenAnotherSubmissionWinsTheRaceTheSecondOneWritesNothing(): void
    {
        $token = $this->requestLink();
        $before = $this->passwordHash();

        // Entre le moment où ce contrôleur lit le lien (« utilisable ») et celui où il écrit, un autre envoi du formulaire
        // passe, consomme le lien et change le mot de passe.
        $this->afterFind = function (?array $row): void {
            $this->afterFind = null;
            $this->db->update('password_resets', ['used_at' => '2026-12-16T14:00:00Z'], 'id = ?', [(int) ($row['id'] ?? 0)]);
            $this->db->update('users', ['password_hash' => 'hash-du-gagnant'], 'id = ?', [3]);
        };

        $this->choosePassword($token, 'PerdantMdp2026');

        $this->assertStringContainsString('il a déjà servi', $this->lastInvalidMessage());
        $this->assertSame('hash-du-gagnant', $this->passwordHash(), 'le perdant n\'écrase pas le mot de passe du gagnant');
        $this->assertNotSame($before, $this->passwordHash());
        $this->assertSame('', $this->redirected);
    }

    public function testWhenTheNewPasswordCannotBeWrittenTheLinkIsNotConsumed(): void
    {
        $token = $this->requestLink();
        $before = $this->passwordHash();
        // Panne simulée : la base refuse toute modification des mots de passe.
        $this->db->exec("CREATE TRIGGER panne BEFORE UPDATE OF password_hash ON users BEGIN SELECT RAISE(ABORT, 'panne'); END;");

        try {
            $this->choosePassword($token);
            $this->fail('L\'erreur de la base aurait dû remonter.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('panne', $e->getMessage());
        }

        $this->assertSame($before, $this->passwordHash());
        $this->assertNull($this->db->fetchField('SELECT used_at FROM password_resets WHERE user_id = 3'), 'le lien reste utilisable : la transaction est annulée');
        $this->assertSame('', $this->redirected);

        // La panne est réparée : le même lien marche.
        $this->db->exec('DROP TRIGGER panne');
        $this->choosePassword($token);
        $this->assertSame('/login', $this->redirected);
    }
}
