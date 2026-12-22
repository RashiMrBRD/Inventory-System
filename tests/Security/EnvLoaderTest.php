<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Support\EnvLoader;
use PHPUnit\Framework\TestCase;

final class EnvLoaderTest extends TestCase
{
    public function testLoadsQuotedValuesAndIgnoresComments(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env-loader-');
        file_put_contents($file, "\n# comment\nENV_TEST_PLAIN=alpha\nENV_TEST_QUOTED=\"value with # hash\"\nENV_TEST_SINGLE='single value'\n");

        try {
            EnvLoader::loadFile($file);
            self::assertSame('alpha', getenv('ENV_TEST_PLAIN'));
            self::assertSame('value with # hash', getenv('ENV_TEST_QUOTED'));
            self::assertSame('single value', getenv('ENV_TEST_SINGLE'));
        } finally {
            putenv('ENV_TEST_PLAIN');
            putenv('ENV_TEST_QUOTED');
            putenv('ENV_TEST_SINGLE');
            unlink($file);
        }
    }

    public function testDoesNotOverwriteExistingEnvironmentVariables(): void
    {
        putenv('ENV_TEST_EXISTING=real');
        $file = tempnam(sys_get_temp_dir(), 'env-loader-');
        file_put_contents($file, "ENV_TEST_EXISTING=file-value\n");

        try {
            EnvLoader::loadFile($file);
            self::assertSame('real', getenv('ENV_TEST_EXISTING'));
        } finally {
            putenv('ENV_TEST_EXISTING');
            unlink($file);
        }
    }

    public function testIgnoresMalformedLines(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env-loader-');
        file_put_contents($file, "not-a-variable\n1INVALID=value\nENV_TEST_VALID=yes\n");

        try {
            EnvLoader::loadFile($file);
            self::assertFalse(getenv('1INVALID'));
            self::assertSame('yes', getenv('ENV_TEST_VALID'));
        } finally {
            putenv('ENV_TEST_VALID');
            unlink($file);
        }
    }
}
