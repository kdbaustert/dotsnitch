<?php

declare(strict_types=1);

namespace App\Support;

use App\Data\Link;

/**
 * Works out which symlinks the dotfiles repo expects. Dotbot configs, Stow packages and *.symlink
 * files say so directly, in that order, and the first one to claim a path wins. Every other link
 * that already points into the repo counts too, as does one that points at the same path in some
 * other folder, such as an old checkout.
 */
final class LinkMapBuilder
{
    /**
     * @param  string  $root  the dotfiles repo, symlinks resolved
     * @param  string  $configHome  XDG_CONFIG_HOME, or ~/.config
     */
    public function __construct(
        private readonly string $root,
        private readonly string $home,
        private readonly string $configHome,
    ) {}

    /**
     * @param  list<string>  $manifests  absolute paths to the Dotbot configs, .stowrc and *.symlink files
     * @param  callable(string): void  $log  takes one status line, such as why an entry was left out
     * @return array<string, Link> keyed by target
     */
    public function build(array $manifests, callable $log): array
    {
        $links = [];

        foreach ($this->declared($manifests, $log) as $link) {
            if (! file_exists($link->source) && ! is_link($link->source)) {
                $log("{$link->source} doesn't exist, so {$link->target} was left out");

                continue;
            }

            $claimed = $links[$link->target] ?? null;

            if ($claimed !== null && $claimed->source !== $link->source) {
                $log("{$link->target}: kept {$claimed->source}, not {$link->source}");

                continue;
            }

            $links[$link->target] = $link;
        }

        foreach ($this->existingLinks() as $link) {
            $links[$link->target] ??= $link;
        }

        return $links;
    }

    /**
     * What the layout files ask for: Dotbot first, then Stow, then *.symlink. A repo with a Dotbot
     * config only gets Stow packages when it also has a .stowrc, since Dotbot's own submodule and
     * folders like bin/ would look like packages.
     *
     * @param  list<string>  $manifests
     * @param  callable(string): void  $log
     * @return list<Link>
     */
    private function declared(array $manifests, callable $log): array
    {
        $dotbotLinks = new DotbotLinks($this->expand(...));
        $usesDotbot = false;
        $dotbot = [];
        $symlinkFiles = [];

        foreach ($manifests as $manifest) {
            if (str_ends_with($manifest, '.conf.yaml')) {
                $usesDotbot = true;
                array_push($dotbot, ...$dotbotLinks->links($manifest, $log));
            } elseif (str_ends_with($manifest, '.symlink')) {
                $symlinkFiles[] = $this->fromSymlinkFile($manifest);
            }
        }

        $stow = $usesDotbot && ! is_file("{$this->root}/.stowrc") ? [] : (new StowLinks($this->root, $this->expand(...)))->links();

        return [...$dotbot, ...$stow, ...$symlinkFiles];
    }

    /**
     * zsh/zshrc.symlink becomes ~/.zshrc.
     */
    private function fromSymlinkFile(string $file): Link
    {
        return new Link($file, "{$this->home}/.".basename($file, '.symlink'));
    }

    /**
     * Links in ~ and the config folder that point into the repo, or at the same path somewhere
     * else.
     *
     * @return list<Link>
     */
    private function existingLinks(): array
    {
        $paths = array_unique([...$this->linksUnder($this->home, 1), ...$this->linksUnder($this->configHome, 2)]);

        return array_values(array_filter(array_map($this->linkFor(...), $paths)));
    }

    /**
     * Symlinks in $dir and $depth - 1 levels below it. Folders the repo also has keep going past
     * that, so repo/.vim/pack means ~/.vim/pack is read too.
     *
     * @return list<string>
     */
    private function linksUnder(string $dir, int $depth): array
    {
        if ($dir === $this->root || ! is_dir($dir) || ! is_readable($dir)) {
            return [];
        }

        $found = [];

        foreach (scandir($dir) ?: [] as $name) {
            $path = "{$dir}/{$name}";

            if ($name === '.' || $name === '..') {
                continue;
            }

            if (is_link($path)) {
                $found[] = $path;
            } elseif (is_dir($path) && ($depth > 1 || $this->isMirrored($path))) {
                array_push($found, ...$this->linksUnder($path, $depth - 1));
            }
        }

        return $found;
    }

    /**
     * The repo has a real folder at the same place. At the top of ~ only dot-folders count, and
     * .git never does.
     */
    private function isMirrored(string $path): bool
    {
        $relative = $this->relativeToHome($path);

        if ($relative === null || $relative === '.git' || str_starts_with($relative, '.git/')) {
            return false;
        }

        if (! str_contains($relative, '/') && ! str_starts_with($relative, '.')) {
            return false;
        }

        $mirror = "{$this->root}/{$relative}";

        return is_dir($mirror) && ! is_link($mirror);
    }

    /**
     * Reads one hop of the link, so a repo file that is itself a link still counts as the source.
     *
     * @return ?Link null when the link has nothing to do with the repo
     */
    private function linkFor(string $path): ?Link
    {
        $pointsAt = readlink($path);

        if ($pointsAt === false) {
            return null;
        }

        $absolute = str_starts_with($pointsAt, '/') ? $pointsAt : dirname($path)."/{$pointsAt}";
        $resolved = (realpath(dirname($absolute)) ?: dirname($absolute)).'/'.basename($absolute);

        if (str_starts_with($resolved, "{$this->root}/")) {
            return new Link($resolved, $path);
        }

        $relative = $this->relativeToHome($path);
        $sameInRepo = "{$this->root}/{$relative}";

        if ($relative !== null && str_ends_with($absolute, "/{$relative}") && file_exists($sameInRepo)) {
            return new Link($sameInRepo, $path);
        }

        return null;
    }

    /**
     * @return ?string null when $path isn't under ~
     */
    private function relativeToHome(string $path): ?string
    {
        return str_starts_with($path, "{$this->home}/") ? substr($path, strlen($this->home) + 1) : null;
    }

    /**
     * Expands ~, $HOME and ${HOME}, makes a relative path start from $base, and drops a
     * trailing slash.
     */
    private function expand(string $path, string $base): string
    {
        $path = preg_replace('#\$\{HOME\}|\$HOME\b#', $this->home, Home::expand($path, $this->home));
        $path = str_starts_with($path, '/') ? $path : "{$base}/{$path}";

        return $path === '/' ? $path : rtrim($path, '/');
    }
}
