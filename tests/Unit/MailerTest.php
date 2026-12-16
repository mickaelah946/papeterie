<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Mailer;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class MailerTest extends TestCase
{
    /** @var string */
    private $folder;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'papeterie-mail-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->folder)) {
            rmdir($this->folder);
        }
    }

    private function file(): string
    {
        return $this->folder . DIRECTORY_SEPARATOR . 'mail.log';
    }

    private function written(): string
    {
        $content = file_get_contents($this->file());
        $this->assertIsString($content);

        return $content;
    }

    public function testAMessageIsWrittenWithItsRecipientSubjectAndBody(): void
    {
        $mailer = new Mailer($this->file());

        $mailer->send('rasoa@exemple.mg', 'Bonjour', "Voici le lien :\nhttp://localhost/reset-password/abc");

        $content = $this->written();
        $this->assertStringContainsString('À     : rasoa@exemple.mg', $content);
        $this->assertStringContainsString('Objet : Bonjour', $content);
        $this->assertStringContainsString("Voici le lien :\nhttp://localhost/reset-password/abc", $content);
        $this->assertSame(1, preg_match('/Date  : \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', $content));
    }

    public function testTheFolderIsCreatedWhenItDoesNotExist(): void
    {
        $this->assertDirectoryDoesNotExist($this->folder);

        (new Mailer($this->file()))->send('a@b.mg', 'Sujet', 'Corps');

        $this->assertFileExists($this->file());
    }

    public function testMessagesAreAddedOneAfterTheOtherNothingIsErased(): void
    {
        $mailer = new Mailer($this->file());

        $mailer->send('premier@exemple.mg', 'Un', 'Corps un');
        $mailer->send('second@exemple.mg', 'Deux', 'Corps deux');

        $content = $this->written();
        $this->assertStringContainsString('premier@exemple.mg', $content);
        $this->assertStringContainsString('second@exemple.mg', $content);
        $this->assertSame(2, substr_count($content, 'Objet :'));
    }

    public function testALineBreakInTheRecipientOrSubjectCannotForgeAnotherHeader(): void
    {
        (new Mailer($this->file()))->send("a@b.mg\r\nBcc: pirate@exemple.mg", "Sujet\nObjet : faux", 'Corps');

        $content = $this->written();
        // Une seule ligne « À » et une seule ligne « Objet » : le retour à la ligne a été remplacé par une espace.
        $this->assertSame(1, substr_count($content, 'À     :'));
        $this->assertSame(1, preg_match('/^Objet : Sujet Objet : faux$/m', $content));
        $this->assertSame(0, preg_match('/^Bcc:/m', $content));
    }

    public function testAnUnwritableFileIsReportedNotIgnored(): void
    {
        // Le « fichier » est en réalité un dossier : l'écriture est impossible.
        mkdir($this->folder, 0775, true);
        mkdir($this->file());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Impossible d\'écrire');

        try {
            @(new Mailer($this->file()))->send('a@b.mg', 'Sujet', 'Corps');
        } finally {
            rmdir($this->file());
        }
    }

    public function testTheDefaultFileIsInTheLogFolderOfTheApplication(): void
    {
        $mailer = new Mailer();
        $reflection = new \ReflectionProperty(Mailer::class, 'file');
        $reflection->setAccessible(true);

        $this->assertStringEndsWith(
            'app' . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'mail.log',
            (string) $reflection->getValue($mailer)
        );
    }
}
