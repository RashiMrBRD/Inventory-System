<?php

declare(strict_types=1);

namespace App\Tests\Helper;

use App\Helper\CsrfHelper;
use PHPUnit\Framework\TestCase;

final class CsrfHelperTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetSession();
    }

    protected function tearDown(): void
    {
        $_POST = [];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
        $this->resetSession();
    }

    public function testUnsafeMethodClassificationCoversStateChangingMethods(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            self::assertTrue(CsrfHelper::isUnsafeMethod($method), $method);
        }

        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE'] as $method) {
            self::assertFalse(CsrfHelper::isUnsafeMethod($method), $method);
        }
    }

    public function testValidateRequestAcceptsMatchingPostToken(): void
    {
        $token = CsrfHelper::getToken();
        $_POST['csrf_token'] = $token;

        self::assertTrue(CsrfHelper::validateRequest());
    }

    public function testValidateRequestAcceptsMatchingHeaderToken(): void
    {
        $token = CsrfHelper::getToken();
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;

        self::assertTrue(CsrfHelper::validateRequest());
    }

    public function testValidateRequestRejectsMissingAndIncorrectTokens(): void
    {
        CsrfHelper::getToken();

        self::assertFalse(CsrfHelper::validateRequest());

        $_POST['csrf_token'] = str_repeat('0', 64);
        self::assertFalse(CsrfHelper::validateRequest());
    }

    private function resetSession(): void
    {
        self::assertSame(PHP_SESSION_ACTIVE, session_status(), 'tests/bootstrap.php must start the test session');
        $_SESSION = [];
    }
}
