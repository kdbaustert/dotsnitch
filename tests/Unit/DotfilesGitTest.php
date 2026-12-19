<?php

declare(strict_types=1);

use App\Support\DotfilesGit;
use Tests\Fakes\FakeShell;

const DOTFILES_GIT = ['git', '-C', '/dotfiles'];

it('lists uncommitted files relative to the repo', function () {
    $shell = (new FakeShell)
        ->expect([...DOTFILES_GIT, 'rev-parse', '--is-inside-work-tree'], "true\n")
        ->expect([...DOTFILES_GIT, 'diff', '--name-only', '--relative', '-z', 'HEAD'], "Brewfile\0zsh/.zshrc\0");

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->uncommittedFiles())->toBe(['Brewfile', 'zsh/.zshrc']);
});

it('has no uncommitted files in a repo with no commit yet', function () {
    $shell = (new FakeShell)
        ->expect([...DOTFILES_GIT, 'rev-parse', '--is-inside-work-tree'], "true\n")
        ->expect([...DOTFILES_GIT, 'diff', '--name-only', '--relative', '-z', 'HEAD'], exitCode: 128, errorOutput: "fatal: bad revision 'HEAD'");

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->uncommittedFiles())->toBe([]);
});

it('gives null outside a git checkout', function () {
    $shell = (new FakeShell)->expect([...DOTFILES_GIT, 'rev-parse', '--is-inside-work-tree'], exitCode: 128);

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->uncommittedFiles())->toBeNull();
});

it('commits only the paths it was given', function () {
    $shell = (new FakeShell)
        ->expect([...DOTFILES_GIT, 'add', '--', 'Brewfile'])
        ->expect([...DOTFILES_GIT, 'commit', '-m', 'Add jq', '--', 'Brewfile']);

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->commit(['Brewfile'], 'Add jq'))->toBeNull()
        ->and($shell->ran())->toHaveCount(2);
});

it('stops at the first git error and gives it back', function () {
    $shell = (new FakeShell)->expect([...DOTFILES_GIT, 'add', '--', 'Brewfile'], exitCode: 128, errorOutput: "fatal: pathspec did not match\n");

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->commit(['Brewfile'], 'Add jq'))->toBe('git add: fatal: pathspec did not match')
        ->and($shell->ran())->toHaveCount(1);
});

it('falls back to stdout when git commit prints its error there', function () {
    $shell = (new FakeShell)
        ->expect([...DOTFILES_GIT, 'add', '--', 'Brewfile'])
        ->expect([...DOTFILES_GIT, 'commit', '-m', 'Add jq', '--', 'Brewfile'], "nothing to commit\n", 1);

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->commit(['Brewfile'], 'Add jq'))->toBe('git commit: nothing to commit');
});

it('gives the exit code when git fails without a word', function () {
    $shell = (new FakeShell)
        ->expect([...DOTFILES_GIT, 'add', '--', 'Brewfile'])
        ->expect([...DOTFILES_GIT, 'commit', '-m', 'Add jq', '--', 'Brewfile'], exitCode: 1);

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->commit(['Brewfile'], 'Add jq'))->toBe('git commit: exited with code 1');
});

it('shows the short status of the paths', function () {
    $shell = (new FakeShell)->expect([...DOTFILES_GIT, 'status', '--short', '--untracked-files=all', '--', 'Brewfile'], " M Brewfile\n");

    expect((new DotfilesGit('/dotfiles', 'git', $shell))->status(['Brewfile']))->toBe(' M Brewfile');
});
