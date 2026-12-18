<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Shell;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * The environment your login shell has, read once per run by asking the shell to print it.
 */
final class LoginEnvironment
{
    private const LOGIN_SHELL_TIMEOUT = 5;

    private const MARKER = '__DOTSNITCH_ENV__';

    /** Per-process variables that would be wrong in a child started from somewhere else. */
    private const DROPPED_VARIABLES = ['PWD', 'OLDPWD', 'SHLVL', '_'];

    /** @var ?array<string, string> */
    private ?array $variables = null;

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  Shell  $shell  must not itself depend on the PathResolver
     * @param  array<string, string>  $inherited  the environment this process started with
     */
    public function __construct(
        private readonly Shell $shell,
        private readonly array $inherited,
    ) {}

    /**
     * Falls back to the inherited environment when the login shell fails or hangs, so a broken
     * .zshrc degrades the PATH instead of stopping the run.
     *
     * @return array<string, string>
     */
    public function variables(): array
    {
        return $this->variables ??= $this->read();
    }

    /**
     * @return list<string> problems hit while reading the environment, for display
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * Runs $SHELL as a login, interactive shell so .zprofile and .zshrc both load, then dumps its env.
     * +m turns job control off. With it on, zsh makes itself the terminal's foreground group and
     * never hands it back, so the next prompt's stty stops dotsnitch with SIGTTOU. fish gets no
     * +m, since it has no such flag.
     *
     * @return array<string, string>
     */
    private function read(): array
    {
        $shell = $this->inherited['SHELL'] ?? '/bin/zsh';
        $jobControlOff = basename($shell) === 'fish' ? [] : ['+m'];

        try {
            $result = $this->shell->run(
                [$shell, ...$jobControlOff, '-lic', 'printf '.self::MARKER.'; /usr/bin/env -0'],
                self::LOGIN_SHELL_TIMEOUT,
            );
        } catch (ProcessTimedOutException) {
            $this->warnings[] = "{$shell} took over ".self::LOGIN_SHELL_TIMEOUT.'s to start; using the inherited PATH.';

            return $this->withoutDroppedVariables($this->inherited);
        }

        $markerAt = strrpos($result->output, self::MARKER);

        if (! $result->successful() || $markerAt === false) {
            $this->warnings[] = "Couldn't read the environment from {$shell}; using the inherited PATH.";

            return $this->withoutDroppedVariables($this->inherited);
        }

        // Interactive shells can print banners before the marker, so only what follows it counts.
        $variables = $this->parseNullSeparated(substr($result->output, $markerAt + strlen(self::MARKER)));

        return [...$variables, 'HOME' => $this->inherited['HOME'] ?? $variables['HOME'] ?? ''];
    }

    /**
     * @param  array<string, string>  $variables
     * @return array<string, string>
     */
    private function withoutDroppedVariables(array $variables): array
    {
        return array_diff_key($variables, array_flip(self::DROPPED_VARIABLES));
    }

    /**
     * Reads `env -0` output. Values can hold newlines, which is why it isn't split on them.
     *
     * @return array<string, string> without the DROPPED_VARIABLES
     */
    private function parseNullSeparated(string $output): array
    {
        $variables = [];

        foreach (explode("\0", $output) as $entry) {
            [$name, $value] = array_pad(explode('=', $entry, 2), 2, null);

            if ($name === '' || $value === null || in_array($name, self::DROPPED_VARIABLES, true)) {
                continue;
            }

            $variables[$name] = $value;
        }

        return $variables;
    }
}
