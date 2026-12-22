<?php

namespace App\Helper;

/**
 * Session Helper
 * Centralized session management to prevent duplicate session_start() calls
 */
class SessionHelper
{
    /**
     * Start session if not already started
     * 
     * @return bool True if session was started, false if already active
     */
    public static function start(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            $appConfig = require __DIR__ . '/../../config/app.php';
            $secure = self::isSecureRequest() || (bool)($appConfig['session']['cookie_secure'] ?? false);

            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');
            ini_set('session.cookie_httponly', '1');
            ini_set('session.cookie_samesite', 'Lax');
            ini_set('session.cookie_secure', $secure ? '1' : '0');

            if (session_name() !== 'INVENTORY_SESSION') {
                session_name('INVENTORY_SESSION');
            }

            session_set_cookie_params(self::secureCookieParameters($secure));
            session_start();
            return true;
        }
        return false;
    }

    /**
     * Check if session is active
     * 
     * @return bool
     */
    public static function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * Set flash message
     * 
     * @param string $message
     * @param string $type success|error|warning|info
     */
    public static function setFlash(string $message, string $type = 'success'): void
    {
        self::start();
        $_SESSION['flash_message'] = $message;
        $_SESSION['flash_type'] = $type;
    }

    /**
     * Get and clear flash message
     * 
     * @return array|null ['message' => string, 'type' => string] or null
     */
    public static function getFlash(): ?array
    {
        self::start();
        
        if (isset($_SESSION['flash_message'])) {
            $flash = [
                'message' => $_SESSION['flash_message'],
                'type' => $_SESSION['flash_type'] ?? 'info'
            ];
            
            unset($_SESSION['flash_message'], $_SESSION['flash_type']);
            
            return $flash;
        }
        
        return null;
    }

    /**
     * Check if user is logged in
     * 
     * @return bool
     */
    public static function isLoggedIn(): bool
    {
        self::start();
        return isset($_SESSION['user_id']);
    }

    /**
     * Get current user ID
     * 
     * @return string|null
     */
    public static function getUserId(): ?string
    {
        self::start();
        return $_SESSION['user_id'] ?? null;
    }

    /**
     * Get session value
     * 
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public static function get(string $key, $default = null)
    {
        self::start();
        return $_SESSION[$key] ?? $default;
    }

    /**
     * Set session value
     * 
     * @param string $key
     * @param mixed $value
     */
    public static function set(string $key, $value): void
    {
        self::start();
        $_SESSION[$key] = $value;
    }

    /**
     * Determine whether an idle timeout has elapsed.
     */
    public static function isIdleTimeoutExpired(?int $lastActivity, int $timeoutSeconds, ?int $now = null): bool
    {
        if ($lastActivity === null || $lastActivity <= 0) {
            return true;
        }

        $now = $now ?? time();
        return ($now - $lastActivity) > $timeoutSeconds;
    }

    /**
     * @return array{lifetime:int,path:string,domain:string,secure:bool,httponly:bool,samesite:string}
     */
    public static function secureCookieParameters(bool $secure): array
    {
        return [
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * @param list<string>|null $trustedProxies Exact proxy IPs/CIDRs; null loads application configuration
     */
    public static function isSecureRequest(?array $trustedProxies = null, ?string $remoteAddr = null): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }

        $forwardedProto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($forwardedProto !== 'https') {
            return false;
        }

        if ($trustedProxies === null) {
            $appConfig = require __DIR__ . '/../../config/app.php';
            $trustedProxies = $appConfig['security']['trusted_proxies'] ?? [];
        }

        $remoteAddr = $remoteAddr ?? (string)($_SERVER['REMOTE_ADDR'] ?? '');
        return $remoteAddr !== '' && ClientIpHelper::isTrustedProxy($remoteAddr, $trustedProxies);
    }

    /**
     * Destroy session
     */
    public static function destroy(): void
    {
        if (self::isActive()) {
            session_destroy();
        }
    }
}
