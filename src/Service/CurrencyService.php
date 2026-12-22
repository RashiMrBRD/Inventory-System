<?php

namespace App\Service;

use App\Helper\ClientIpHelper;

/**
 * Currency Service
 * Handles currency detection, conversion, and formatting
 */
class CurrencyService
{
    // Comprehensive currency list with symbols
    private static $currencies = [
        'PHP' => ['name' => 'Philippine Peso', 'symbol' => '₱', 'country' => 'Philippines'],
        'USD' => ['name' => 'US Dollar', 'symbol' => '$', 'country' => 'United States'],
        'EUR' => ['name' => 'Euro', 'symbol' => '€', 'country' => 'European Union'],
        'GBP' => ['name' => 'British Pound', 'symbol' => '£', 'country' => 'United Kingdom'],
        'JPY' => ['name' => 'Japanese Yen', 'symbol' => '¥', 'country' => 'Japan'],
        'CNY' => ['name' => 'Chinese Yuan', 'symbol' => '¥', 'country' => 'China'],
        'AUD' => ['name' => 'Australian Dollar', 'symbol' => 'A$', 'country' => 'Australia'],
        'CAD' => ['name' => 'Canadian Dollar', 'symbol' => 'C$', 'country' => 'Canada'],
        'CHF' => ['name' => 'Swiss Franc', 'symbol' => 'CHF', 'country' => 'Switzerland'],
        'INR' => ['name' => 'Indian Rupee', 'symbol' => '₹', 'country' => 'India'],
        'SGD' => ['name' => 'Singapore Dollar', 'symbol' => 'S$', 'country' => 'Singapore'],
        'MYR' => ['name' => 'Malaysian Ringgit', 'symbol' => 'RM', 'country' => 'Malaysia'],
        'THB' => ['name' => 'Thai Baht', 'symbol' => '฿', 'country' => 'Thailand'],
        'IDR' => ['name' => 'Indonesian Rupiah', 'symbol' => 'Rp', 'country' => 'Indonesia'],
        'VND' => ['name' => 'Vietnamese Dong', 'symbol' => '₫', 'country' => 'Vietnam'],
        'KRW' => ['name' => 'South Korean Won', 'symbol' => '₩', 'country' => 'South Korea'],
        'HKD' => ['name' => 'Hong Kong Dollar', 'symbol' => 'HK$', 'country' => 'Hong Kong'],
        'NZD' => ['name' => 'New Zealand Dollar', 'symbol' => 'NZ$', 'country' => 'New Zealand'],
        'SEK' => ['name' => 'Swedish Krona', 'symbol' => 'kr', 'country' => 'Sweden'],
        'NOK' => ['name' => 'Norwegian Krone', 'symbol' => 'kr', 'country' => 'Norway'],
        'DKK' => ['name' => 'Danish Krone', 'symbol' => 'kr', 'country' => 'Denmark'],
        'MXN' => ['name' => 'Mexican Peso', 'symbol' => 'Mex$', 'country' => 'Mexico'],
        'BRL' => ['name' => 'Brazilian Real', 'symbol' => 'R$', 'country' => 'Brazil'],
        'ZAR' => ['name' => 'South African Rand', 'symbol' => 'R', 'country' => 'South Africa'],
        'AED' => ['name' => 'UAE Dirham', 'symbol' => 'د.إ', 'country' => 'UAE'],
        'SAR' => ['name' => 'Saudi Riyal', 'symbol' => '﷼', 'country' => 'Saudi Arabia'],
    ];

    // Country to currency mapping
    private static $countryToCurrency = [
        'PH' => 'PHP', 'US' => 'USD', 'GB' => 'GBP', 'JP' => 'JPY',
        'CN' => 'CNY', 'AU' => 'AUD', 'CA' => 'CAD', 'CH' => 'CHF',
        'IN' => 'INR', 'SG' => 'SGD', 'MY' => 'MYR', 'TH' => 'THB',
        'ID' => 'IDR', 'VN' => 'VND', 'KR' => 'KRW', 'HK' => 'HKD',
        'NZ' => 'NZD', 'SE' => 'SEK', 'NO' => 'NOK', 'DK' => 'DKK',
        'MX' => 'MXN', 'BR' => 'BRL', 'ZA' => 'ZAR', 'AE' => 'AED',
        'SA' => 'SAR',
    ];

    /**
     * Get all available currencies
     */
    public static function getAllCurrencies()
    {
        return self::$currencies;
    }

    /**
     * Get currency info by code
     */
    public static function getCurrency($code)
    {
        return self::$currencies[$code] ?? null;
    }

    /**
     * Get currency symbol
     */
    public static function getSymbol($code)
    {
        $code = strtoupper((string)$code);
        if (isset(self::$currencies[$code])) {
            return self::$currencies[$code]['symbol'];
        }

        // Currency values can come from historical records. Never reflect
        // arbitrary strings as markup-bearing "symbols"; preserve only a short
        // code-shaped value and use a neutral sign otherwise.
        if (preg_match('/^[A-Z0-9._-]{1,12}$/', $code)) {
            return $code;
        }

        return '¤';
    }

    public static function isValidCurrency($code): bool
    {
        return is_string($code) && isset(self::$currencies[strtoupper($code)]);
    }

    /**
     * Detect currency without sending visitor IP addresses to third-party geolocation services.
     *
     * When the application is behind a trusted Cloudflare proxy, Cloudflare's country header can
     * be used because Cloudflare already terminates the client connection. Otherwise the browser
     * locale is used as a low-precision fallback.
     */
    public static function detectCurrencyFromIP($ip = null)
    {
        $ip = $ip ?? self::getClientIP();
        $countryCode = self::getTrustedCloudflareCountryCode();
        if ($countryCode === null && !self::isLocalIP($ip)) {
            $countryCode = self::countryCodeFromAcceptLanguage($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
        }

        if ($countryCode !== null && isset(self::$countryToCurrency[$countryCode])) {
            return self::$countryToCurrency[$countryCode];
        }

        return 'PHP'; // Default to Philippine Peso
    }

    /**
     * Get client IP address without trusting spoofable forwarding headers.
     */
    private static function getClientIP()
    {
        $appConfig = require __DIR__ . '/../../config/app.php';
        return ClientIpHelper::resolve($_SERVER, $appConfig['security']['trusted_proxies'] ?? []);
    }

    /**
     * Check if IP is local/private/reserved.
     */
    private static function isLocalIP($ip)
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private static function getTrustedCloudflareCountryCode(): ?string
    {
        $appConfig = require __DIR__ . '/../../config/app.php';
        $remoteAddr = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remoteAddr === '' || !ClientIpHelper::isTrustedProxy($remoteAddr, $appConfig['security']['trusted_proxies'] ?? [])) {
            return null;
        }

        $countryCode = strtoupper(trim((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
        return preg_match('/^[A-Z]{2}$/', $countryCode) === 1 ? $countryCode : null;
    }

    private static function countryCodeFromAcceptLanguage(string $acceptLanguage): ?string
    {
        foreach (explode(',', $acceptLanguage) as $localePart) {
            $locale = trim((string)explode(';', $localePart, 2)[0]);
            if (preg_match('/^[A-Za-z]{2,3}[-_]([A-Za-z]{2})\b/', $locale, $matches) === 1) {
                return strtoupper($matches[1]);
            }
        }

        return null;
    }

    /**
     * Format amount with currency
     */
    public static function format($amount, $currency = 'PHP', $decimals = 2)
    {
        $symbol = self::getSymbol($currency);
        $formatted = number_format($amount, $decimals);
        
        // Place symbol before or after based on currency
        $symbolAfter = ['PHP', 'THB', 'VND', 'IDR'];
        
        if (in_array($currency, $symbolAfter)) {
            return "{$symbol}{$formatted}";
        } else {
            return "{$symbol}{$formatted}";
        }
    }

    /**
     * Get exchange rate (placeholder - implement with real API)
     */
    public static function getExchangeRate($from, $to)
    {
        // TODO: Implement with real exchange rate API
        // For now, return 1.0
        return 1.0;
    }

    /**
     * Convert amount between currencies
     */
    public static function convert($amount, $from, $to)
    {
        if ($from === $to) {
            return $amount;
        }

        $rate = self::getExchangeRate($from, $to);
        return $amount * $rate;
    }
}
