<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Config;
use App\Utils\EmailVerifier;
use App\Utils\Mailer;
use App\Utils\SecureToken;
use flight\database\SimplePdo;
use flight\Engine;
use flight\net\Request;
use flight\util\Collection;
use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * L'envoi d'un lien de vérification : vraie base SQLite en mémoire, e-mail et heure remplacés.
 */
class EmailVerifierTest extends TestCase
{
    public const START = 1797429600; // 2026-12-16T14:00:00Z

    /** @var SimplePdo */
    private $db;

    /** @var Engine&MockObject */
    private $app;

    /** @var Mailer&MockObject */
    private $mailer;

    /** @var array<int, array{to: string, subject: string, body: string}> */
    private $sent = [];

    /** @var int */
    private $now = self::START;

    protected function setUp(): void
    {
        $this->db = new SimplePdo('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec($this->read('database/schema.sql'));
        $this->db->exec($this->read('database/seed.sql'));

        $this->app = $this->getMockBuilder(Engine::class)->disableOriginalConstructor()->addMethods(['request'])->getMock();
        $this->app->method('request')->willReturn(new Request([
            'url' => '/', 'base' => '/', 'method' => 'POST', 'type' => '', 'scheme' => 'http', 'host' => 'localhost:8001',
            'query' => new Collection(), 'data' => new Collection(),
        ]));

        $this->mailer = $this->createMock(Mailer::class);
        $this->mailer->method('send')->willReturnCallback(function (string $to, string $subject, string $body): void {
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
        });
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        $this->assertIsString($content, $relativePath . ' est introuvable');

        return $content;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function verifier(array $config = []): EmailVerifier
    {
        $test = $this;

        return new class ($this->app, $this->db, new Config($config), $this->mailer, $test) extends EmailVerifier {
            /** @var EmailVerifierTest */
            private $test;

            public function __construct(Engine $app, SimplePdo $db, Config $config, Mailer $mailer, EmailVerifierTest $test)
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

    /** Appelé par le vérificateur de test : l'heure de la « machine ». */
    public function now(): int
    {
        return $this->now;
    }

    /**
     * Envoie un lien, puis date la ligne à l'heure fixée du test : la base écrit `created_at` avec la vraie heure de la machine,
     * alors que ces tests font tourner une horloge fictive.
     */
    private function send(EmailVerifier $verifier, int $userId = 3, string $email = 'employe@papeterie.test'): bool
    {
        $before = $this->countRows();
        $result = $verifier->sendLink($userId, 'Compte Test', $email);
        if ($this->countRows() > $before) {
            $this->db->update(
                'email_verifications',
                ['created_at' => gmdate('Y-m-d\TH:i:s\Z', $this->now)],
                'id = (SELECT MAX(id) FROM email_verifications)'
            );
        }

        return $result;
    }

    private function countRows(): int
    {
        return (int) $this->db->fetchField('SELECT COUNT(*) FROM email_verifications');
    }

    public function testALinkIsStoredHashedAndSentByEmailToTheAddressToVerify(): void
    {
        $result = $this->verifier()->sendLink(3, 'Employe Test', 'employe@papeterie.test');

        $this->assertTrue($result);
        $this->assertCount(1, $this->sent);
        $this->assertSame('employe@papeterie.test', $this->sent[0]['to']);
        $this->assertSame('Vérification de votre adresse e-mail', $this->sent[0]['subject']);
        $this->assertStringContainsString('Bonjour Employe Test', $this->sent[0]['body']);
        $this->assertSame(1, preg_match('#http://localhost:8001/verify-email/([0-9a-f]{64})#', $this->sent[0]['body'], $found));
        $token = (string) ($found[1] ?? '');

        $rows = $this->db->fetchAll('SELECT * FROM email_verifications');
        $this->assertCount(1, $rows);
        // SimplePdo rend chaque ligne sous la forme d'un objet Collection.
        $row = $rows[0] instanceof Collection ? $rows[0]->getData() : $rows[0];
        $this->assertSame(3, (int) $row['user_id']);
        $this->assertSame('employe@papeterie.test', $row['email']);
        $this->assertSame(SecureToken::hash($token), $row['token_hash'], 'la base garde l\'empreinte du jeton envoyé par e-mail');
        $this->assertSame('2026-12-17T14:00:00Z', $row['expires_at'], 'le lien est valable 24 heures');
        $this->assertNull($row['used_at']);
        $this->assertStringNotContainsString($token, implode('|', array_map('strval', $row)), 'le jeton en clair n\'est jamais écrit dans la base');
    }

    public function testTheLinkIsForTheAddressGivenNotNecessarilyTheOneOfTheAccount(): void
    {
        // Changement d'adresse : le lien part vers la NOUVELLE adresse, et c'est elle que la ligne retient.
        $this->verifier()->sendLink(3, 'Employe Test', 'nouvelle@exemple.mg');

        $this->assertSame('nouvelle@exemple.mg', $this->sent[0]['to']);
        $this->assertSame('nouvelle@exemple.mg', (string) $this->db->fetchField('SELECT email FROM email_verifications'));
        $this->assertSame('employe@papeterie.test', (string) $this->db->fetchField('SELECT email FROM users WHERE id = 3'), 'l\'ancienne adresse reste dans le compte');
    }

    public function testTwoLinksAreDifferent(): void
    {
        $this->verifier()->sendLink(3, 'Employe Test', 'employe@papeterie.test');
        $this->verifier()->sendLink(3, 'Employe Test', 'employe@papeterie.test');

        $this->assertNotSame($this->sent[0]['body'], $this->sent[1]['body']);
        $this->assertSame(2, (int) $this->db->fetchField('SELECT COUNT(DISTINCT token_hash) FROM email_verifications'));
    }

    public function testTheFourthRequestInTheHourSendsNothingAndWritesNothing(): void
    {
        $verifier = $this->verifier();
        for ($i = 1; $i <= 3; $i++) {
            $this->assertTrue($this->send($verifier), 'demande n° ' . $i);
        }

        $this->assertFalse($this->send($verifier));

        $this->assertSame(3, $this->countRows());
        $this->assertCount(3, $this->sent);
    }

    public function testTheLimitIsPerAccount(): void
    {
        $verifier = $this->verifier();
        for ($i = 1; $i <= 3; $i++) {
            $this->send($verifier);
        }

        $this->assertTrue($this->send($verifier, 2, 'gestion@papeterie.test'));
    }

    public function testRequestsOlderThanOneHourAreNotCounted(): void
    {
        $verifier = $this->verifier();
        for ($i = 1; $i <= 3; $i++) {
            $this->send($verifier);
        }
        $this->assertFalse($this->send($verifier));

        // Les trois demandes datent de 14:00:00. À 15:00:00, la fenêtre d'une heure commence à 14:00:00 : elles comptent encore.
        $this->now = self::START + 3600;
        $this->assertFalse($this->send($verifier));
        // Une seconde plus tard, elles sont sorties de la fenêtre.
        $this->now = self::START + 3601;
        $this->assertTrue($this->send($verifier));
    }

    public function testTheLimitDoesNotDependOnTheLifetimeOf24Hours(): void
    {
        $verifier = $this->verifier();
        for ($i = 1; $i <= 3; $i++) {
            $this->send($verifier);
        }
        // Les liens sont encore valables (24 h) mais la fenêtre de comptage est de 1 heure seulement.
        $this->now = self::START + 7200;

        $this->assertTrue($this->send($verifier));
    }

    public function testTheLinkUsesTheConfiguredSiteAddressWhenThereIsOne(): void
    {
        $this->verifier(['app' => ['url' => 'https://papeterie.exemple/', 'base_url' => '/']])->sendLink(3, 'Employe Test', 'employe@papeterie.test');

        $this->assertSame(1, preg_match('#https://papeterie\.exemple/verify-email/[0-9a-f]{64}#', $this->sent[0]['body']));
        $this->assertStringNotContainsString('localhost', $this->sent[0]['body']);
    }

    public function testTheLinkKeepsTheFolderOfTheApplicationWhenItIsNotAtTheRoot(): void
    {
        $this->verifier(['app' => ['base_url' => '/papeterie/']])->sendLink(3, 'Employe Test', 'employe@papeterie.test');

        $this->assertSame(1, preg_match('#http://localhost:8001/papeterie/verify-email/[0-9a-f]{64}#', $this->sent[0]['body']));
    }

    public function testWhenTheEmailCannotBeWrittenNothingIsKeptAndTheErrorIsNotHidden(): void
    {
        $mailer = $this->createMock(Mailer::class);
        $mailer->method('send')->willThrowException(new RuntimeException('Impossible d\'écrire'));
        $test = $this;
        $verifier = new class ($this->app, $this->db, new Config([]), $mailer, $test) extends EmailVerifier {
            /** @var EmailVerifierTest */
            private $test;

            public function __construct(Engine $app, SimplePdo $db, Config $config, Mailer $mailer, EmailVerifierTest $test)
            {
                parent::__construct($app, $db, $config, $mailer);
                $this->test = $test;
            }

            protected function now(): int
            {
                return $this->test->now();
            }
        };

        try {
            $verifier->sendLink(3, 'Employe Test', 'employe@papeterie.test');
            $this->fail('L\'erreur aurait dû remonter.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $this->countRows(), 'la demande est annulée avec l\'e-mail : elle ne compte pas dans la limite');
        }
    }

    // ------------------------------------------------------------------
    // Changement d'adresse
    // ------------------------------------------------------------------

    public function testTheMailOfAnAddressChangeNamesTheCurrentAddressAndSaysItStaysInUse(): void
    {
        $this->verifier()->sendLink(3, 'Employe Test', 'nouvelle@exemple.mg', 'employe@papeterie.test');

        $body = $this->sent[0]['body'];
        $this->assertSame('nouvelle@exemple.mg', $this->sent[0]['to']);
        $this->assertStringContainsString('actuellement employe@papeterie.test', $body);
        $this->assertStringContainsString('votre adresse actuelle reste utilisée', $body);
        $this->assertStringContainsString('rien ne changera', $body);
        $this->assertSame(1, preg_match('#http://localhost:8001/verify-email/[0-9a-f]{64}#', $body));
    }

    public function testTheMailOfAFirstVerificationDoesNotTalkAboutAChange(): void
    {
        $this->verifier()->sendLink(3, 'Employe Test', 'employe@papeterie.test');

        $this->assertStringNotContainsString('remplacer', $this->sent[0]['body']);
        $this->assertStringNotContainsString('actuelle', $this->sent[0]['body']);
    }

    public function testPendingAddressIsTheNewAddressWhoseLinkIsStillValid(): void
    {
        $verifier = $this->verifier();
        $this->assertNull($verifier->pendingAddress(3, 'employe@papeterie.test'));

        $verifier->sendLink(3, 'Employe Test', 'employe@papeterie.test');
        $this->assertNull($verifier->pendingAddress(3, 'employe@papeterie.test'), 'le lien de l\'adresse du compte n\'est pas un changement');

        $verifier->sendLink(3, 'Employe Test', 'nouvelle@exemple.mg', 'employe@papeterie.test');
        $this->assertSame('nouvelle@exemple.mg', $verifier->pendingAddress(3, 'employe@papeterie.test'));

        // 24 heures plus tard, jusqu'à la dernière seconde le changement attend ; ensuite il n'attend plus.
        $this->now = self::START + 86399;
        $this->assertSame('nouvelle@exemple.mg', $verifier->pendingAddress(3, 'employe@papeterie.test'));
        $this->now = self::START + 86400;
        $this->assertNull($verifier->pendingAddress(3, 'employe@papeterie.test'));
    }
}
