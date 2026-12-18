<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\Link;

/**
 * Reads the symlinks the GNU Stow packages in a dotfiles repo would make.
 */
final class StowLinks
{
    /** Names Stow skips anywhere in a package, plus Finder's litter. */
    private const STOW_IGNORED = ['.git', '.gitignore', '.gitmodules', '.DS_Store'];

    /** File names Stow skips at the top of a package. */
    private const STOW_IGNORED_AT_TOP = '/^(README|LICENSE|COPYING)/';

    /** Stow's --dotfiles prefix, which becomes a leading dot. */
    private const STOW_DOT_PREFIX = 'dot-';

    /**
     * @param  string  $root  the dotfiles repo, symlinks resolved
     * @param  callable(string, string): string  $expand  turns a path and its base folder into an absolute path
     */
    public function __construct(
        private readonly string $root,
        private readonly mixed $expand,
    ) {}

    /**
     * Each Stow package's files, linked one by one. A package is a top-level folder holding
     * something that starts with a dot, or with "dot-" when .stowrc has --dotfiles.
     *
     * @return list<Link>
     */
    public function links(): array
    {
        [$target, $dotfiles] = $this->stowOptions();
        $links = [];

        foreach (scandir($this->root) ?: [] as $name) {
            $package = "{$this->root}/{$name}";

            if (str_starts_with($name, '.') || is_link($package) || ! is_dir($package) || ! $this->isStowPackage($package, $dotfiles)) {
                continue;
            }

            foreach ($this->filesIn($package) as $relative) {
                $links[] = new Link("{$package}/{$relative}", $target.'/'.$this->stowName($relative, $dotfiles));
            }
        }

        return $links;
    }

    /**
     * Reads --target and --dotfiles from the repo's .stowrc. Without a target, Stow links into
     * the folder above the repo.
     *
     * @return array{string, bool} the target folder, and whether dot- means a dot
     */
    private function stowOptions(): array
    {
        $stowrc = "{$this->root}/.stowrc";
        $words = is_readable($stowrc) ? preg_split('/\s+/', (string) file_get_contents($stowrc), -1, PREG_SPLIT_NO_EMPTY) ?: [] : [];
        $target = dirname($this->root);

        foreach ($words as $index => $word) {
            if (str_starts_with($word, '--target=')) {
                $target = ($this->expand)(substr($word, strlen('--target=')), $this->root);
            } elseif ($word === '-t' && isset($words[$index + 1])) {
                $target = ($this->expand)($words[$index + 1], $this->root);
            }
        }

        return [$target, in_array('--dotfiles', $words, true)];
    }

    /**
     * Holds an entry that would become a dotfile in the target. A submodule or nested repo never
     * counts, since it's someone else's project.
     */
    private function isStowPackage(string $folder, bool $dotfiles): bool
    {
        if (file_exists("{$folder}/.git")) {
            return false;
        }

        foreach (scandir($folder) ?: [] as $name) {
            $isDotEntry = str_starts_with($name, '.') && ! in_array($name, ['.', '..', ...self::STOW_IGNORED], true);

            if ($isDotEntry || ($dotfiles && str_starts_with($name, self::STOW_DOT_PREFIX))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every file under a Stow package, minus what Stow ignores.
     *
     * @return list<string> relative to $package
     */
    private function filesIn(string $package, string $relative = ''): array
    {
        $files = [];

        foreach (scandir($relative === '' ? $package : "{$package}/{$relative}") ?: [] as $name) {
            $skippedAtTop = $relative === '' && preg_match(self::STOW_IGNORED_AT_TOP, $name);

            if (in_array($name, ['.', '..', ...self::STOW_IGNORED], true) || $skippedAtTop) {
                continue;
            }

            $path = $relative === '' ? $name : "{$relative}/{$name}";
            $isFolder = is_dir("{$package}/{$path}") && ! is_link("{$package}/{$path}");
            array_push($files, ...($isFolder ? $this->filesIn($package, $path) : [$path]));
        }

        return $files;
    }

    /**
     * With --dotfiles, each "dot-" at the start of a path part becomes a dot.
     */
    private function stowName(string $relative, bool $dotfiles): string
    {
        if (! $dotfiles) {
            return $relative;
        }

        return implode('/', array_map(
            fn (string $part) => str_starts_with($part, self::STOW_DOT_PREFIX) ? '.'.substr($part, strlen(self::STOW_DOT_PREFIX)) : $part,
            explode('/', $relative),
        ));
    }
}
