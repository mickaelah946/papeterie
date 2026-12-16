<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\PasswordResetValidator;
use PHPUnit\Framework\TestCase;

class PasswordResetValidatorTest extends TestCase
{
    public function testAValidEmailIsAcceptedAndLowercased(): void
    {
        $result = PasswordResetValidator::validateRequest(['email' => '  Rasoa@Exemple.MG ']);

        $this->assertSame([], $result['errors']);
        $this->assertSame('rasoa@exemple.mg', $result['email']);
    }

    /**
     * @dataProvider badInputProvider
     *
     * @param array<string, mixed> $input
     */
    public function testABadEmailGivesOneMessage(array $input, string $message): void
    {
        $result = PasswordResetValidator::validateRequest($input);

        $this->assertSame(['email' => $message], $result['errors']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function badInputProvider(): array
    {
        return [
            'absent' => [[], 'L\'adresse e-mail est obligatoire.'],
            'vide' => [['email' => ''], 'L\'adresse e-mail est obligatoire.'],
            'espaces seulement' => [['email' => '   '], 'L\'adresse e-mail est obligatoire.'],
            'un tableau envoyé à la main' => [['email' => ['a@b.mg']], 'L\'adresse e-mail est obligatoire.'],
            'pas une adresse' => [['email' => 'pas-un-email'], 'L\'adresse e-mail n\'est pas valide.'],
            'sans domaine' => [['email' => 'rasoa@'], 'L\'adresse e-mail n\'est pas valide.'],
            'trop longue' => [['email' => str_repeat('a', 150) . '@x.mg'], 'L\'e-mail ne doit pas dépasser 150 caractères.'],
        ];
    }

    public function testAnEmailOf150CharactersIsAccepted(): void
    {
        // Une vraie adresse de 150 caractères : partie locale de 64 au plus, noms de domaine de 63 au plus.
        $email = str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 21) . '.mg';
        $this->assertSame(150, strlen($email));

        $this->assertSame([], PasswordResetValidator::validateRequest(['email' => $email])['errors']);
    }
}
