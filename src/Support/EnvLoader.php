<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Minimal dotenv reader for deployments that do not inject environment variables.
 * Existing process environment variables always take precedence.
 */
final class EnvLoader
{
    public static function loadFile(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $parsed = self::parseLine($line);
            if ($parsed === null) {
                continue;
            }

            [$key, $value] = $parsed;
            if (getenv($key) !== false) {
                continue;
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }

    /** @return array{0:string,1:string}|null */
    private static function parseLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            return null;
        }

        if (str_starts_with($line, 'export ')) {
            $line = trim(substr($line, 7));
        }

        $equalsPosition = strpos($line, '=');
        if ($equalsPosition === false) {
            return null;
        }

        $key = trim(substr($line, 0, $equalsPosition));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) !== 1) {
            return null;
        }

        $value = trim(substr($line, $equalsPosition + 1));
        if (strlen($value) >= 2 && $value[0] === '"' && substr($value, -1) === '"') {
            $value = strtr(substr($value, 1, -1), [
                '\\n' => "\n",
                '\\r' => "\r",
                '\\t' => "\t",
                '\\"' => '"',
                '\\$' => '$',
                '\\\\' => '\\',
            ]);
        } elseif (strlen($value) >= 2 && $value[0] === "'" && substr($value, -1) === "'") {
            $value = substr($value, 1, -1);
        } else {
            $value = trim((string)preg_replace('/\s+#.*$/', '', $value));
        }

        if (str_contains($value, "\0")) {
            return null;
        }

        return [$key, $value];
    }
}
