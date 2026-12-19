<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One `defaults write` line of a setup script, as DefaultsScript read it.
 */
final readonly class DefaultsWrite
{
    /**
     * @param  ?string  $type  the type flag, such as -int, or null for none
     * @param  string  $value  with the quotes off and $HOME filled in
     * @param  list<string>  $command  the line as a command to run
     * @param  string  $script  the script's file name
     * @param  int  $line  0-based
     * @param  string  $text  the line as it is in the script
     */
    public function __construct(
        public string $domain,
        public string $key,
        public ?string $type,
        public string $value,
        public array $command,
        public string $script,
        public string $path,
        public int $line,
        public string $text,
    ) {}
}
