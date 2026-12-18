<?php

declare(strict_types=1);

use App\Support\LinkMapBuilder;

beforeEach(function () {
    $dir = sys_get_temp_dir().'/dotsnitch-test-'.bin2hex(random_bytes(4));
    mkdir("{$dir}/home/dotfiles", recursive: true);
    $this->dir = realpath($dir);
    $this->home = "{$this->dir}/home";
    $this->root = "{$this->home}/dotfiles";
    $this->log = [];
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->dir));
});

/**
 * Writes $contents to $path, creating the folders above it.
 */
function writeRepoFile(string $path, string $contents = ''): void
{
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), recursive: true);
    }

    file_put_contents($path, $contents);
}

/**
 * Builds the link map for $manifests, and returns target => source. Log lines land in $this->log.
 *
 * @param  list<string>  $manifests  repo-relative
 * @return array<string, string>
 */
function buildLinkMap(array $manifests): array
{
    $test = test();
    $log = [];
    $builder = new LinkMapBuilder($test->root, $test->home, "{$test->home}/.config");
    $links = $builder->build(
        array_map(fn (string $file) => "{$test->root}/{$file}", $manifests),
        function (string $line) use (&$log) {
            $log[] = $line;
        },
    );
    $test->log = $log;

    return array_map(fn ($link) => $link->source, $links);
}

it('reads Dotbot links, with defaults, a bare path and a glob', function () {
    writeRepoFile("{$this->root}/zshrc");
    writeRepoFile("{$this->root}/vim/vimrc");
    writeRepoFile("{$this->root}/bin/one");
    writeRepoFile("{$this->root}/bin/two");
    writeRepoFile("{$this->root}/install.conf.yaml", <<<'YAML'
        - defaults:
            link:
              relink: true
        - link:
            ~/.zshrc: zshrc
            ~/.vimrc:
              path: vim/vimrc
            ~/.local/bin:
              path: bin/*
              glob: true
              prefix: 'x-'
        YAML);

    expect(buildLinkMap(['install.conf.yaml']))->toBe([
        "{$this->home}/.zshrc" => "{$this->root}/zshrc",
        "{$this->home}/.vimrc" => "{$this->root}/vim/vimrc",
        "{$this->home}/.local/bin/x-one" => "{$this->root}/bin/one",
        "{$this->home}/.local/bin/x-two" => "{$this->root}/bin/two",
    ]);
});

it('leaves out a Dotbot link with an if condition and logs why', function () {
    writeRepoFile("{$this->root}/zshrc");
    writeRepoFile("{$this->root}/install.conf.yaml", <<<'YAML'
        - link:
            ~/.zshrc:
              path: zshrc
              if: '[ `uname` = Darwin ]'
        YAML);

    expect(buildLinkMap(['install.conf.yaml']))->toBe([])
        ->and($this->log)->toContain('Skipped ~/.zshrc in install.conf.yaml, it has an if: condition');
});

it('logs a Dotbot config that is not valid YAML', function () {
    writeRepoFile("{$this->root}/install.conf.yaml", "- link: [unclosed\n");

    expect(buildLinkMap(['install.conf.yaml']))->toBe([])
        ->and($this->log[0])->toStartWith("install.conf.yaml isn't valid YAML");
});

it('leaves out a link whose source is missing', function () {
    writeRepoFile("{$this->root}/install.conf.yaml", "- link:\n    ~/.zshrc: zshrc\n");

    expect(buildLinkMap(['install.conf.yaml']))->toBe([])
        ->and($this->log)->toContain("{$this->root}/zshrc doesn't exist, so {$this->home}/.zshrc was left out");
});

it('reads Stow packages and links each file into the folder above the repo', function () {
    writeRepoFile("{$this->root}/zsh/.zshrc");
    writeRepoFile("{$this->root}/git/.config/git/config");
    writeRepoFile("{$this->root}/git/README.md");
    writeRepoFile("{$this->root}/docs/notes.txt");

    expect(buildLinkMap([]))->toBe([
        "{$this->home}/.config/git/config" => "{$this->root}/git/.config/git/config",
        "{$this->home}/.zshrc" => "{$this->root}/zsh/.zshrc",
    ]);
});

it('uses --target and --dotfiles from .stowrc', function () {
    writeRepoFile("{$this->root}/.stowrc", "--target=~/stowed\n--dotfiles\n");
    writeRepoFile("{$this->root}/zsh/dot-zshrc");
    writeRepoFile("{$this->root}/nvim/dot-config/nvim/init.lua");

    expect(buildLinkMap(['.stowrc']))->toBe([
        "{$this->home}/stowed/.config/nvim/init.lua" => "{$this->root}/nvim/dot-config/nvim/init.lua",
        "{$this->home}/stowed/.zshrc" => "{$this->root}/zsh/dot-zshrc",
    ]);
});

it('skips Stow packages in a Dotbot repo that has no .stowrc', function () {
    writeRepoFile("{$this->root}/zsh/.zshrc");
    writeRepoFile("{$this->root}/gitconfig");
    writeRepoFile("{$this->root}/install.conf.yaml", "- link:\n    ~/.gitconfig: gitconfig\n");

    expect(buildLinkMap(['install.conf.yaml']))->toBe([
        "{$this->home}/.gitconfig" => "{$this->root}/gitconfig",
    ]);
});

it('reads *.symlink files into ~', function () {
    writeRepoFile("{$this->root}/git/gitconfig.symlink");

    expect(buildLinkMap(['git/gitconfig.symlink']))->toBe([
        "{$this->home}/.gitconfig" => "{$this->root}/git/gitconfig.symlink",
    ]);
});

it('lets the first layout claim a path and logs the one it kept', function () {
    writeRepoFile("{$this->root}/zshrc");
    writeRepoFile("{$this->root}/other");
    writeRepoFile("{$this->root}/install.conf.yaml", "- link:\n    ~/.zshrc: zshrc\n");
    writeRepoFile("{$this->root}/zsh/zshrc.symlink");

    $links = buildLinkMap(['install.conf.yaml', 'zsh/zshrc.symlink']);

    expect($links["{$this->home}/.zshrc"])->toBe("{$this->root}/zshrc")
        ->and($this->log)->toContain("{$this->home}/.zshrc: kept {$this->root}/zshrc, not {$this->root}/zsh/zshrc.symlink");
});

it('counts an existing link in ~ that points into the repo', function () {
    writeRepoFile("{$this->root}/vimrc");
    symlink("{$this->root}/vimrc", "{$this->home}/.vimrc");

    expect(buildLinkMap([]))->toBe([
        "{$this->home}/.vimrc" => "{$this->root}/vimrc",
    ]);
});
