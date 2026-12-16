<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\SecureToken;
use PHPUnit\Framework\TestCase;

class SecureTokenTest extends TestCase
{
    public function testATokenIs64LowercaseHexCharacters(): void
    {
        $token = SecureToken::generate();

        $this->assertSame(64, strlen($token));
        $this->assertSame(1, preg_match('/^[0-9a-f]{64}$/', $token));
    }

    public function testTwoTokensAreNeverTheSame(): void
    {
        $tokens = [];
        for ($i = 0; $i < 50; $i++) {
            $tokens[] = SecureToken::generate();
        }

        $this->assertCount(50, array_unique($tokens));
    }

    public function testTheHashIsTheSha256OfTheTokenAndIsNotTheToken(): void
    {
        $token = SecureToken::generate();
        $hash = SecureToken::hash($token);

        $this->assertSame(hash('sha256', $token), $hash);
        $this->assertSame(64, strlen($hash));
        $this->assertNotSame($token, $hash);
        // Même jeton, même empreinte : c'est ce qui permet de retrouver la ligne à partir du lien.
        $this->assertSame($hash, SecureToken::hash($token));
        $this->assertNotSame($hash, SecureToken::hash(SecureToken::generate()));
    }

    public function testAGeneratedTokenLooksValid(): void
    {
        $this->assertTrue(SecureToken::looksValid(SecureToken::generate()));
    }

    /**
     * @dataProvider badTokensProvider
     */
    public function testATextThatIsNotATokenIsRefused(string $text): void
    {
        $this->assertFalse(SecureToken::looksValid($text));
    }

    /**
     * @return array<string, array{string}>
     */
    public function badTokensProvider(): array
    {
        return [
            'vide' => [''],
            'trop court' => [str_repeat('a', 63)],
            'trop long' => [str_repeat('a', 65)],
            'majuscules' => [str_repeat('A', 64)],
            'pas hexadécimal' => [str_repeat('g', 64)],
            'avec un retour à la ligne final' => [str_repeat('a', 64) . "\n"],
            'avec des espaces' => [' ' . str_repeat('a', 63)],
            'tentative d\'injection' => ["' OR 1=1 --" . str_repeat('a', 53)],
        ];
    }
}
