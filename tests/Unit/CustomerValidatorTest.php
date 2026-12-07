<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\CustomerValidator;
use PHPUnit\Framework\TestCase;

class CustomerValidatorTest extends TestCase
{
    public function testValidFullInputHasNoErrorAndIsTrimmed(): void
    {
        $result = CustomerValidator::validate([
            'name' => '  Librairie Test  ',
            'phone' => ' 034 11 222 33 ',
            'email' => ' test@exemple.com ',
            'address' => ' Antsirabe ',
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame([
            'name' => 'Librairie Test',
            'phone' => '034 11 222 33',
            'email' => 'test@exemple.com',
            'address' => 'Antsirabe',
        ], $result['data']);
    }

    public function testOnlyNameIsRequiredAndEmptyOptionalFieldsBecomeNull(): void
    {
        $result = CustomerValidator::validate(['name' => 'Rasoa', 'phone' => '', 'email' => '  ']);

        $this->assertSame([], $result['errors']);
        $this->assertNull($result['data']['phone']);
        $this->assertNull($result['data']['email']);
        $this->assertNull($result['data']['address']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public function missingNameProvider(): array
    {
        return [
            'absent' => [[]],
            'vide' => [['name' => '']],
            'espaces' => [['name' => "  \t "]],
            'tableau' => [['name' => ['x']]],
            'nombre' => [['name' => 42]],
        ];
    }

    /**
     * @dataProvider missingNameProvider
     *
     * @param array<string, mixed> $input
     */
    public function testNameIsRequired(array $input): void
    {
        $result = CustomerValidator::validate($input);

        $this->assertArrayHasKey('name', $result['errors']);
    }

    public function testNameLengthLimit(): void
    {
        $ok = CustomerValidator::validate(['name' => str_repeat('a', CustomerValidator::NAME_MAX)]);
        $tooLong = CustomerValidator::validate(['name' => str_repeat('a', CustomerValidator::NAME_MAX + 1)]);

        $this->assertArrayNotHasKey('name', $ok['errors']);
        $this->assertArrayHasKey('name', $tooLong['errors']);
    }

    public function testNameLengthCountsCharactersNotBytes(): void
    {
        // 100 lettres accentuées = 200 octets en UTF-8, mais 100 caractères : accepté.
        $result = CustomerValidator::validate(['name' => str_repeat('é', CustomerValidator::NAME_MAX)]);

        $this->assertArrayNotHasKey('name', $result['errors']);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function phoneProvider(): array
    {
        return [
            'format malgache' => ['034 00 000 01', true],
            'international' => ['+261 34 00 000 01', true],
            'parentheses et tirets' => ['(034) 00-000.01', true],
            'lettres' => ['abc', false],
            'lettres melangees' => ['034 00 ABC 01', false],
            'trop court' => ['12345', false],
            'trop long' => ['0123456789 0123456789', false],
            'caracteres speciaux' => ['034;00;000', false],
        ];
    }

    /**
     * @dataProvider phoneProvider
     */
    public function testPhoneFormat(string $phone, bool $valid): void
    {
        $result = CustomerValidator::validate(['name' => 'X', 'phone' => $phone]);

        $this->assertSame($valid, !isset($result['errors']['phone']), $phone);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public function emailProvider(): array
    {
        return [
            'valide' => ['contact@leslys.test', true],
            'avec plus' => ['a.b+c@exemple.com', true],
            'sans arobase' => ['pas-un-email', false],
            'sans domaine' => ['abc@', false],
            'avec espace' => ['a b@exemple.com', false],
            'trop long' => [str_repeat('a', 150) . '@exemple.com', false],
        ];
    }

    /**
     * @dataProvider emailProvider
     */
    public function testEmailFormat(string $email, bool $valid): void
    {
        $result = CustomerValidator::validate(['name' => 'X', 'email' => $email]);

        $this->assertSame($valid, !isset($result['errors']['email']), $email);
    }

    public function testAddressLengthLimit(): void
    {
        $ok = CustomerValidator::validate(['name' => 'X', 'address' => str_repeat('a', CustomerValidator::ADDRESS_MAX)]);
        $tooLong = CustomerValidator::validate(['name' => 'X', 'address' => str_repeat('a', CustomerValidator::ADDRESS_MAX + 1)]);

        $this->assertArrayNotHasKey('address', $ok['errors']);
        $this->assertArrayHasKey('address', $tooLong['errors']);
    }

    public function testAllErrorsAreReportedTogether(): void
    {
        $result = CustomerValidator::validate(['name' => '', 'phone' => 'abc', 'email' => 'x']);

        $this->assertSame(['name', 'phone', 'email'], array_keys($result['errors']));
    }

    public function testHtmlIsNotAlteredByValidation(): void
    {
        // L'échappement est fait par Twig à l'affichage ; la validation ne modifie pas le texte.
        $result = CustomerValidator::validate(['name' => '<b>Marie</b>']);

        $this->assertSame([], $result['errors']);
        $this->assertSame('<b>Marie</b>', $result['data']['name']);
    }
}
