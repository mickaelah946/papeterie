<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\ProfileValidator;
use PHPUnit\Framework\TestCase;

class ProfileValidatorTest extends TestCase
{
    public function testValidInfoIsTrimmedAndTheEmailIsLowercased(): void
    {
        $result = ProfileValidator::validateInfo(['name' => '  Rakoto Jean ', 'email' => '  JEAN@Example.COM ']);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['name' => 'Rakoto Jean', 'email' => 'jean@example.com'], $result['data']);
    }

    /**
     * Quoi que la requête contienne en plus (rôle, id, mot de passe...), seuls le nom et l'e-mail sortent du validateur.
     */
    public function testOnlyTheNameAndTheEmailAreEverReturned(): void
    {
        $result = ProfileValidator::validateInfo([
            'name' => 'Rakoto',
            'email' => 'rakoto@example.com',
            'role' => 'administrateur',
            'id' => '1',
            'password_hash' => 'x',
        ]);

        $this->assertSame(['name', 'email'], array_keys($result['data']));
        $this->assertSame([], $result['errors']);
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public function invalidInfoProvider(): array
    {
        return [
            'nom vide' => [['name' => '  ', 'email' => 'a@b.mg'], ['name']],
            'nom trop long' => [['name' => str_repeat('é', 101), 'email' => 'a@b.mg'], ['name']],
            'e-mail vide' => [['name' => 'A', 'email' => ''], ['email']],
            'e-mail invalide' => [['name' => 'A', 'email' => 'pas-un-email'], ['email']],
            'e-mail trop long' => [['name' => 'A', 'email' => str_repeat('a', 150) . '@b.mg'], ['email']],
            'tout est vide' => [[], ['name', 'email']],
            'tableaux' => [['name' => ['x'], 'email' => ['a@b.mg']], ['name', 'email']],
        ];
    }

    /**
     * @dataProvider invalidInfoProvider
     *
     * @param array<string, mixed> $input
     * @param list<string>         $expectedFields
     */
    public function testInvalidInfoGivesOneErrorPerField(array $input, array $expectedFields): void
    {
        $this->assertSame($expectedFields, array_keys(ProfileValidator::validateInfo($input)['errors']));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function password(array $overrides = []): array
    {
        return array_merge([
            'current_password' => 'Ancien2026!',
            'new_password' => 'Nouveau2026!',
            'new_password_confirmation' => 'Nouveau2026!',
        ], $overrides);
    }

    public function testValidPasswordChange(): void
    {
        $result = ProfileValidator::validatePassword($this->password(), 'rakoto@example.com');

        $this->assertSame([], $result['errors']);
        $this->assertSame('Ancien2026!', $result['current']);
        $this->assertSame('Nouveau2026!', $result['new']);
    }

    public function testPasswordsKeepTheirSpaces(): void
    {
        $result = ProfileValidator::validatePassword(
            $this->password(['new_password' => ' mot de passe ', 'new_password_confirmation' => ' mot de passe ']),
            'rakoto@example.com'
        );

        $this->assertSame([], $result['errors']);
        $this->assertSame(' mot de passe ', $result['new']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function invalidPasswordProvider(): array
    {
        return [
            'ancien vide' => [['current_password' => ''], 'current_password'],
            'nouveau vide' => [['new_password' => '', 'new_password_confirmation' => ''], 'new_password'],
            'nouveau trop court' => [['new_password' => 'abc123', 'new_password_confirmation' => 'abc123'], 'new_password'],
            'nouveau trop long' => [['new_password' => str_repeat('a', 73), 'new_password_confirmation' => str_repeat('a', 73)], 'new_password'],
            'identique à l\'e-mail' => [['new_password' => 'rakoto@example.com', 'new_password_confirmation' => 'rakoto@example.com'], 'new_password'],
            'identique à l\'ancien' => [['new_password' => 'Ancien2026!', 'new_password_confirmation' => 'Ancien2026!'], 'new_password'],
            'confirmation différente' => [['new_password_confirmation' => 'Autre2026!'], 'new_password_confirmation'],
            'confirmation absente' => [['new_password_confirmation' => ''], 'new_password_confirmation'],
            'tableau' => [['new_password' => ['Nouveau2026!'], 'new_password_confirmation' => ['Nouveau2026!']], 'new_password'],
        ];
    }

    /**
     * @dataProvider invalidPasswordProvider
     *
     * @param array<string, mixed> $changes
     */
    public function testInvalidPasswordChangeIsRefused(array $changes, string $field): void
    {
        $result = ProfileValidator::validatePassword($this->password($changes), 'rakoto@example.com');

        $this->assertSame([$field], array_keys($result['errors']));
    }
}
