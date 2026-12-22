<?php

namespace App\Helper;

class CsrfHelper
{
    private const DEFAULT_SESSION_KEY = '_csrf_token';

    public static function getToken(string $sessionKey = self::DEFAULT_SESSION_KEY): string
    {
        SessionHelper::start();

        $token = $_SESSION[$sessionKey] ?? '';
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            $_SESSION[$sessionKey] = $token;
        }

        return $token;
    }

    public static function validate(?string $token, string $sessionKey = self::DEFAULT_SESSION_KEY): bool
    {
        SessionHelper::start();

        $expected = $_SESSION[$sessionKey] ?? '';
        if (!is_string($expected) || $expected === '' || !is_string($token) || $token === '') {
            return false;
        }

        return hash_equals($expected, $token);
    }

    public static function isUnsafeMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /**
     * Validate a token supplied through a POST field or a same-origin AJAX header.
     */
    public static function validateRequest(string $sessionKey = self::DEFAULT_SESSION_KEY): bool
    {
        $token = $_POST['csrf_token']
            ?? $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? $_SERVER['HTTP_X_CSRFTOKEN']
            ?? null;

        if (!is_string($token)) {
            return false;
        }

        return self::validate($token, $sessionKey);
    }

    public static function rotate(string $sessionKey = self::DEFAULT_SESSION_KEY): string
    {
        SessionHelper::start();

        $token = bin2hex(random_bytes(32));
        $_SESSION[$sessionKey] = $token;

        return $token;
    }

    public static function clear(string $sessionKey = self::DEFAULT_SESSION_KEY): void
    {
        SessionHelper::start();

        unset($_SESSION[$sessionKey]);
    }

    public static function setTokenCookie(string $cookieName = 'csrf_token', ?string $token = null): void
    {
        $token = $token ?? self::getToken();

        $appConfig = require dirname(__DIR__, 2) . '/config/app.php';
        $isSecure = SessionHelper::isSecureRequest() || (bool)($appConfig['session']['cookie_secure'] ?? false);

        setcookie($cookieName, $token, [
            'expires' => 0,
            'path' => '/',
            'secure' => $isSecure,
            'httponly' => false,
            'samesite' => 'Lax',
        ]);
    }
}
