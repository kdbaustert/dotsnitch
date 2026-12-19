<?php

declare(strict_types=1);

use App\Data\DefaultsWrite;
use App\Manifests\DefaultsScript;

/**
 * Parses one script line and returns the write, or null when the line isn't one it can compare.
 */
function parseDefaultsLine(string $line, string $home = '/Users/me'): ?DefaultsWrite
{
    $path = tempnam(sys_get_temp_dir(), 'defaults');
    file_put_contents($path, $line."\n");

    $writes = (new DefaultsScript($home))->writesIn($path, 'defaults', fn () => null);
    unlink($path);

    return $writes === [] ? null : array_values($writes)[0];
}

it('reads a line with quotes off', function (string $line, string $value) {
    expect(parseDefaultsLine($line)->value)->toBe($value);
})->with([
    'bare' => ['defaults write com.apple.dock tilesize -int 36', '36'],
    'single quotes' => ["defaults write com.apple.finder FXPreferredViewStyle -string 'Nlsv'", 'Nlsv'],
    'double quotes' => ['defaults write com.apple.finder FXPreferredViewStyle -string "Nlsv"', 'Nlsv'],
    'spaces in quotes' => ["defaults write com.apple.dock a -string 'two words'", 'two words'],
    'escaped quote' => ['defaults write com.apple.dock a -string "say \\"hi\\""', 'say "hi"'],
    'backslash kept in single quotes' => ["defaults write com.apple.dock a -string 'a\\b'", 'a\\b'],
]);

it('fills in $HOME, ${HOME} and a leading ~', function (string $line, string $value) {
    expect(parseDefaultsLine($line)->value)->toBe($value);
})->with([
    'bare $HOME' => ['defaults write com.apple.screencapture location -string $HOME/Pictures', '/Users/me/Pictures'],
    'braced' => ['defaults write com.apple.screencapture location -string "${HOME}/Pictures"', '/Users/me/Pictures'],
    'tilde' => ['defaults write com.apple.screencapture location -string ~/Pictures', '/Users/me/Pictures'],
    'tilde alone' => ['defaults write com.apple.screencapture location -string ~', '/Users/me'],
    'quoted tilde stays' => ['defaults write com.apple.screencapture location -string "~/Pictures"', '~/Pictures'],
]);

it('skips a line it cannot read the way the shell would', function (string $line) {
    expect(parseDefaultsLine($line))->toBeNull();
})->with([
    '~name' => ['defaults write com.apple.screencapture location -string ~bob/Pictures'],
    'other variable' => ['defaults write com.apple.dock a -string $OTHER'],
    'backtick' => ['defaults write com.apple.dock a -string `whoami`'],
    'semicolon' => ['defaults write com.apple.dock a -int 1; killall Dock'],
    'ampersand' => ['defaults write com.apple.dock a -int 1 && killall Dock'],
    'pipe' => ['defaults write com.apple.dock a -int 1 | cat'],
    'sudo' => ['sudo defaults write com.apple.dock a -int 1'],
    '-currentHost' => ['defaults write -currentHost com.apple.dock a -int 1'],
    '-app' => ['defaults write -app Safari a -int 1'],
    'array type' => ['defaults write com.apple.dock a -array 1 2'],
    'untyped plist' => ['defaults write com.apple.dock a "(1, 2)"'],
    'untyped flag-like value' => ['defaults write com.apple.dock a -foo'],
]);

it('drops a trailing comment', function () {
    $write = parseDefaultsLine('defaults write com.apple.dock tilesize -int 36 # smaller icons');

    expect($write->value)->toBe('36')
        ->and($write->command)->toBe(['defaults', 'write', 'com.apple.dock', 'tilesize', '-int', '36']);
});

it('keeps a # inside quotes', function () {
    expect(parseDefaultsLine("defaults write com.apple.dock a -string 'a # b'")->value)->toBe('a # b');
});

it('spells -g and -globalDomain NSGlobalDomain', function (string $flag) {
    expect(parseDefaultsLine("defaults write {$flag} KeyRepeat -int 2")->domain)->toBe('NSGlobalDomain');
})->with(['-g', '-globalDomain']);

it('reads the type of each line', function (string $line, ?string $type, string $value) {
    $write = parseDefaultsLine($line);

    expect($write->type)->toBe($type)
        ->and($write->value)->toBe($value)
        ->and($write->domain)->toBe('d')
        ->and($write->key)->toBe('k');
})->with([
    '-bool' => ['defaults write d k -bool true', '-bool', 'true'],
    '-boolean' => ['defaults write d k -boolean yes', '-boolean', 'yes'],
    '-int' => ['defaults write d k -int 5', '-int', '5'],
    '-integer' => ['defaults write d k -integer 5', '-integer', '5'],
    '-float' => ['defaults write d k -float 0.5', '-float', '0.5'],
    '-string' => ['defaults write d k -string text', '-string', 'text'],
    'no type' => ['defaults write d k text', null, 'text'],
]);

it('lets a later line for the same setting win', function () {
    $path = tempnam(sys_get_temp_dir(), 'defaults');
    file_put_contents($path, "defaults write d k -int 1\ndefaults write d k -int 2\n");

    $writes = (new DefaultsScript('/Users/me'))->writesIn($path, 'defaults', fn () => null);
    unlink($path);

    expect($writes)->toHaveCount(1)->and($writes['d:k']->value)->toBe('2')->and($writes['d:k']->line)->toBe(1);
});

it('logs how many lines it could not compare', function () {
    $path = tempnam(sys_get_temp_dir(), 'defaults');
    file_put_contents($path, "defaults write d k -array 1\ndefaults write d j -int 1; ls\ndefaults write d k2 -int 1\n");
    $logged = [];

    (new DefaultsScript('/Users/me'))->writesIn($path, 'defaults', function (string $message) use (&$logged) {
        $logged[] = $message;
    });
    $basename = basename($path);
    unlink($path);

    expect($logged)->toBe(["2 defaults write lines in {$basename} can't be compared"]);
});

it('matches what defaults read prints for each type', function (?string $type, string $value, string $current, bool $matches) {
    $write = new DefaultsWrite('d', 'k', $type, $value, [], 'macos.sh', '/macos.sh', 0, '');

    expect((new DefaultsScript(''))->matches($write, $current))->toBe($matches);
})->with([
    'bool true' => ['-bool', 'true', '1', true],
    'bool yes' => ['-boolean', 'YES', '1', true],
    'bool false' => ['-bool', 'false', '1', false],
    'bool false reads 0' => ['-bool', 'false', '0', true],
    'float' => ['-float', '0.50', '0.5', true],
    'float differs' => ['-float', '0.5', '0.6', false],
    'int' => ['-int', '36', '36', true],
    'int differs' => ['-int', '36', '48', false],
    'string' => [null, 'text', 'text', true],
]);

it('writes a boolean as true or false and passes other values on', function () {
    $script = new DefaultsScript('');

    expect($script->valueFor('-bool', '1'))->toBe('true')
        ->and($script->valueFor('-boolean', '0'))->toBe('false')
        ->and($script->valueFor('-int', '36'))->toBe('36')
        ->and($script->valueFor(null, 'text'))->toBe('text');
});

it('refuses an untyped value that would be read as a flag or plist', function (string $value) {
    expect(fn () => (new DefaultsScript(''))->valueFor(null, $value))->toThrow(RuntimeException::class);
})->with(['-foo', '(1, 2)', '{a = 1;}', '<x>']);

it('quotes a value only when it needs it', function (string $value, string $word) {
    expect((new DefaultsScript(''))->shellWord($value))->toBe($word);
})->with([
    'bare' => ['/Users/me/Pictures', '/Users/me/Pictures'],
    'space' => ['two words', "'two words'"],
    'single quote' => ["it's", '"it\'s"'],
    'single quote and backslash' => ["it's a\\b", '"it\'s a\\\\b"'],
]);

it('refuses a value one line cannot hold', function (string $value) {
    expect(fn () => (new DefaultsScript(''))->shellWord($value))->toThrow(RuntimeException::class);
})->with(["a\nb", "it's \$HOME", "it's `x`"]);

it('reads back what shellWord wrote', function (string $value) {
    $write = parseDefaultsLine('defaults write d k -string '.(new DefaultsScript('/Users/me'))->shellWord($value));

    expect($write->value)->toBe($value);
})->with(['plain', 'two words', "it's", "it's a\\b", 'say "hi"', '#hash']);

it('swaps the value and leaves indent, type and comment alone', function () {
    $line = '  defaults write com.apple.dock tilesize -int 36 # icons';

    expect((new DefaultsScript(''))->withValue($line, '48'))->toBe('  defaults write com.apple.dock tilesize -int 48 # icons');
});

it('adds a line after the last one for the same domain, with its indent', function () {
    $contents = "#!/bin/bash\n  defaults write a k -int 1\n  defaults write b k -int 1\necho done\n";

    expect((new DefaultsScript(''))->withLine($contents, 'a', 'defaults write a j -int 2'))
        ->toBe("#!/bin/bash\n  defaults write a k -int 1\n  defaults write a j -int 2\n  defaults write b k -int 1\necho done\n");
});

it('adds a line after the last defaults write when the domain is new', function () {
    $contents = "defaults write a k -int 1\necho done\n";

    expect((new DefaultsScript(''))->withLine($contents, 'z', 'defaults write z k -int 2'))
        ->toBe("defaults write a k -int 1\ndefaults write z k -int 2\necho done\n");
});

it('adds a line at the end when the script has none, and a shebang to an empty one', function () {
    $script = new DefaultsScript('');

    expect($script->withLine("echo hi\n", 'a', 'defaults write a k -int 1'))->toBe("echo hi\ndefaults write a k -int 1\n")
        ->and($script->withLine('', 'a', 'defaults write a k -int 1'))->toBe("#!/usr/bin/env bash\n\ndefaults write a k -int 1\n");
});
