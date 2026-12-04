<?php

declare(strict_types=1);

namespace App\Support\AppSettings;

/** Captures the source while Laravel builds config, including for config:cache. */
final class RuntimeConfigOrigin
{
    public static function capture(array &$origins, string $key, string $name, mixed $default = null): mixed
    {
        $missing = new \stdClass;
        $value = env($name, $missing);
        if ($value === $missing) {
            $origins[$key] = $default === null ? 'absent' : 'default';

            return $default;
        }

        $origins[$key] = $value === null ? 'absent' : 'env';

        return $value;
    }
}
