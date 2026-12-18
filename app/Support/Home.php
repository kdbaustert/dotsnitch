<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * HOME and the paths under it, read from an environment such as getenv().
 */
final class Home
{
    /**
     * HOME, without a trailing slash.
     *
     * @param  array<string, string>  $environment
     *
     * @throws RuntimeException when HOME is unset or empty
     */
    public static function in(array $environment): string
    {
        $home = $environment['HOME'] ?? '';

        return $home !== '' ? rtrim($home, '/') : throw new RuntimeException('HOME is not set');
    }

    /**
     * XDG_CONFIG_HOME, or ~/.config. Set but empty counts as unset, as the XDG spec has it.
     *
     * @param  array<string, string>  $environment
     */
    public static function configDir(array $environment, string $home): string
    {
        $configHome = $environment['XDG_CONFIG_HOME'] ?? '';

        return $configHome !== '' ? rtrim($configHome, '/') : "{$home}/.config";
    }

    /**
     * Fills in a leading ~ that stands for $home. ~name, another user's home, stays as it is.
     */
    public static function expand(string $path, string $home): string
    {
        return $path === '~' || str_starts_with($path, '~/') ? $home.substr($path, 1) : $path;
    }
}
