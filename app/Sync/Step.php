<?php

declare(strict_types=1);

namespace App\Sync;

use App\Contracts\Shell;
use Closure;
use RuntimeException;

/**
 * One command or file edit from a decision. --dry-run prints the description and never calls run.
 */
final readonly class Step
{
    /**
     * @param  string  $description  the exact command, or the edit and file name
     * @param  Closure(): array<string, mixed>  $run  returns what it changed, in one of SyncLog's shapes; throws RuntimeException when the step fails
     */
    public function __construct(
        public string $description,
        public Closure $run,
    ) {}

    /**
     * Runs $command and logs it as a command, with $undo and its environment when there's one.
     *
     * @param  list<string>  $command
     * @param  ?int  $timeout  seconds, the same default Shell has
     * @param  array<string, string>  $environment  for the command, and for $undo later
     * @param  list<list<string>>  $undo  what `undo --packages` runs to take it back; empty when nothing can
     */
    public static function command(Shell $shell, array $command, ?int $timeout = 120, array $environment = [], array $undo = []): self
    {
        return new self(self::commandLine($command), function () use ($shell, $command, $timeout, $environment, $undo) {
            $result = $shell->run($command, $timeout, $environment);

            if (! $result->successful()) {
                throw new RuntimeException(trim($result->errorOutput) ?: trim($result->output) ?: "Exited with code {$result->exitCode}");
            }

            return $undo === []
                ? ['kind' => 'command', 'command' => $command]
                : ['kind' => 'command', 'command' => $command, 'undo' => $undo, 'environment' => $environment];
        });
    }

    /**
     * The command as you'd type it, quoting only what needs it.
     *
     * @param  list<string>  $command
     */
    public static function commandLine(array $command): string
    {
        return implode(' ', array_map(
            fn (string $argument) => preg_match('/^[\w.\/:@=+-]+$/', $argument) ? $argument : escapeshellarg($argument),
            $command,
        ));
    }
}
