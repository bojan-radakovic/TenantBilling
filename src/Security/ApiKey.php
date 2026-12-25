<?php

declare(strict_types=1);

namespace App\Security;

final class ApiKey
{
    public static function generate(string $prefix): string
    {
        return $prefix.bin2hex(random_bytes(32));
    }

    /** A fast hash is enough: the key has 256 random bits, so nobody can guess it as one can a password. */
    public static function hash(#[\SensitiveParameter] string $key): string
    {
        return hash('sha256', $key);
    }
}
