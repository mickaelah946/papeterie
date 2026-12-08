<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderValidator;
use PHPUnit\Framework\TestCase;

class OrderValidatorTest extends TestCase
{
    private const PRICES = [1 => 1500, 3 => 500, 6 => 18000, 7 => 8000];
    private const CUSTOMERS = [2 => 'Cabinet Rakoto', 4 => 'Association Fihavanana'];

    /**
     * @param array<string, mixed> $input
     *
     * @return array{customer_id: int|null, lines: list<array{product_id: int, quantity: int, unit_price: int}>, rows: list<array{product_id: int|null, quantity: string}>, errors: array<string, string>}
     */
    private function validate(array $input)
    {
        return OrderValidator::validate($input, self::PRICES, self::CUSTOMERS);
    }

    public function testValidOrderTakesThePriceFromTheCatalogueNotFromTheForm(): void
    {
        $result = $this->validate([
            'customer_id' => '2',
            'lines' => [
                ['product_id' => '6', 'quantity' => '2', 'unit_price' => '1'],
                ['product_id' => '3', 'quantity' => ' 20 ', 'price' => '1'],
            ],
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(2, $result['customer_id']);
        $this->assertSame([
            ['product_id' => 6, 'quantity' => 2, 'unit_price' => 18000],
            ['product_id' => 3, 'quantity' => 20, 'unit_price' => 500],
        ], $result['lines']);
    }

    public function testBlankLinesAreIgnored(): void
    {
        $result = $this->validate([
            'customer_id' => '4',
            'lines' => [
                ['product_id' => '', 'quantity' => '1'],
                ['product_id' => '7', 'quantity' => '1'],
                ['product_id' => '', 'quantity' => ''],
            ],
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['lines']);
        $this->assertCount(3, $result['rows'], 'toutes les lignes reçues servent à réafficher le formulaire');
    }

    public function testSameProductOnSeveralLinesIsMerged(): void
    {
        $result = $this->validate([
            'customer_id' => '2',
            'lines' => [
                ['product_id' => '3', 'quantity' => '5'],
                ['product_id' => '7', 'quantity' => '1'],
                ['product_id' => '3', 'quantity' => '15'],
            ],
        ]);

        $this->assertSame([], $result['errors']);
        $this->assertSame(
            [
                ['product_id' => 3, 'quantity' => 20, 'unit_price' => 500],
                ['product_id' => 7, 'quantity' => 1, 'unit_price' => 8000],
            ],
            $result['lines']
        );
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function badCustomerProvider(): array
    {
        return [
            'absent' => [null],
            'vide' => [''],
            'inconnu' => ['99'],
            'client supprime ou inexistant' => ['3'],
            'texte' => ['abc'],
            'tableau' => [['2']],
            'injection' => ["2 OR 1=1"],
        ];
    }

    /**
     * @dataProvider badCustomerProvider
     *
     * @param mixed $customer
     */
    public function testCustomerMustExist($customer): void
    {
        $result = $this->validate(['customer_id' => $customer, 'lines' => [['product_id' => '3', 'quantity' => '1']]]);

        $this->assertArrayHasKey('customer_id', $result['errors']);
        $this->assertNull($result['customer_id']);
    }

    public function testAtLeastOneLineIsRequired(): void
    {
        foreach ([[], ['lines' => []], ['lines' => 'x'], ['lines' => [['product_id' => '', 'quantity' => '1']]]] as $lines) {
            $result = $this->validate(['customer_id' => '2'] + $lines);

            $this->assertSame(['lines'], array_keys($result['errors']));
        }
    }

    /**
     * Ligne invalide => champ en cause (le message s'affiche sous ce champ).
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public function badLineProvider(): array
    {
        return [
            'produit inconnu' => [['product_id' => '99', 'quantity' => '1'], 'product'],
            'produit supprime' => [['product_id' => '2', 'quantity' => '1'], 'product'],
            'produit texte' => [['product_id' => 'abc', 'quantity' => '1'], 'product'],
            'produit en tableau' => [['product_id' => ['3'], 'quantity' => '1'], 'product'],
            'quantite zero' => [['product_id' => '3', 'quantity' => '0'], 'quantity'],
            'quantite negative' => [['product_id' => '3', 'quantity' => '-2'], 'quantity'],
            'quantite decimale' => [['product_id' => '3', 'quantity' => '1.5'], 'quantity'],
            'quantite texte' => [['product_id' => '3', 'quantity' => 'beaucoup'], 'quantity'],
            'quantite vide' => [['product_id' => '3', 'quantity' => ''], 'quantity'],
            'quantite trop grande' => [['product_id' => '3', 'quantity' => '10000'], 'quantity'],
            'quantite enorme' => [['product_id' => '3', 'quantity' => '99999999999999999999'], 'quantity'],
            'quantite en tableau' => [['product_id' => '3', 'quantity' => ['1']], 'quantity'],
        ];
    }

    /**
     * @dataProvider badLineProvider
     *
     * @param array<string, mixed> $line
     */
    public function testBadLineIsReportedOnItsNumberAndOnTheFieldAtFault(array $line, string $field): void
    {
        $result = $this->validate([
            'customer_id' => '2',
            'lines' => [['product_id' => '7', 'quantity' => '1'], $line],
        ]);

        $this->assertSame(['line_2_' . $field], array_keys($result['errors']));
        $this->assertCount(1, $result['lines'], 'seule la ligne valide est gardée');
    }

    public function testLineMessagesNameTheExpectedValues(): void
    {
        $product = $this->validate(['customer_id' => '2', 'lines' => [['product_id' => '99', 'quantity' => '1']]]);
        $quantity = $this->validate(['customer_id' => '2', 'lines' => [['product_id' => '3', 'quantity' => '0']]]);

        $this->assertSame('Produit introuvable.', $product['errors']['line_1_product']);
        $this->assertSame('Quantité : un nombre entier de 1 à 9999.', $quantity['errors']['line_1_quantity']);
    }

    public function testMergedQuantityCannotExceedTheLimit(): void
    {
        $result = $this->validate([
            'customer_id' => '2',
            'lines' => [
                ['product_id' => '3', 'quantity' => '9000'],
                ['product_id' => '3', 'quantity' => '1000'],
            ],
        ]);

        $this->assertSame(['line_2_quantity'], array_keys($result['errors']));
        $this->assertSame('Quantité totale de ce produit trop grande (9999 au plus).', $result['errors']['line_2_quantity']);
    }

    public function testNumberOfLinesIsLimited(): void
    {
        $lines = [];
        for ($i = 0; $i < OrderValidator::MAX_LINES + 5; $i++) {
            $lines[] = ['product_id' => '3', 'quantity' => '1'];
        }

        $result = $this->validate(['customer_id' => '2', 'lines' => $lines]);

        $this->assertArrayHasKey('lines', $result['errors']);
    }

    public function testNonArrayLinesAreIgnored(): void
    {
        $result = $this->validate(['customer_id' => '2', 'lines' => ['texte', 12, ['product_id' => '3', 'quantity' => '2']]]);

        $this->assertSame([], $result['errors']);
        $this->assertCount(1, $result['lines']);
    }
}
