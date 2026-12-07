<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\RegistrationValidator;
use PHPUnit\Framework\TestCase;

class RegistrationValidatorTest extends TestCase
{
    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private function input(array $override = []): array
    {
        return array_merge([
            'name' => 'Marie Rakoto',
            'email' => 'marie@exemple.com',
            'password' => 'motdepasse1',
            'password_confirmation' => 'motdepasse1',
        ], $override);
    }

    public function testValidInputHasNoError(): void
    {
        $result = RegistrationValidator::validate($this->input(['name' => '  Marie Rakoto ', 'email' => ' Marie@Exemple.COM ']));

        $this->assertSame([], $result['errors']);
        $this->assertSame('Marie Rakoto', $result['data']['name']);
        $this->assertSame('marie@exemple.com', $result['data']['email'], 'e-mail nettoyé et en minuscules');
        $this->assertSame('motdepasse1', $result['data']['password']);
    }

    public function testRoleSentByTheFormIsIgnored(): void
    {
        $result = RegistrationValidator::validate($this->input(['role' => 'administrateur']));

        $this->assertSame([], $result['errors']);
        $this->assertArrayNotHasKey('role', $result['data']);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function invalidProvider(): array
    {
        return [
            'nom vide' => [['name' => '  '], 'name'],
            'nom trop long' => [['name' => str_repeat('a', 101)], 'name'],
            'nom en tableau' => [['name' => ['x']], 'name'],
            'e-mail vide' => [['email' => ''], 'email'],
            'e-mail sans arobase' => [['email' => 'marie.exemple.com'], 'email'],
            'e-mail trop long' => [['email' => str_repeat('a', 150) . '@exemple.com'], 'email'],
            'mot de passe vide' => [['password' => '', 'password_confirmation' => ''], 'password'],
            'mot de passe trop court' => [['password' => '1234567', 'password_confirmation' => '1234567'], 'password'],
            'mot de passe trop long' => [['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)], 'password'],
            'mot de passe = e-mail' => [['email' => 'marie@exemple.com', 'password' => 'marie@exemple.com', 'password_confirmation' => 'marie@exemple.com'], 'password'],
            'confirmation differente' => [['password_confirmation' => 'autre-chose'], 'password_confirmation'],
            'confirmation absente' => [['password_confirmation' => null], 'password_confirmation'],
            'mot de passe en tableau' => [['password' => ['x'], 'password_confirmation' => ['x']], 'password'],
        ];
    }

    /**
     * @dataProvider invalidProvider
     *
     * @param array<string, mixed> $override
     */
    public function testInvalidInputIsReportedOnTheRightField(array $override, string $field): void
    {
        $result = RegistrationValidator::validate($this->input($override));

        $this->assertArrayHasKey($field, $result['errors']);
    }

    public function testPasswordLengthLimits(): void
    {
        $min = str_repeat('a', RegistrationValidator::PASSWORD_MIN);
        $max = str_repeat('a', RegistrationValidator::PASSWORD_MAX_BYTES);

        $this->assertSame([], RegistrationValidator::validate($this->input(['password' => $min, 'password_confirmation' => $min]))['errors']);
        $this->assertSame([], RegistrationValidator::validate($this->input(['password' => $max, 'password_confirmation' => $max]))['errors']);
    }

    public function testSpacesInPasswordAreKept(): void
    {
        $result = RegistrationValidator::validate($this->input(['password' => '  deux espaces  ', 'password_confirmation' => '  deux espaces  ']));

        $this->assertSame([], $result['errors']);
        $this->assertSame('  deux espaces  ', $result['data']['password']);
    }

    public function testAllErrorsAreReportedTogether(): void
    {
        $result = RegistrationValidator::validate([]);

        $this->assertSame(['name', 'email', 'password'], array_keys($result['errors']));
    }
}
