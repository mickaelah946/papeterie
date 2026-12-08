<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\ProductValidator;
use PHPUnit\Framework\TestCase;

class ProductValidatorTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function input(array $overrides = []): array
    {
        return array_merge(['name' => 'Stylo bleu', 'category_id' => '2', 'price' => '500', 'stock' => '300'], $overrides);
    }

    public function testValidInputGivesIntegersReadyForTheDatabase(): void
    {
        $result = ProductValidator::validate($this->input(['name' => '  Stylo bleu  ']), [1, 2, 3]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(['category_id' => 2, 'name' => 'Stylo bleu', 'price' => 500, 'stock' => 300], $result['data']);
        $this->assertSame(['name' => 'Stylo bleu', 'category_id' => '2', 'price' => '500', 'stock' => '300'], $result['values']);
    }

    public function testStockZeroMeansOutOfStockAndIsAccepted(): void
    {
        $result = ProductValidator::validate($this->input(['stock' => '0']), [2]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(0, $result['data']['stock'] ?? null);
    }

    public function testLeadingZerosAreAcceptedAndRemoved(): void
    {
        $result = ProductValidator::validate($this->input(['price' => '0500', 'stock' => '007']), [2]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(500, $result['data']['price'] ?? null);
        $this->assertSame(7, $result['data']['stock'] ?? null);
    }

    public function testLimitsAreAccepted(): void
    {
        $result = ProductValidator::validate($this->input([
            'name' => str_repeat('a', ProductValidator::NAME_MAX),
            'price' => (string) ProductValidator::PRICE_MAX,
            'stock' => (string) ProductValidator::STOCK_MAX,
        ]), [2]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(ProductValidator::PRICE_MAX, $result['data']['price'] ?? null);
    }

    /**
     * Texte, décimales, signes, notation scientifique, espaces au milieu : SQLite les accepterait tous dans une colonne INTEGER.
     *
     * @return array<string, array{string}>
     */
    public function notAnIntegerProvider(): array
    {
        return [
            'texte' => ['abc'],
            'texte et chiffres' => ['12abc'],
            'virgule' => ['12,5'],
            'point' => ['12.5'],
            'negatif' => ['-5'],
            'plus' => ['+5'],
            'scientifique' => ['1e3'],
            'hexadecimal' => ['0x10'],
            'espace au milieu' => ['1 500'],
            'injection' => ['1; DROP TABLE products'],
            'trop de chiffres' => ['1234567890'],
        ];
    }

    /**
     * @dataProvider notAnIntegerProvider
     */
    public function testPriceMustBeAnInteger(string $price): void
    {
        $result = ProductValidator::validate($this->input(['price' => $price]), [2]);

        $this->assertSame(['price'], array_keys($result['errors']));
        $this->assertNull($result['data']);
        // La saisie est gardée telle quelle pour réafficher le formulaire.
        $this->assertSame($price, $result['values']['price']);
    }

    /**
     * @dataProvider notAnIntegerProvider
     */
    public function testStockMustBeAnInteger(string $stock): void
    {
        $result = ProductValidator::validate($this->input(['stock' => $stock]), [2]);

        $this->assertSame(['stock'], array_keys($result['errors']));
        $this->assertNull($result['data']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function outOfRangeProvider(): array
    {
        return [
            'prix zero' => ['price', '0'],
            'prix trop grand' => ['price', (string) (ProductValidator::PRICE_MAX + 1)],
            'stock trop grand' => ['stock', (string) (ProductValidator::STOCK_MAX + 1)],
        ];
    }

    /**
     * @dataProvider outOfRangeProvider
     */
    public function testNumbersOutsideTheAllowedRangeAreRefused(string $field, string $value): void
    {
        $result = ProductValidator::validate($this->input([$field => $value]), [2]);

        $this->assertSame([$field], array_keys($result['errors']));
        $this->assertNull($result['data']);
    }

    public function testEmptyFieldsAreRequired(): void
    {
        $result = ProductValidator::validate(['name' => '   ', 'category_id' => '', 'price' => '', 'stock' => ''], [2]);

        $this->assertSame(['name', 'category_id', 'price', 'stock'], array_keys($result['errors']));
        $this->assertNull($result['data']);
    }

    public function testMissingFieldsAndArraysAreTreatedAsEmpty(): void
    {
        $result = ProductValidator::validate(['name' => ['x'], 'price' => ['500']], [2]);

        $this->assertSame(['name', 'category_id', 'price', 'stock'], array_keys($result['errors']));
        $this->assertSame(['name' => '', 'category_id' => '', 'price' => '', 'stock' => ''], $result['values']);
    }

    public function testNameIsLimitedToOneHundredCharacters(): void
    {
        $result = ProductValidator::validate($this->input(['name' => str_repeat('é', ProductValidator::NAME_MAX + 1)]), [2]);

        $this->assertSame(['name'], array_keys($result['errors']));
    }

    /**
     * @return array<string, array{string}>
     */
    public function badCategoryProvider(): array
    {
        return [
            'inconnue' => ['99'],
            'zero' => ['0'],
            'texte' => ['abc'],
            'negative' => ['-1'],
            'injection' => ['1 OR 1=1'],
        ];
    }

    /**
     * @dataProvider badCategoryProvider
     */
    public function testCategoryMustExist(string $category): void
    {
        $result = ProductValidator::validate($this->input(['category_id' => $category]), [1, 2, 3]);

        $this->assertSame(['category_id'], array_keys($result['errors']));
        $this->assertSame('Cette catégorie n\'existe pas.', $result['errors']['category_id']);
        $this->assertNull($result['data']);
    }

    public function testEveryErrorIsReportedAtTheSameTime(): void
    {
        $result = ProductValidator::validate(['name' => '', 'category_id' => '99', 'price' => 'abc', 'stock' => '-1'], [1]);

        $this->assertSame(['name', 'category_id', 'price', 'stock'], array_keys($result['errors']));
    }
}
