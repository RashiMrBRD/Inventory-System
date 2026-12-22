<?php
/**
 * Application Configuration File
 * This file contains general application settings
 */

// Suppress deprecation warnings for vendor libraries (PHP 8.5 compatibility)
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

if (!function_exists('isPrivateIP')) {
    /**
     * Check if an IP address is in a private range
     * @param string $ip The IP address to check
     * @param array $ranges Array of CIDR ranges (e.g., ['10.0.0.0/8', '172.16.0.0/12'])
     * @return bool True if IP is in any of the ranges
     */
    function isPrivateIP($ip, $ranges = []) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }

        $ipLong = ip2long($ip);
        if ($ipLong === false) {
            return false;
        }

        foreach ($ranges as $range) {
            $parts = explode('/', $range);
            $network = $parts[0];
            $mask = isset($parts[1]) ? (int)$parts[1] : 32;
            
            // Validate mask is in valid range
            if ($mask < 0 || $mask > 32) {
                continue;
            }
            
            $networkLong = ip2long($network);
            $maskLong = $mask === 0 ? 0 : (-1 << (32 - $mask));

            if (($ipLong & $maskLong) === ($networkLong & $maskLong)) {
                return true;
            }
        }

        return false;
    }
}

if (!function_exists('isHostAllowed')) {
    /**
     * Check if a host is allowed to access sensitive endpoints
     * @param string $host The host to check
     * @param array $config The access control configuration
     * @return bool True if host is allowed
     */
    function isHostAllowed($host, $config) {
        $hostOnly = parse_url('http://' . $host, PHP_URL_HOST) ?: $host;

        // Check if it's in allowed hosts list
        if (in_array($hostOnly, $config['allowed_hosts'], true)) {
            return true;
        }

        // Check if it's a private IP
        if (isPrivateIP($hostOnly, $config['private_ip_ranges'])) {
            return true;
        }

        return false;
    }
}

$csvEnv = static function (string $name): array {
    return array_values(array_filter(array_map('trim', explode(',', (string)(getenv($name) ?: '')))));
};

$appSettingsFile = dirname(__DIR__) . '/var/app-settings.json';
$appSettings = [];
if (is_file($appSettingsFile)) {
    $decodedSettings = json_decode((string)file_get_contents($appSettingsFile), true);
    if (is_array($decodedSettings)) {
        $appSettings = $decodedSettings;
    }
}

$appSettingBool = static function (string $key, bool $default) use ($appSettings): bool {
    return array_key_exists($key, $appSettings) ? (bool)$appSettings[$key] : $default;
};

$envBool = static function (string $name, bool $default): bool {
    $value = getenv($name);
    if ($value === false || $value === '') {
        return $default;
    }
    return filter_var($value, FILTER_VALIDATE_BOOLEAN);
};

$appDomain = trim((string)(getenv('APP_DOMAIN') ?: ''));
$trustedHosts = $csvEnv('TRUSTED_HOSTS');
foreach (['localhost', '127.0.0.1', '::1', $appDomain] as $defaultHost) {
    if ($defaultHost !== '' && !in_array($defaultHost, $trustedHosts, true)) {
        $trustedHosts[] = $defaultHost;
    }
}

return [
    'app_name' => 'Inventory Management System',
    'app_version' => '0.5.0',
    'environment' => getenv('APP_ENV') ?: 'development',
    'debug' => getenv('APP_DEBUG') === 'true',
    'timezone' => 'UTC',
    
    'session' => [
        'lifetime' => 120, // minutes
        'cookie_name' => 'inventory_session',
        'cookie_secure' => getenv('APP_ENV') === 'production',
        'cookie_httponly' => true
    ],
    
    'cors' => [
        'allowed_origins' => $csvEnv('CORS_ALLOWED_ORIGINS'),
        'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
        'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-Token', 'X-Auth-Form-Request']
    ],
    
    'api' => [
        'version' => 'v1',
        'rate_limit' => [
            'enabled' => true,
            'max_requests' => 100,
            'per_minutes' => 60
        ]
    ],

    // Network security / proxy awareness
    'security' => [
        'trusted_proxies' => $csvEnv('TRUSTED_PROXIES'),
        'trusted_hosts' => $trustedHosts,
        'demo_mode' => $envBool('APP_DEMO_MODE', false),
        'allow_registration' => $appSettingBool('allow_registration', $envBool('ALLOW_REGISTRATION', false)),
        'allow_invitations' => $appSettingBool('allow_invitations', $envBool('ALLOW_INVITATIONS', true)),

        // Access control for loader endpoints. Private ranges are not trusted
        // implicitly; deployments must opt in through PRIVATE_HOST_RANGES.
        'access_control' => [
            'allowed_hosts' => $trustedHosts,
            'private_ip_ranges' => $csvEnv('PRIVATE_HOST_RANGES')
        ]
    ],
    
    'mail' => [
        'driver' => getenv('MAIL_DRIVER') ?: null, // smtp, sendmail, mailgun, etc
        'host' => getenv('MAIL_HOST') ?: null,
        'port' => getenv('MAIL_PORT') ?: 587,
        'username' => getenv('MAIL_USERNAME') ?: null,
        'password' => getenv('MAIL_PASSWORD') ?: null,
        'encryption' => getenv('MAIL_ENCRYPTION') ?: 'tls',
        'from' => [
            'address' => getenv('MAIL_FROM_ADDRESS') ?: 'noreply@inventory.local',
            'name' => getenv('MAIL_FROM_NAME') ?: 'Inventory Management System'
        ]
    ],

    // Asset proxy configuration
    'assets' => [
        // ASSET_SIGNING_KEY is required and must contain at least 32 characters.
        'signing_key' => getenv('ASSET_SIGNING_KEY') ?: null
    ]
];
