<?php

declare(strict_types=1);

namespace App\Commands\Concerns;

use LaravelZero\Framework\Commands\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;

/**
 * Reads the --checks option that status, sync and outdated share.
 *
 * @mixin Command
 */
trait ReadsChecksOption
{
    /**
     * @param  list<string>  $known  every check's key, which the errors list
     * @return list<string> the keys --checks names
     *
     * @throws InvalidArgumentException for no keys or an unknown key
     */
    private function checkKeysFromOption(array $known): array
    {
        $keys = array_values(array_filter(array_map(trim(...), explode(',', $this->option('checks')))));
        $unknown = array_diff($keys, $known);

        if ($keys === []) {
            throw new InvalidArgumentException('--checks needs at least one check. Checks: '.implode(', ', $known).'.');
        }

        if ($unknown !== []) {
            throw new InvalidArgumentException('Unknown check "'.implode('", "', $unknown).'" in --checks. Checks: '.implode(', ', $known).'.');
        }

        return $keys;
    }
}
