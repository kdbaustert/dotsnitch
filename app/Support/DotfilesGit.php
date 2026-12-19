<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\Shell;
use App\Data\ProcessResult;

/**
 * The git commands sync runs on the dotfiles repo for its own commits. The repo can be a folder
 * inside a bigger checkout, so every path is relative to $root, not to the top of the checkout.
 */
final readonly class DotfilesGit
{
    /**
     * @param  string  $root  the dotfiles folder, with symlinks resolved
     * @param  string  $git  the git binary
     */
    public function __construct(
        public string $root,
        private string $git,
        private Shell $shell,
    ) {}

    /**
     * Files with changes nobody committed. A repo with no commit yet has none.
     *
     * @return ?list<string> paths relative to $root, null when $root isn't inside a git checkout
     */
    public function uncommittedFiles(): ?array
    {
        // Asks git, since the dotfiles can be a folder inside a bigger checkout with no .git of its own.
        if (! $this->run(['rev-parse', '--is-inside-work-tree'])->successful()) {
            return null;
        }

        $diff = $this->run(['diff', '--name-only', '--relative', '-z', 'HEAD']);

        return $diff->successful() ? array_values(array_filter(explode("\0", $diff->output))) : [];
    }

    /**
     * git status --short for $paths. Not diff --stat, which leaves out a file the sync created.
     *
     * @param  list<string>  $paths  relative to $root
     */
    public function status(array $paths): string
    {
        return rtrim($this->run(['status', '--short', '--untracked-files=all', '--', ...$paths])->output);
    }

    /**
     * Adds and commits only $paths, so anything else already staged stays out of the commit.
     *
     * @param  list<string>  $paths  relative to $root
     * @return ?string the git error, such as "git add: ...", null when it committed
     */
    public function commit(array $paths, string $message): ?string
    {
        foreach ([['add', '--', ...$paths], ['commit', '-m', $message, '--', ...$paths]] as $arguments) {
            $result = $this->run($arguments);

            if (! $result->successful()) {
                // stdout first, since git commit prints "nothing to commit" there.
                return "git {$arguments[0]}: ".(trim($result->errorOutput) ?: trim($result->output) ?: $result->error());
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(array $arguments): ProcessResult
    {
        return $this->shell->run([$this->git, '-C', $this->root, ...$arguments]);
    }
}
