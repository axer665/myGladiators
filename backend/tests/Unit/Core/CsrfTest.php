<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Csrf;
use App\Core\Session\ArraySession;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    public function testTokenIsStablePerSession(): void
    {
        $csrf = new Csrf(new ArraySession());

        $token = $csrf->token();

        self::assertSame(64, strlen($token));
        self::assertSame($token, $csrf->token());
    }

    public function testValidation(): void
    {
        $csrf = new Csrf(new ArraySession());
        $token = $csrf->token();

        self::assertTrue($csrf->isValid($token));
        self::assertFalse($csrf->isValid('wrong'));
        self::assertFalse($csrf->isValid(''));
        self::assertFalse($csrf->isValid(null));
    }

    public function testNoTokenInSessionNeverValidates(): void
    {
        $csrf = new Csrf(new ArraySession());

        self::assertFalse($csrf->isValid(''));
    }

    public function testRegenerateInvalidatesOldToken(): void
    {
        $csrf = new Csrf(new ArraySession());
        $old = $csrf->token();

        $new = $csrf->regenerate();

        self::assertNotSame($old, $new);
        self::assertFalse($csrf->isValid($old));
        self::assertTrue($csrf->isValid($new));
    }
}
