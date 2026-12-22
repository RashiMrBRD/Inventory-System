<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Small mutable subset of application settings stored as data, never as PHP source.
 */
final class AppSettingsService
{
    private string $path;

    public function __construct(?string $path = null)
    {
        $this->path = $path ?? dirname(__DIR__, 2) . '/var/app-settings.json';
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $decoded = json_decode((string)file_get_contents($this->path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string,bool> $values */
    public function replaceBooleans(array $values): void
    {
        $settings = $this->all();
        foreach ($values as $key => $value) {
            if (preg_match('/^[a-z][a-z0-9_]{1,60}$/', $key) !== 1) {
                throw new RuntimeException('Invalid application setting name');
            }
            $settings[$key] = $value;
        }

        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create application settings directory');
        }

        $temporary = $this->path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write application settings');
        }
        chmod($temporary, 0660);

        if (!rename($temporary, $this->path)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to activate application settings');
        }
    }
}
