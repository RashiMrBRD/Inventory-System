<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\PasswordPolicy;
use PHPUnit\Framework\TestCase;

final class PasswordPolicyTest extends TestCase
{
    public function testRejectsPasswordsShorterThanTwelveCharacters(): void
    {
        $result = PasswordPolicy::validate('Short123!');

        self::assertFalse($result['valid']);
        self::assertStringContainsString('12 characters', $result['message']);
    }

    public function testAcceptsLongPassphraseWithoutRequiringCompositionRules(): void
    {
        self::assertTrue(PasswordPolicy::validate('correct horse battery staple')['valid']);
    }

    public function testRejectsWellKnownPasswordsEvenWhenLong(): void
    {
        self::assertFalse(PasswordPolicy::validate('passwordpassword')['valid']);
        self::assertFalse(PasswordPolicy::validate('adminadminadmin')['valid']);
    }
}
