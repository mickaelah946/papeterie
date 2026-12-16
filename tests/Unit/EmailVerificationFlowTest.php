<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\AuthController;
use App\Controller\EmailVerificationController;
use App\Model\EmailVerification;
use App\Utils\AuditLog;
use App\Utils\Auth;
use App\Utils\Config;
use App\Utils\CsrfGuard;
use App\Utils\EmailVerifier;
use App\Utils\Flash;
use App\Utils\Mailer;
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
 * Vérification de l'adresse e-mail du début à la fin : les vrais contrôleurs, le vrai modèle et une vraie base SQLite en mémoire
 * (database/schema.sql + seed.sql). Seuls l'envoi de l'e-mail et l'affichage sont remplacés : on lit le lien dans le texte de l'e-mail,
 * comme on le ferait dans app/log/mail.log.
 */
class EmailVerificationFlowTest extends TestCase
{
    private const START = 1797429600; // 2026-12-16T14:00:00Z

    /** @var SimplePdo */
    private $db;

    /** @var Engine&MockObject */
    private $app;

    /** @var Response */
    private $response;

    /** @var ArraySession */
    private $session;

    /** @var Auth */
    private $auth;

    /** @var Flash */
    private $flash;

    /** @var CsrfGuard */
    private $csrf;

    /** @var Mailer&MockObject */
    private $mailer;

    /** @var Request */
    private $request;

    /** @var int L'heure de la « machine » : les tests la font avancer. */
    private $now = self::START;

    /** @var array<int, array{to: string, body: string}> */
    private $emails = [];

    /** @var array<int, array{string, array<string, mixed>}> Les pages affichées : [nom, données]. */
    private $pages = [];

    /** @var callable|null Appelé juste après la lecture du lien (pour simuler un envoi concurrent). */
    private $afterFind;

    /** @var callable|null Appelé juste avant que le lien soit marqué « utilisé », dans la transaction (pour simuler un changement concurrent du compte). */
    private $beforeConsume;

    /** @var string */
    private $redirected = '';

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec($this->read('database/schema.sql'));
        $this->db->exec($this->read('database/seed.sql'));
        // Le compte n° 3 n'a pas encore vérifié son adresse.
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [3]);

        $this->session = new ArraySession();
        $this->auth = new Auth($this->session);
        $this->flash = new Flash($this->session);
        $this->csrf = new CsrfGuard($this->session);
        $this->response = new Response();
        $this->request = $this->makeRequest('GET', []);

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
            $this->emails[] = ['to' => $to, 'body' => $body];
        });
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function makeRequest(string $method, array $data): Request
    {
        return new Request([
            'url' => '/', 'base' => '/', 'method' => $method, 'type' => '', 'scheme' => 'http', 'host' => 'localhost:8001',
            'query' => new Collection(), 'data' => new Collection($data),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function submit(array $data): void
    {
        $this->request = $this->makeRequest('POST', $data);
        $this->pages = [];
        $this->redirected = '';
    }

    private function verifier(): EmailVerifier
    {
        $test = $this;

        return new class ($this->app, $this->db, new Config([]), $this->mailer, $test) extends EmailVerifier {
            /** @var EmailVerificationFlowTest */
            private $test;

            public function __construct(Engine $app, SimplePdo $db, Config $config, Mailer $mailer, EmailVerificationFlowTest $test)
            {
                parent::__construct($app, $db, $config, $mailer);
                $this->test = $test;
            }

            protected function now(): int
            {
                return $this->test->now();
            }
        };
    }

    private function controller(): EmailVerificationController
    {
        $test = $this;

        return new class ($this->app, $this->db, $this->auth, $this->flash, $this->csrf, $this->verifier(), $test) extends EmailVerificationController {
            /** @var EmailVerificationFlowTest */
            private $test;

            public function __construct(Engine $app, SimplePdo $db, Auth $auth, Flash $flash, CsrfGuard $csrf, EmailVerifier $verifier, EmailVerificationFlowTest $test)
            {
                parent::__construct($app, $db, $auth, $flash, $csrf, $verifier);
                $this->test = $test;
            }

            protected function now(): int
            {
                return $this->test->now();
            }

            protected function verifications(SimplePdo $db): EmailVerification
            {
                return new class ($db, $this->test) extends EmailVerification {
                    /** @var EmailVerificationFlowTest */
                    private $test;

                    public function __construct(SimplePdo $db, EmailVerificationFlowTest $test)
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

                    public function consume(int $id, string $now): int
                    {
                        $this->test->beforeConsume();

                        return parent::consume($id, $now);
                    }
                };
            }
        };
    }

    /** Appelé par les doubles de test : l'heure de la « machine ». */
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
     * Appelé par le modèle de test, juste avant que le lien soit consommé (dans la transaction).
     */
    public function beforeConsume(): void
    {
        if ($this->beforeConsume !== null) {
            ($this->beforeConsume)();
        }
    }

    /**
     * Envoie un lien pour le compte n° 3 et rend le jeton lu dans l'e-mail. La ligne est datée à l'heure fictive du test.
     */
    private function sendLinkTo(int $userId = 3, string $email = 'employe@papeterie.test', ?string $currentEmail = null): string
    {
        $before = count($this->emails);
        $this->assertTrue($this->verifier()->sendLink($userId, 'Compte Test', $email, $currentEmail));
        $this->db->update('email_verifications', ['created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)], 'id = (SELECT MAX(id) FROM email_verifications)');

        $this->assertCount($before + 1, $this->emails, 'un e-mail doit partir');
        $this->assertSame(1, preg_match('#/verify-email/([0-9a-f]{64})#', $this->emails[$before]['body'], $found));

        return (string) ($found[1] ?? '');
    }

    private function confirmWith(string $token, ?string $csrfToken = null): void
    {
        $this->submit(['csrf_token' => $csrfToken ?? $this->csrf->token()]);
        $this->controller()->confirm($token);
    }

    private function verifiedAt(int $userId = 3): ?string
    {
        $value = $this->db->fetchField('SELECT email_verified_at FROM users WHERE id = ?', [$userId]);

        return $value === null ? null : (string) $value;
    }

    private function emailOf(int $userId): string
    {
        return (string) $this->db->fetchField('SELECT email FROM users WHERE id = ?', [$userId]);
    }

    private function usedCount(): int
    {
        return (int) $this->db->fetchField('SELECT COUNT(*) FROM email_verifications WHERE used_at IS NOT NULL');
    }

    private function lastPage(): string
    {
        $this->assertNotEmpty($this->pages, 'aucune page affichée');

        return $this->pages[count($this->pages) - 1][0];
    }

    /**
     * @return array<string, mixed>
     */
    private function lastData(): array
    {
        $this->assertNotEmpty($this->pages, 'aucune page affichée');

        return $this->pages[count($this->pages) - 1][1];
    }

    private function lastInvalidMessage(): string
    {
        $this->assertSame('auth/verify-link-invalid', $this->lastPage());

        return (string) $this->lastData()['message'];
    }

    // ------------------------------------------------------------------
    // Le parcours normal
    // ------------------------------------------------------------------

    public function testRegistrationCreatesAnUnverifiedAccountAndSendsTheLinkThenTheLinkVerifiesIt(): void
    {
        $auth = new AuthController($this->app, $this->db, $this->auth, $this->flash, $this->csrf, new AuditLog($this->db), $this->verifier());
        $this->submit([
            'csrf_token' => $this->csrf->token(),
            'name' => 'Marie Rakoto',
            'email' => 'Marie@Exemple.mg',
            'password' => 'motdepasse1',
            'password_confirmation' => 'motdepasse1',
        ]);

        $auth->register();

        $this->assertSame('/customers', $this->redirected);
        $userId = (int) $this->db->fetchField("SELECT id FROM users WHERE email = 'marie@exemple.mg'");
        $this->assertNull($this->verifiedAt($userId), 'un compte créé par l\'inscription n\'est pas vérifié');
        $this->assertCount(1, $this->emails);
        $this->assertSame('marie@exemple.mg', $this->emails[0]['to']);
        $this->assertSame(1, preg_match('#/verify-email/([0-9a-f]{64})#', $this->emails[0]['body'], $found));
        $token = (string) ($found[1] ?? '');
        $this->assertStringContainsString('Un e-mail vient de vous être envoyé', (string) $this->flash->take());

        // La personne est connectée (elle peut se servir de l'application) : on ouvre le lien, puis on confirme.
        $this->pages = [];
        $this->controller()->showConfirm($token);
        $this->assertSame('auth/verify-email-confirm', $this->lastPage());
        $this->assertSame('marie@exemple.mg', $this->lastData()['email']);
        $this->assertNull($this->verifiedAt($userId), 'ouvrir le lien ne change rien');

        $this->confirmWith($token);

        $this->assertSame('2026-12-16T14:00:00Z', $this->verifiedAt($userId));
        $this->assertSame('/customers', $this->redirected);
        $this->assertSame(EmailVerificationController::VERIFIED_MESSAGE, $this->flash->take());
    }

    public function testOpeningTheLinkIsHarmlessOnlyTheConfirmationButtonWrites(): void
    {
        $token = $this->sendLinkTo();

        $this->pages = [];
        $this->controller()->showConfirm($token);
        $this->controller()->showConfirm($token);

        $this->assertSame('auth/verify-email-confirm', $this->lastPage());
        $this->assertNull($this->verifiedAt());
        $this->assertSame(0, $this->usedCount(), 'un logiciel qui ouvre le lien à l\'avance ne le consomme pas');
    }

    public function testAVisitorWhoIsNotLoggedInIsSentToTheLoginAfterTheConfirmation(): void
    {
        $token = $this->sendLinkTo();

        $this->confirmWith($token);

        $this->assertSame('2026-12-16T14:00:00Z', $this->verifiedAt());
        $this->assertSame('/login', $this->redirected);
    }

    public function testTheOtherAccountsAreNotTouched(): void
    {
        $this->db->update('users', ['email_verified_at' => null], 'id = ?', [2]);
        $token = $this->sendLinkTo();

        $this->confirmWith($token);

        $this->assertNotNull($this->verifiedAt(3));
        $this->assertNull($this->verifiedAt(2));
        $this->assertSame('2026-12-01T08:00:00Z', $this->verifiedAt(1));
    }

    public function testTheSameLinkCannotBeUsedTwice(): void
    {
        $token = $this->sendLinkTo();
        $this->confirmWith($token);
        $firstDate = $this->verifiedAt();

        $this->now = self::START + 60;
        $this->confirmWith($token);

        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage());
        $this->assertSame(410, $this->response->status());
        $this->assertSame($firstDate, $this->verifiedAt(), 'la date de vérification ne change pas');
    }

    public function testUsingALinkCancelsTheOtherLinksOfTheSameAccountOnly(): void
    {
        $first = $this->sendLinkTo();
        $second = $this->sendLinkTo();
        $other = $this->sendLinkTo(2, 'gestion@papeterie.test');

        $this->confirmWith($first);

        $this->pages = [];
        $this->controller()->showConfirm($second);
        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage());

        $this->pages = [];
        $this->controller()->showConfirm($other);
        $this->assertSame('auth/verify-email-confirm', $this->lastPage(), 'le lien d\'un autre compte reste utilisable');
    }

    // ------------------------------------------------------------------
    // Durée de vie : 24 heures
    // ------------------------------------------------------------------

    public function testTheLinkStillWorksAfterMoreThanOneHourBecauseItLastsADay(): void
    {
        $token = $this->sendLinkTo();
        $this->now = self::START + 7200;

        $this->confirmWith($token);

        $this->assertNotNull($this->verifiedAt());
    }

    public function testTheLinkWorksUntilTheLastSecondOfTheDay(): void
    {
        $token = $this->sendLinkTo();
        $this->now = self::START + 86399;

        $this->pages = [];
        $this->controller()->showConfirm($token);

        $this->assertSame('auth/verify-email-confirm', $this->lastPage());
    }

    public function testTheLinkStopsWorkingExactly24HoursAfterTheRequest(): void
    {
        $token = $this->sendLinkTo();
        $this->now = self::START + 86400;

        $this->pages = [];
        $this->controller()->showConfirm($token);
        $this->assertStringContainsString('Ce lien a expiré', $this->lastInvalidMessage());
        $this->assertSame(410, $this->response->status());

        $this->confirmWith($token);
        $this->assertStringContainsString('Ce lien a expiré', $this->lastInvalidMessage());
        $this->assertNull($this->verifiedAt());
        $this->assertSame(0, $this->usedCount());
    }

    // ------------------------------------------------------------------
    // Liens faux
    // ------------------------------------------------------------------

    public function testAMadeUpLinkChangesNothing(): void
    {
        $this->sendLinkTo();

        foreach ([str_repeat('a', 64), 'abc', '', str_repeat('A', 64)] as $token) {
            $this->confirmWith($token);

            $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
            $this->assertNull($this->verifiedAt());
        }
    }

    public function testTheHashStoredInTheDatabaseIsNotAWorkingLink(): void
    {
        $this->sendLinkTo();
        $hash = (string) $this->db->fetchField('SELECT token_hash FROM email_verifications');

        $this->confirmWith($hash);

        $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
        $this->assertNull($this->verifiedAt());
    }

    public function testWithoutAValidCsrfTokenNothingIsWrittenAndTheLinkStaysUsable(): void
    {
        $token = $this->sendLinkTo();

        $this->confirmWith($token, 'faux');

        $this->assertSame('auth/verify-email-confirm', $this->lastPage());
        $this->assertSame(403, $this->response->status());
        $this->assertNull($this->verifiedAt());
        $this->assertSame(0, $this->usedCount());

        $this->confirmWith($token);
        $this->assertNotNull($this->verifiedAt());
    }

    // ------------------------------------------------------------------
    // Adresse changée entre-temps, deux envois en même temps, panne
    // ------------------------------------------------------------------

    public function testALinkForAnAccountThatDoesNotExistAnymoreIsRefused(): void
    {
        $token = $this->sendLinkTo();
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $this->db->update('email_verifications', ['user_id' => 999], 'id = (SELECT MAX(id) FROM email_verifications)');

        $this->confirmWith($token);

        $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
        $this->assertSame(0, $this->usedCount());
    }

    // ------------------------------------------------------------------
    // Changement d'adresse : la nouvelle adresse est vérifiée avant de remplacer l'ancienne
    // ------------------------------------------------------------------

    public function testOpeningTheLinkOfANewAddressChangesNothingAndTellsWhichAccountItIs(): void
    {
        $token = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $this->pages = [];
        $this->controller()->showConfirm($token);

        $this->assertSame('auth/verify-email-confirm', $this->lastPage());
        $data = $this->lastData();
        $this->assertTrue($data['change']);
        $this->assertSame('nouvelle@exemple.mg', $data['email']);
        $this->assertSame('employe@papeterie.test', $data['account_email'], 'la page dit quelle adresse le compte utilise aujourd\'hui');
        $this->assertSame('Employe Test', $data['account_name'], 'et à quel compte la nouvelle adresse serait liée');
        $this->assertSame('employe@papeterie.test', $this->emailOf(3));
        $this->assertSame(0, $this->usedCount());
    }

    public function testTheOldAddressIsKeptUntilTheNewOneIsConfirmed(): void
    {
        $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $this->assertSame('employe@papeterie.test', $this->emailOf(3));
        $this->assertNull($this->verifiedAt(3));
        $this->assertSame('nouvelle@exemple.mg', $this->verifier()->pendingAddress(3, 'employe@papeterie.test'));
    }

    public function testConfirmingTheNewAddressReplacesTheOldOneAndVerifiesIt(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->assertSame('2026-12-01T08:05:00Z', $this->verifiedAt(2), 'avant : l\'ancienne adresse est vérifiée depuis le 1er décembre');
        $old = $this->sendLinkTo(2, 'gestion@papeterie.test');
        $token = $this->sendLinkTo(2, 'nouvelle@exemple.mg', 'gestion@papeterie.test');

        $this->confirmWith($token);

        $this->assertSame('nouvelle@exemple.mg', $this->emailOf(2));
        $this->assertSame('2026-12-16T14:00:00Z', $this->verifiedAt(2), 'la nouvelle adresse est vérifiée maintenant');
        $this->assertSame('/customers', $this->redirected);
        $this->assertNull($this->verifier()->pendingAddress(2, 'nouvelle@exemple.mg'));

        // Le lien de l'ancienne adresse est annulé avec le changement.
        $this->confirmWith($old);
        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage());
        $this->assertSame('nouvelle@exemple.mg', $this->emailOf(2));
    }

    public function testConfirmingTheNewAddressVerifiesAnAccountThatWasNotVerified(): void
    {
        $token = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $this->confirmWith($token);

        $this->assertSame('nouvelle@exemple.mg', $this->emailOf(3));
        $this->assertNotNull($this->verifiedAt(3));
        $this->assertSame(0, (int) $this->db->fetchField("SELECT COUNT(*) FROM users WHERE email = 'employe@papeterie.test'"), 'l\'ancienne adresse est libre');
    }

    public function testTheOldAddressStaysWhenTheLinkOfTheNewOneExpires(): void
    {
        $token = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');
        $this->now = self::START + 86400;

        $this->confirmWith($token);

        $this->assertStringContainsString('Ce lien a expiré', $this->lastInvalidMessage());
        $this->assertSame('employe@papeterie.test', $this->emailOf(3));
        $this->assertNull($this->verifier()->pendingAddress(3, 'employe@papeterie.test'), 'une demande expirée n\'est plus « en attente »');
    }

    public function testAnotherAccountCannotKeepAnAddressThatWasTakenInTheMeantime(): void
    {
        $token = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');
        // Entre la demande et la confirmation, une autre personne s'inscrit avec cette adresse.
        $this->db->update('users', ['email' => 'nouvelle@exemple.mg'], 'id = ?', [2]);

        $this->confirmWith($token);

        $this->assertSame(409, $this->response->status());
        $this->assertSame('auth/verify-link-invalid', $this->lastPage());
        $this->assertSame(EmailVerificationController::TAKEN_MESSAGE, $this->lastData()['message']);
        $this->assertSame('employe@papeterie.test', $this->emailOf(3), 'l\'adresse du compte ne change pas');
        $this->assertSame('nouvelle@exemple.mg', $this->emailOf(2), 'et l\'autre compte garde la sienne');
        $this->assertNull($this->verifiedAt(3));
        $this->assertSame(0, $this->usedCount(), 'tout est annulé : le lien n\'est pas consommé');
    }

    public function testWhenTheAccountAddressChangesDuringTheConfirmationNothingIsWritten(): void
    {
        $token = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');
        // Entre la lecture du compte et l'écriture, l'adresse du compte change (un autre changement d'adresse vient d'être confirmé).
        $this->beforeConsume = function (): void {
            $this->beforeConsume = null;
            $this->db->update('users', ['email' => 'autre@papeterie.test'], 'id = ?', [3]);
        };

        $this->confirmWith($token);

        $this->assertStringContainsString('n\'est pas valide', $this->lastInvalidMessage());
        $this->assertSame(410, $this->response->status());
        $this->assertNotSame('nouvelle@exemple.mg', $this->emailOf(3), 'la nouvelle adresse n\'est pas écrite sur un compte qui a changé');
        $this->assertNull($this->verifiedAt(3));
        $this->assertSame(0, $this->usedCount(), 'tout est annulé : le lien n\'est pas consommé');
    }

    public function testConfirmingTheOldAddressDoesNotCancelAPendingChange(): void
    {
        $old = $this->sendLinkTo(3, 'employe@papeterie.test');
        $newer = $this->sendLinkTo(3, 'employe@papeterie.test');
        $change = $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $this->confirmWith($old);

        $this->assertNotNull($this->verifiedAt(3));
        $this->assertSame('employe@papeterie.test', $this->emailOf(3));
        $this->pages = [];
        $this->controller()->showConfirm($newer);
        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage(), 'les doublons de la même adresse sont annulés');
        $this->pages = [];
        $this->controller()->showConfirm($change);
        $this->assertSame('auth/verify-email-confirm', $this->lastPage(), 'le changement d\'adresse en attente reste possible');
        $this->assertSame('nouvelle@exemple.mg', $this->verifier()->pendingAddress(3, 'employe@papeterie.test'));
    }

    public function testTheLatestPendingAddressWinsAndConfirmingItCancelsTheOtherRequests(): void
    {
        $first = $this->sendLinkTo(3, 'premiere@exemple.mg', 'employe@papeterie.test');
        $second = $this->sendLinkTo(3, 'seconde@exemple.mg', 'employe@papeterie.test');
        $this->assertSame('seconde@exemple.mg', $this->verifier()->pendingAddress(3, 'employe@papeterie.test'));

        $this->confirmWith($second);

        $this->assertSame('seconde@exemple.mg', $this->emailOf(3));
        $this->confirmWith($first);
        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage());
        $this->assertSame('seconde@exemple.mg', $this->emailOf(3));
    }

    public function testTheStatusPageShowsThePendingAddress(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->sendLinkTo(3, 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $this->controller()->showStatus();

        $this->assertSame('nouvelle@exemple.mg', $this->lastData()['pending_email']);
        $this->assertSame('employe@papeterie.test', $this->lastData()['email'], 'l\'adresse du compte reste l\'ancienne');
    }

    public function testAskingForANewLinkWithAPendingChangeSendsItToTheNewAddress(): void
    {
        // Compte déjà vérifié (n° 2) : sans changement en attente, le renvoi est refusé ; avec un changement, le lien repart vers la nouvelle adresse.
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->sendLinkTo(2, 'nouvelle@exemple.mg', 'gestion@papeterie.test');
        $before = count($this->emails);
        $this->submit(['csrf_token' => $this->csrf->token()]);

        $this->controller()->resend();

        $this->assertCount($before + 1, $this->emails);
        $this->assertSame('nouvelle@exemple.mg', $this->emails[$before]['to']);
        $this->assertStringContainsString('gestion@papeterie.test', $this->emails[$before]['body'], 'l\'e-mail cite l\'adresse actuelle du compte');
        $this->assertStringContainsString('nouvelle@exemple.mg', (string) $this->flash->take());
    }

    public function testWhenAnotherSubmissionWinsTheRaceTheSecondOneWritesNothing(): void
    {
        $token = $this->sendLinkTo();

        // Entre la lecture du lien (« utilisable ») et l'écriture, un autre envoi du formulaire passe et le consomme.
        $this->afterFind = function (?array $row): void {
            $this->afterFind = null;
            $this->db->update('email_verifications', ['used_at' => '2026-12-16T14:00:00Z'], 'id = ?', [(int) ($row['id'] ?? 0)]);
            $this->db->update('users', ['email_verified_at' => '2026-12-16T13:59:59Z'], 'id = ?', [3]);
        };

        $this->confirmWith($token);

        $this->assertStringContainsString('déjà servi', $this->lastInvalidMessage());
        $this->assertSame('2026-12-16T13:59:59Z', $this->verifiedAt(), 'le perdant n\'écrase pas la date du gagnant');
        $this->assertSame('', $this->redirected);
    }

    public function testWhenTheWriteFailsTheLinkIsNotConsumed(): void
    {
        $token = $this->sendLinkTo();
        $this->db->exec("CREATE TRIGGER panne BEFORE UPDATE OF email_verified_at ON users BEGIN SELECT RAISE(ABORT, 'panne'); END;");

        try {
            $this->confirmWith($token);
            $this->fail('L\'erreur de la base aurait dû remonter.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('panne', $e->getMessage());
        }

        $this->assertSame(0, $this->usedCount(), 'le lien reste utilisable : la transaction est annulée');
        $this->db->exec('DROP TRIGGER panne');
        $this->confirmWith($token);
        $this->assertNotNull($this->verifiedAt());
    }

    // ------------------------------------------------------------------
    // Page d'état et nouveau lien
    // ------------------------------------------------------------------

    public function testTheStatusPageNeedsALoggedInPerson(): void
    {
        $this->controller()->showStatus();

        $this->assertSame('/login', $this->redirected);
        $this->assertSame([], $this->pages);
    }

    public function testTheStatusPageTellsWhetherTheAddressIsVerified(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->controller()->showStatus();
        $this->assertSame('auth/verify-email', $this->lastPage());
        $this->assertFalse($this->lastData()['verified']);
        $this->assertSame('employe@papeterie.test', $this->lastData()['email']);

        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->controller()->showStatus();
        $this->assertTrue($this->lastData()['verified']);
    }

    public function testAskingForANewLinkSendsAnEmailAndTellsWhereItWent(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->submit(['csrf_token' => $this->csrf->token()]);

        $this->controller()->resend();

        $this->assertCount(1, $this->emails);
        $this->assertSame('employe@papeterie.test', $this->emails[0]['to']);
        $this->assertSame('/verify-email', $this->redirected);
        $this->assertStringContainsString('employe@papeterie.test', (string) $this->flash->take());
    }

    public function testTheNewLinkVerifiesTheAddress(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->submit(['csrf_token' => $this->csrf->token()]);
        $this->controller()->resend();
        $this->assertSame(1, preg_match('#/verify-email/([0-9a-f]{64})#', $this->emails[0]['body'], $found));

        $this->confirmWith((string) ($found[1] ?? ''));

        $this->assertNotNull($this->verifiedAt());
    }

    public function testTheFourthLinkInTheHourIsRefusedWithAClearMessage(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        for ($i = 0; $i < 3; $i++) {
            $this->submit(['csrf_token' => $this->csrf->token()]);
            $this->controller()->resend();
            $this->db->update('email_verifications', ['created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)], 'id = (SELECT MAX(id) FROM email_verifications)');
        }
        $this->assertCount(3, $this->emails);

        $this->submit(['csrf_token' => $this->csrf->token()]);
        $this->controller()->resend();

        $this->assertCount(3, $this->emails, 'aucun quatrième e-mail');
        $this->assertSame(429, $this->response->status());
        $this->assertSame('auth/verify-email', $this->lastPage());
        $this->assertSame(['form' => EmailVerificationController::TOO_MANY_MESSAGE], $this->lastData()['errors']);
    }

    public function testAskingForALinkWhenTheAddressIsAlreadyVerifiedSendsNothing(): void
    {
        $this->auth->login(2, 'Gestionnaire Test', 'gestionnaire');
        $this->submit(['csrf_token' => $this->csrf->token()]);

        $this->controller()->resend();

        $this->assertSame([], $this->emails);
        $this->assertSame('/verify-email', $this->redirected);
        $this->assertSame(EmailVerificationController::ALREADY_VERIFIED_MESSAGE, $this->flash->take());
    }

    public function testAskingForALinkWithoutAValidCsrfTokenSendsNothing(): void
    {
        $this->auth->login(3, 'Employe Test', 'utilisateur');
        $this->submit(['csrf_token' => 'faux']);

        $this->controller()->resend();

        $this->assertSame([], $this->emails);
        $this->assertSame(403, $this->response->status());
        $this->assertSame('auth/verify-email', $this->lastPage());
    }

    public function testAVisitorCannotAskForANewLink(): void
    {
        $this->submit(['csrf_token' => $this->csrf->token()]);

        $this->controller()->resend();

        $this->assertSame([], $this->emails);
        $this->assertSame('/login', $this->redirected);
    }

    // ------------------------------------------------------------------
    // En-têtes des pages qui contiennent le jeton
    // ------------------------------------------------------------------

    public function testThePagesThatContainTheTokenAreNotCachedAndDoNotLeakTheAddress(): void
    {
        $token = $this->sendLinkTo();

        $this->controller()->showConfirm($token);

        $headers = $this->response->headers();
        $this->assertSame('no-store', $headers['Cache-Control'] ?? null);
        $this->assertSame('no-referrer', $headers['Referrer-Policy'] ?? null);
    }
}
