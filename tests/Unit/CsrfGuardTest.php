<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\CsrfGuard;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArraySession;

class CsrfGuardTest extends TestCase
{
    public function testTokenIsCreatedOnceAndReused(): void
    {
        $guard = new CsrfGuard(new ArraySession());

        $first = $guard->token();

        $this->assertSame(64, strlen($first));
        $this->assertSame($first, $guard->token());
    }

    public function testTokenDiffersBetweenSessions(): void
    {
        $a = (new CsrfGuard(new ArraySession()))->token();
        $b = (new CsrfGuard(new ArraySession()))->token();

        $this->assertNotSame($a, $b);
    }

    public function testSubmittedTokenIsValidWhenIdentical(): void
    {
        $guard = new CsrfGuard(new ArraySession());

        $this->assertTrue($guard->isValid($guard->token()));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function badTokenProvider(): array
    {
        return [
            'absent' => [null],
            'vide' => [''],
            'faux' => ['deadbeef'],
            'tableau' => [['x']],
            'nombre' => [123],
        ];
    }

    /**
     * @dataProvider badTokenProvider
     *
     * @param mixed $submitted
     */
    public function testBadSubmittedTokenIsRejected($submitted): void
    {
        $guard = new CsrfGuard(new ArraySession());
        $guard->token();

        $this->assertFalse($guard->isValid($submitted));
    }

    public function testNothingIsValidWhenSessionHasNoToken(): void
    {
        $guard = new CsrfGuard(new ArraySession());

        $this->assertFalse($guard->isValid(''));
        $this->assertFalse($guard->isValid('abc'));
    }

    public function testTokenFromAnotherSessionIsRejected(): void
    {
        $other = (new CsrfGuard(new ArraySession()))->token();
        $guard = new CsrfGuard(new ArraySession());
        $guard->token();

        $this->assertFalse($guard->isValid($other));
    }
}
