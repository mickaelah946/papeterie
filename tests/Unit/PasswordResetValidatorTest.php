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

    // ------------------------------------------------------------------
    // Nouveau mot de passe
    // ------------------------------------------------------------------

    public function testAValidNewPasswordIsAccepted(): void
    {
        $result = PasswordResetValidator::validateNewPassword(
            ['password' => 'NouveauMdp2026', 'password_confirmation' => 'NouveauMdp2026'],
            'employe@papeterie.test'
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame('NouveauMdp2026', $result['password']);
    }

    public function testThePasswordKeepsItsSpaces(): void
    {
        $result = PasswordResetValidator::validateNewPassword(
            ['password' => '  deux espaces  ', 'password_confirmation' => '  deux espaces  '],
            'a@b.mg'
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame('  deux espaces  ', $result['password']);
    }

    /**
     * @dataProvider badPasswordProvider
     *
     * @param array<string, mixed> $input
     */
    public function testABadNewPasswordGivesOneMessage(array $input, string $field, string $message): void
    {
        $result = PasswordResetValidator::validateNewPassword($input, 'employe@papeterie.test');

        $this->assertSame([$field => $message], $result['errors']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public function badPasswordProvider(): array
    {
        $long = str_repeat('x', 73);

        return [
            'absent' => [[], 'password', 'Le mot de passe est obligatoire.'],
            'vide' => [['password' => '', 'password_confirmation' => ''], 'password', 'Le mot de passe est obligatoire.'],
            'un tableau envoyé à la main' => [['password' => ['a'], 'password_confirmation' => ['a']], 'password', 'Le mot de passe est obligatoire.'],
            'trop court' => [['password' => 'court', 'password_confirmation' => 'court'], 'password', 'Le mot de passe doit contenir au moins 8 caractères.'],
            '7 caractères' => [['password' => '1234567', 'password_confirmation' => '1234567'], 'password', 'Le mot de passe doit contenir au moins 8 caractères.'],
            '73 octets' => [['password' => $long, 'password_confirmation' => $long], 'password', 'Le mot de passe est trop long (72 octets au plus).'],
            'identique à l\'adresse' => [['password' => 'employe@papeterie.test', 'password_confirmation' => 'employe@papeterie.test'], 'password', 'Le mot de passe ne doit pas être identique à l\'adresse e-mail.'],
            'identique à l\'adresse, autre casse' => [['password' => 'Employe@Papeterie.TEST', 'password_confirmation' => 'Employe@Papeterie.TEST'], 'password', 'Le mot de passe ne doit pas être identique à l\'adresse e-mail.'],
            'confirmation différente' => [['password' => 'NouveauMdp2026', 'password_confirmation' => 'AutreMdp2026'], 'password_confirmation', 'Les deux mots de passe ne sont pas identiques.'],
            'confirmation absente' => [['password' => 'NouveauMdp2026'], 'password_confirmation', 'Les deux mots de passe ne sont pas identiques.'],
        ];
    }

    public function testAPasswordOf8CharactersAndOf72BytesAreAccepted(): void
    {
        foreach (['12345678', str_repeat('x', 72)] as $password) {
            $result = PasswordResetValidator::validateNewPassword(
                ['password' => $password, 'password_confirmation' => $password],
                'a@b.mg'
            );

            $this->assertSame([], $result['errors'], strlen($password) . ' octets');
        }
    }

    public function testAnEmailOf150CharactersIsAccepted(): void
    {
        // Une vraie adresse de 150 caractères : partie locale de 64 au plus, noms de domaine de 63 au plus.
        $email = str_repeat('a', 64) . '@' . str_repeat('b', 60) . '.' . str_repeat('c', 21) . '.mg';
        $this->assertSame(150, strlen($email));

        $this->assertSame([], PasswordResetValidator::validateRequest(['email' => $email])['errors']);
    }
}
