<?php

declare(strict_types=1);

namespace App\Security;

final class PasswordPolicy
{
    public const MINIMUM_LENGTH = 12;

    private const COMMON_PASSWORDS = [
        'password',
        'passwordpassword',
        'admin',
        'admin123',
        'adminadminadmin',
        'inventory',
        'inventorysystem',
        'qwertyqwerty',
        'letmeinletmein',
    ];

    /** @return array{valid:bool,message:string} */
    public static function validate(string $password): array
    {
        if (mb_strlen($password) < self::MINIMUM_LENGTH) {
            return [
                'valid' => false,
                'message' => 'Password must be at least ' . self::MINIMUM_LENGTH . ' characters long',
            ];
        }

        if (in_array(mb_strtolower($password), self::COMMON_PASSWORDS, true)) {
            return [
                'valid' => false,
                'message' => 'Password is too common; choose a unique passphrase',
            ];
        }

        return [
            'valid' => true,
            'message' => 'Password meets the current policy',
        ];
    }
}
