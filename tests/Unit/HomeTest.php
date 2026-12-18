<?php

declare(strict_types=1);

use App\Support\Home;

it('reads HOME without a trailing slash', function () {
    expect(Home::in(['HOME' => '/Users/me/']))->toBe('/Users/me');
});

it('throws when HOME is unset or empty', function (array $environment) {
    expect(fn () => Home::in($environment))->toThrow(RuntimeException::class, 'HOME is not set');
})->with([
    'unset' => [[]],
    'empty' => [['HOME' => '']],
]);

it('takes XDG_CONFIG_HOME, or ~/.config when it is unset or empty', function () {
    expect(Home::configDir(['XDG_CONFIG_HOME' => '/xdg/'], '/Users/me'))->toBe('/xdg')
        ->and(Home::configDir(['XDG_CONFIG_HOME' => ''], '/Users/me'))->toBe('/Users/me/.config')
        ->and(Home::configDir([], '/Users/me'))->toBe('/Users/me/.config');
});

it('expands ~ and ~/ only', function () {
    expect(Home::expand('~', '/Users/me'))->toBe('/Users/me')
        ->and(Home::expand('~/dotfiles', '/Users/me'))->toBe('/Users/me/dotfiles')
        ->and(Home::expand('~other/dotfiles', '/Users/me'))->toBe('~other/dotfiles')
        ->and(Home::expand('/opt/~/x', '/Users/me'))->toBe('/opt/~/x');
});
